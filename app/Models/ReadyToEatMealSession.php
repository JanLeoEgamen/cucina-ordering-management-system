<?php

namespace App\Models;

use App\Support\Memo;
use App\Support\TableCache;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

// Ready-To-Eat Meal Sessions: a stretch of one day during which a set of dishes is offered.
// Same shape as DishType: query builder reads and writes below, with the soft
// delete filter written in every method.
class ReadyToEatMealSession extends Model
{
    use HasFactory, SoftDeletes;

    // Table names, used by the query builder methods and by Eloquent.
    protected const TABLE = 'ready_to_eat_meal_sessions';

    protected const TABLE_SESSION_DISH = 'ready_to_eat_meal_session_dishes';

    protected $table = self::TABLE;

    // Primary key of the table.
    protected $primaryKey = 'ready_to_eat_meal_session_id';

    // The two kinds of session. They share the tables, stock and orders; each has its own staff
    // page and permissions (`resource`), and one session of EACH kind may be open at a time.
    public const READY_TO_EAT = 'ready_to_eat';

    public const SNACK_CART = 'snack_cart';

    public const KINDS = [
        self::READY_TO_EAT => ['resource' => 'ready-to-eat-meal-sessions', 'name' => 'Ready-To-Eat', 'label' => 'Ready-To-Eat Meal Session'],
        self::SNACK_CART => ['resource' => 'snack-cart-sessions', 'name' => 'Snack Cart', 'label' => 'Snack Cart Session'],
    ];

    // Insertable and updatable columns.
    protected const COLUMNS = [
        'session_type',
        'order_date',
        'start_time',
        'end_time',
        'is_active',
    ];

    protected $fillable = self::COLUMNS;

