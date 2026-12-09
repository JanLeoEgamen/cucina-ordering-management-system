<?php

namespace App\Models;

use App\Support\DishImport;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

// A dish somebody asked to have added to the item list. It is approved by the sync, when an item
// with the same name arrives; cancelling one soft deletes it.
class DishRequest
{
    protected const TABLE = 'dish_requests';

    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    // Newest first, with who asked. The list only ever shows the latest ones.
    public static function recent(int $limit = 50): Collection
    {
        return DB::table(self::TABLE . ' as r')
            ->leftJoin('users as u', 'u.id', '=', 'r.requested_by')
            ->whereNull('r.deleted_at')
            ->orderByDesc('r.dish_request_id')
            ->limit($limit)
            ->select(['r.dish_request_id', 'r.dish_name', 'r.notes', 'r.status', 'r.requested_by', 'r.created_at'])
            ->selectRaw(User::fullNameSql('u') . ' as requested_by_name')
            ->get();
    }

    public static function findById(int $id): ?object
    {
        return DB::table(self::TABLE)->where('dish_request_id', $id)->whereNull('deleted_at')->first();
    }

    public static function pendingExists(string $name): bool
    {
        return self::pending()->contains(fn (object $request) => DishImport::fold($request->dish_name) === DishImport::fold($name));
    }

    // `$details`: the dish's fields (types, description, price, calories, rice, picture path).
    public static function create(string $name, ?string $notes, int $userId, array $details = []): int
    {
        return (int) DB::table(self::TABLE)->insertGetId([
            'dish_name' => $name,
            'notes' => $notes,
            'requested_by' => $userId,
            'status' => self::PENDING,
            'dish_types' => json_encode(array_map('intval', $details['dish_types'] ?? [])),
            'description' => $details['description'] ?? null,
            'price' => $details['price'] ?? null,
            'calories' => $details['calories'] ?? null,
            'includes_rice' => (int) ($details['includes_rice'] ?? false),
            'image' => $details['image'] ?? null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public static function delete(int $id): void
    {
        DB::table(self::TABLE)->where('dish_request_id', $id)->update(['deleted_at' => now(), 'updated_at' => now()]);
    }

    // Approve every waiting request whose name is on the masterlist now, and give the dish the details
    // that were asked for. `$dishIds`: folded dish name => id.
    // Returns how many were approved.
    public static function approveMatching(array $dishIds): int
    {
        $approved = 0;

        // shortcut: one update per approved request; there are only ever a handful waiting.
        foreach (self::pending() as $request) {
            $dishId = $dishIds[DishImport::fold($request->dish_name)] ?? null;

            if ($dishId) {
                self::fillDish((int) $dishId, $request);

                $approved += DB::table(self::TABLE)->where('dish_request_id', $request->dish_request_id)
                    ->update(['status' => self::APPROVED, 'dish_id' => $dishId, 'approved_at' => now(), 'updated_at' => now()]);
            }
        }

        return $approved;
    }

    // Only what the dish does not have yet: nothing somebody already filled in is overwritten.
    protected static function fillDish(int $dishId, object $request): void
    {
        $dish = Dish::findById($dishId);
        $details = [];

        if ((float) $dish->price <= 0 && $request->price > 0) {
            $details = ['price' => $request->price, 'includes_rice' => (bool) $request->includes_rice];
        }

        foreach (['description', 'calories', 'image'] as $column) {
            if ($dish->{$column} === null && $request->{$column} !== null) {
                $details[$column] = $request->{$column};
            }
        }

        // A type deleted since the request is left out.
        $types = DB::table('dish_types')->whereNull('deleted_at')
            ->whereIn('dish_type_id', json_decode($request->dish_types ?? '[]', true) ?: [])
            ->pluck('dish_type_id')->all();

        if ($types !== [] && Dish::typesOfDish($dishId) === []) {
            $details['dish_types'] = $types;
        }

        if ($details !== []) {
            Dish::updateDish($dishId, $details);
        }
    }

    protected static function pending(): Collection
    {
        return DB::table(self::TABLE)->where('status', self::PENDING)->whereNull('deleted_at')->get();
    }
}