    // Casts apply to Eloquent reads; query builder rows come back as raw values.
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'ended_at' => 'datetime',
        ];
    }

    /* -------- Reads -------- */

    // Get all live sessions with their dish and order counts and their status,
    // for the table feed.
    public static function getAll(): Collection
    {
        // Only the rows are cached with their tables: the status depends on the clock, so it is
        // worked out on every call. Inside a read-only pass (Memo: the dashboard, where live()
        // is asked for many times) it is worked out once: with a year of sessions that is
        // hundreds of dates to read each time.
        return Memo::get('ready_to_eat_meal_session.all', fn () => TableCache::remember(['ready_to_eat_meal_sessions', 'ready_to_eat_meal_session_dishes', 'orders', 'users'], 'ready_to_eat_meal_session.all', fn () => self::loadRows())
            ->map(function (object $session) {
                $session->status = self::statusOf($session);

                return $session;
            }));
    }

    // Each session's dishes and stock, keyed by session id: the calendar's hover card.
    // shortcut: every session's dishes travel with the page; send a window once there are thousands.
    public static function dishesBySession(): Collection
    {
        return TableCache::remember([self::TABLE_SESSION_DISH, 'dishes'], 'ready_to_eat_meal_session.dishes', fn () => DB::table(self::TABLE_SESSION_DISH)
            ->join('dishes', 'dishes.dish_id', '=', self::TABLE_SESSION_DISH . '.dish_id')
            ->whereNull(self::TABLE_SESSION_DISH . '.deleted_at')
            ->orderBy('dishes.dish_name')
            ->get(['ready_to_eat_meal_session_id', 'dish_name', 'available_stock', 'reserved_stock'])
            ->groupBy('ready_to_eat_meal_session_id')
            ->map(fn (Collection $rows) => $rows->map(fn (object $row) => [
                'name' => Dish::label($row->dish_name),
                'left' => (int) $row->available_stock,
                'ordered' => (int) $row->reserved_stock,
            ])->values()->all()));
    }

    // The query behind getAll().
    protected static function loadRows(): Collection
    {
        $dishes = DB::table(self::TABLE_SESSION_DISH)
            ->selectRaw('count(*)')
            ->whereColumn('ready_to_eat_meal_session_id', self::TABLE . '.ready_to_eat_meal_session_id')
            ->whereNull('deleted_at');

        $orders = DB::table('orders')
            ->selectRaw('count(*)')
            ->whereColumn('ready_to_eat_meal_session_id', self::TABLE . '.ready_to_eat_meal_session_id')
            ->whereNull('deleted_at');

        return DB::table(self::TABLE)
            ->leftJoin('users', 'users.id', '=', self::TABLE . '.created_by')
            ->whereNull(self::TABLE . '.deleted_at')
            ->select([
                self::TABLE . '.ready_to_eat_meal_session_id',
                self::TABLE . '.session_type',
                self::TABLE . '.order_date',
                self::TABLE . '.start_time',
                self::TABLE . '.end_time',
                self::TABLE . '.ended_at',
                self::TABLE . '.is_active',
                self::TABLE . '.created_by',
                DB::raw(User::fullNameSql('users') . ' as created_by_name'),
            ])
            ->selectSub($dishes, 'dishes_count')
            ->selectSub($orders, 'orders_count')
            ->orderByDesc(self::TABLE . '.order_date')
            ->orderByDesc(self::TABLE . '.start_time')
            ->get();
    }

    // Get one session with its dishes, for the edit and view drawers.
    public static function findById(int $sessionId): ?object
    {
        $session = DB::table(self::TABLE)
            // The name of the creator travels with the record: the view drawer
            // prints it.
            ->leftJoin('users', 'users.id', '=', self::TABLE . '.created_by')
            ->where(self::TABLE . '.ready_to_eat_meal_session_id', $sessionId)
            ->whereNull(self::TABLE . '.deleted_at')
            ->first([
                self::TABLE . '.ready_to_eat_meal_session_id',
                self::TABLE . '.session_type',
                self::TABLE . '.order_date',
                self::TABLE . '.start_time',
                self::TABLE . '.end_time',
                self::TABLE . '.ended_at',
                self::TABLE . '.is_active',
                self::TABLE . '.created_by',
                DB::raw(User::fullNameSql('users') . ' as created_by_name'),
            ]);

        if (! $session) {
            return null;
        }

        $session->status = self::statusOf($session);
        $session->dishes = self::dishesOfSession($sessionId);

        return $session;
    }

    // Check whether a live session exists (before updating or deleting it).
    public static function existsById(int $sessionId): bool
    {
        return DB::table(self::TABLE)
            ->where('ready_to_eat_meal_session_id', $sessionId)
            ->whereNull('deleted_at')
            ->exists();
    }

    // The dishes of a session with their stock, for the edit and view drawers.
    // Soft deleted dishes are kept: an order history still prints their name.
    public static function dishesOfSession(int $sessionId): array
    {
        return DB::table(self::TABLE_SESSION_DISH)
            ->join('dishes', 'dishes.dish_id', '=', self::TABLE_SESSION_DISH . '.dish_id')
            ->where(self::TABLE_SESSION_DISH . '.ready_to_eat_meal_session_id', $sessionId)
            ->whereNull(self::TABLE_SESSION_DISH . '.deleted_at')
            ->orderBy('dishes.dish_name')
            ->get([
                self::TABLE_SESSION_DISH . '.ready_to_eat_meal_session_dish_id',
                self::TABLE_SESSION_DISH . '.dish_id',
                self::TABLE_SESSION_DISH . '.available_stock',
                self::TABLE_SESSION_DISH . '.reserved_stock',
                'dishes.dish_name',
                'dishes.price',
            ])
            ->map(fn (object $dish) => [
                'ready_to_eat_meal_session_dish_id' => (int) $dish->ready_to_eat_meal_session_dish_id,
                'dish_id' => (int) $dish->dish_id,
                'dish_name' => Dish::label($dish->dish_name),
                'price' => (float) $dish->price,
                'available_stock' => (int) $dish->available_stock,
                'reserved_stock' => (int) $dish->reserved_stock,
            ])
            ->values()
            ->all();
    }

    // The session of this kind the menu offers right now, or null when none is running.
    public static function live(string $type = self::READY_TO_EAT): ?object
    {
        return self::getAll()->first(fn (object $session) => $session->session_type === $type && $session->status === 'live');
    }

    // The staff page of a session, or null for someone who may not see its kind.
    public static function showUrl(?string $type, int $sessionId, ?User $user, bool $absolute = true): ?string
    {
        $resource = self::KINDS[$type ?? self::READY_TO_EAT]['resource'];

        return $user?->can('view ' . $resource) ? route($resource . '.show', $sessionId, $absolute) : null;
    }

    // What follows a snack cart order's date and time wherever its session is printed; nothing for a
    // meal session. No " · " in here: the Orders table splits the label on it.
    public static function suffix(?string $type, bool $withLocation = false): string
    {
        if ($type !== self::SNACK_CART) {
            return '';
        }

        $location = $withLocation ? Setting::snackCartLocation() : '';

        return ' (' . self::KINDS[$type]['name'] . ($location !== '' ? ', at ' . $location : '') . ')';
    }

    // Does another open session of the SAME kind overlap this window? The menu offers ONE
    // live session of each kind (live() returns the first), so two windows must never run together:
    // the customer would see one and the other would silently take no orders.
    // Ended sessions (closed by hand, switched off or past) do not count, and a window
    // that only touches the other (09:00-12:00 then 12:00-14:00) is fine.
    // $ignoreId is the session being edited. Same rule as PreOrderSession::overlaps().
    public static function overlaps(string $orderDate, string $startTime, string $endTime, ?int $ignoreId = null, string $type = self::READY_TO_EAT): bool
    {
        $start = Carbon::parse($orderDate . ' ' . $startTime);
        $end = Carbon::parse($orderDate . ' ' . $endTime);

        return DB::table(self::TABLE)
            ->where('session_type', $type)
            ->whereNull('deleted_at')
            ->whereNull('ended_at')
            ->where('is_active', 1)
            ->whereDate('order_date', $orderDate)
            ->when($ignoreId !== null, fn ($query) => $query->where('ready_to_eat_meal_session_id', '!=', $ignoreId))
            ->get(['order_date', 'start_time', 'end_time'])
            ->contains(function (object $other) use ($start, $end) {
                $otherStart = Carbon::parse($other->order_date . ' ' . $other->start_time);
                $otherEnd = Carbon::parse($other->order_date . ' ' . $other->end_time);

                return $start->lt($otherEnd) && $end->gt($otherStart);
            });
    }

    // The session's state: scheduled before it starts, live inside its window,
    // ended once it was closed by hand or its end time went past.
    public static function statusOf(object $session): string
    {
        if ($session->ended_at !== null || ! (bool) $session->is_active) {
            return 'ended';
        }

        $start = Carbon::parse($session->order_date . ' ' . $session->start_time);
        $end = Carbon::parse($session->order_date . ' ' . $session->end_time);

        if (now()->lt($start)) {
            return 'scheduled';
        }

        return now()->gt($end) ? 'ended' : 'live';
    }

    /* -------- Writes -------- */

    // Create a session with its dishes and return its id. $stocks is
    // [dish_id => available_stock].
    public static function createSession(array $attributes, array $stocks): int
    {
        $now = now();

        // One transaction: a session never exists without its dishes, and the database commits once
        // instead of once per dish.
        return DB::transaction(function () use ($attributes, $stocks, $now) {
            $sessionId = (int) DB::table(self::TABLE)->insertGetId(self::values($attributes) + [
                'created_by' => (int) $attributes['created_by'],
                'is_active' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            self::syncStocks($sessionId, $stocks);

            return $sessionId;
        });
    }

    // Update a session and replace its dish list; returns the number of changed rows.
    // $loaded is [dish_id => the stock the edit form showed when it was opened]:
    // see syncStocks.
    public static function updateSession(int $sessionId, array $attributes, array $stocks, array $loaded = []): int
    {
        return DB::transaction(function () use ($sessionId, $attributes, $stocks, $loaded) {
            $changed = DB::table(self::TABLE)
                ->where('ready_to_eat_meal_session_id', $sessionId)
                ->whereNull('deleted_at')
                ->update(self::values($attributes) + ['updated_at' => now()]);

            self::syncStocks($sessionId, $stocks, $loaded);

            return $changed;
        });
    }

    // Soft delete a session and its dish list; false when it was already deleted.
    public static function deleteSession(int $sessionId): bool
    {
        $now = now();

        $deleted = DB::table(self::TABLE)
            ->where('ready_to_eat_meal_session_id', $sessionId)
            ->whereNull('deleted_at')
            ->update(['deleted_at' => $now, 'updated_at' => $now]) === 1;

        if ($deleted) {
            DB::table(self::TABLE_SESSION_DISH)
                ->where('ready_to_eat_meal_session_id', $sessionId)
                ->whereNull('deleted_at')
                ->update(['is_available' => 0, 'is_active' => 0, 'deleted_at' => $now, 'updated_at' => $now]);
        }

        return $deleted;
    }

    // End a session by hand: stamped as ended, and closed for ordering.
    public static function endSession(int $sessionId): bool
    {
        $now = now();

        return DB::table(self::TABLE)
            ->where('ready_to_eat_meal_session_id', $sessionId)
            ->whereNull('deleted_at')
            ->whereNull('ended_at')
            ->update(['ended_at' => $now, 'is_active' => 0, 'updated_at' => $now]) === 1;
    }

    // Replace the session's dish list: a dish the form no longer lists leaves the
    // session. Its row stays for the order history, which prints the dish name of
    // every sold line.
    //
    // The stock box of the edit form shows what was LEFT when it was opened, and
    // customers keep ordering while an admin has it open. Writing the box back
    // as the new stock would undo every order placed in between (and oversell),
    // so for a dish that is live in the session and whose loaded value came back
    // ($loaded), only the admin's CHANGE is applied to the stock as it is now:
    //   available = max(0, available_now + (typed - loaded))
    // Without a loaded value (a new session, a dish just added, an old client)
    // the typed number is the stock, as before. The change is one UPDATE, so an
    // order landing at the same instant is not lost either.
    public static function syncStocks(int $sessionId, array $stocks, array $loaded = []): void
    {
        $now = now();
        $posted = array_map('intval', array_keys($stocks));
        $new = [];

        // One read for every posted dish and one INSERT for the new ones (it was a read and a write
        // per dish: 3 queries a dish with the validation, ~100 for a 30 dish session).
        $rows = DB::table(self::TABLE_SESSION_DISH)
            ->where('ready_to_eat_meal_session_id', $sessionId)
            ->whereIn('dish_id', $posted)
            ->get()
            ->keyBy('dish_id');

        foreach ($stocks as $dishId => $stock) {
            $dishId = (int) $dishId;
            $existing = $rows->get($dishId);

            if ($existing) {
                // Re-offering a dish that left the session restores its row (and the
                // typed number is its stock: nothing live to protect).
                $stockValue = (int) $stock;

                if ($existing->deleted_at === null && array_key_exists($dishId, $loaded)) {
                    // $change is an int, so it is safe inside the statement.
                    $change = (int) $stock - (int) $loaded[$dishId];
                    $stockValue = DB::raw('CASE WHEN available_stock + (' . $change . ') < 0 THEN 0 ELSE available_stock + (' . $change . ') END');
                }

                DB::table(self::TABLE_SESSION_DISH)
                    ->where('ready_to_eat_meal_session_dish_id', $existing->ready_to_eat_meal_session_dish_id)
                    ->update([
                        'available_stock' => $stockValue,
                        'is_available' => 1,
                        'is_active' => 1,
                        'deleted_at' => null,
                        'updated_at' => $now,
                    ]);

                continue;
            }

            $new[] = [
                'ready_to_eat_meal_session_id' => $sessionId,
                'dish_id' => $dishId,
                'available_stock' => (int) $stock,
                'reserved_stock' => 0,
                'is_available' => 1,
                'is_active' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        if ($new) {
            DB::table(self::TABLE_SESSION_DISH)->insert($new);
        }

        $removed = DB::table(self::TABLE_SESSION_DISH)
            ->where('ready_to_eat_meal_session_id', $sessionId)
            ->whereNull('deleted_at');

        if ($posted) {
            $removed->whereNotIn('dish_id', $posted);
        }

        $removed->update(['is_available' => 0, 'is_active' => 0, 'deleted_at' => $now, 'updated_at' => $now]);
    }

    /* -------- Internals -------- */

    // Keep only the writable columns, and store is_active as 0 or 1.
    protected static function values(array $attributes): array
    {
        $values = Arr::only($attributes, self::COLUMNS);

        if (array_key_exists('is_active', $values)) {
            $values['is_active'] = (int) (bool) $values['is_active'];
        }

        return $values;
    }
}
