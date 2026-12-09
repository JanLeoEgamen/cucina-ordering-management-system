<?php

namespace App\Models;

use App\Exceptions\DishGoneException;
use App\Support\DishImport;
use App\Support\TableCache;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Query\Expression;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

// Dishes. The reads and writes below use the query builder, so the soft delete
// filter is written in every method instead of coming from a global scope.
// The model stays Eloquent for the factories and the relationships.
class Dish extends Model
{
    use HasFactory, SoftDeletes;

    // The dishes table, and the pivot that joins a dish to its types.
    protected const TABLE = 'dishes';

    protected const PIVOT = 'dish_dish_types';

    protected const PRICE_HISTORY = 'dish_price_histories';

    protected $table = self::TABLE;

    // Primary key of the table.
    protected $primaryKey = 'dish_id';

    // Insertable and updatable columns, shared with the write methods.
    protected const COLUMNS = [
        'dish_name',
        'description',
        'image',
        'price',
        'calories',
        'is_active',
    ];

    // `without_rice_of` (on an "X Without Rice" row: the dish X) follows the item list (ItemSync writes it), so
    // it is not one of the columns a form or an import may write; it is only fillable for factories.
    protected $fillable = [...self::COLUMNS, 'without_rice_of'];

    // Casts apply to Eloquent reads; query builder rows come back as raw values.
    protected function casts(): array
    {
        return [
            'price' => 'decimal:2',
            'calories' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    /* -------- Reads -------- */

    // The collage of the signed-out pages (the sign-in panel and the landing hero), split into
    // scrolling columns; empty when there is no dish yet. A short column is cycled up to
    // `$minPerColumn` with its own tiles, so it never runs dry while it scrolls. Those pages are
    // public and hit by anyone, so the picked dishes are cached for a few minutes.
    public static function collageColumns(int $columns = 3, int $minPerColumn = 8): array
    {
        $tiles = Cache::get('guest.dish-collage');

        if ($tiles === null) {
            $tiles = self::showcase();

            // An empty pick is not kept: the first dish that is added shows up at once.
            if ($tiles !== []) {
                Cache::put('guest.dish-collage', $tiles, 600);
            }
        }

        if ($tiles === []) {
            return [];
        }

        $split = array_fill(0, $columns, []);

        foreach ($tiles as $index => $tile) {
            $split[$index % $columns][] = $tile;
        }

        foreach ($split as $c => $column) {
            if ($column === []) {
                $column = $split[0] ?: $tiles;
            }

            for ($i = 0; count($column) < $minPerColumn; $i++) {
                $column[] = $column[$i % count($column)];
            }

            $split[$c] = $column;
        }

        return $split;
    }

    // A mixed handful of available dishes for the collage on the signed-out pages: name,
    // photo URL (null while a dish has none) and its first type. Dishes WITH a photo are
    // spread evenly among the plain ones, so the collage looks full before every dish has a
    // picture and fills with photos as they are added. Prices and stock are never included.
    public static function showcase(int $limit = 24): array
    {
        $dishes = self::getAll()->filter(fn (object $dish) => $dish->is_active && ! self::needsDetails($dish));

        $photos = $dishes->filter(fn (object $dish) => $dish->image)->shuffle()->take(12)->values();
        $plain = $dishes->reject(fn (object $dish) => $dish->image)->shuffle()->take(max($limit - $photos->count(), 0))->values();

        $total = $photos->count() + $plain->count();

        // The positions the photos take: evenly spaced over the whole run.
        $photoAt = [];

        foreach (range(0, max($photos->count() - 1, 0)) as $i) {
            if ($photos->count() > 0) {
                $photoAt[(int) floor($i * $total / $photos->count())] = true;
            }
        }

        $tiles = [];
        $nextPhoto = 0;
        $nextPlain = 0;

        for ($position = 0; $position < $total; $position++) {
            $dish = isset($photoAt[$position]) && $nextPhoto < $photos->count()
                ? $photos[$nextPhoto++]
                : ($plain[$nextPlain++] ?? $photos[$nextPhoto++] ?? null);

            if ($dish) {
                $tiles[] = [
                    'name' => $dish->dish_name,
                    'image' => $dish->image ?: null,
                    'type' => $dish->dish_types[0]['type_name'] ?? null,
                ];
            }
        }

        return $tiles;
    }

    // Get all live dishes with their dish types, for the table feed.
    public static function getAll(): Collection
    {
        return TableCache::remember(['dishes', 'dish_dish_types', 'dish_types'], 'dish.all', fn () => self::loadAll());
    }

    // The query behind the cached method above. The "X Without Rice" items are records, not dishes people
    // see: they are left out, and the dish X says `without_rice` (an active such item is linked to it).
    protected static function loadAll(): Collection
    {
        $types = self::typesByDish();

        $rows = DB::table(self::TABLE)
            ->whereNull('deleted_at')
            ->select(['dish_id', 'item_code', 'dish_name', 'image', 'price', 'without_rice_of', 'is_active'])
            ->orderBy('dish_name')
            ->get();

        $withoutRice = $rows->filter(fn (object $row) => $row->without_rice_of !== null && $row->is_active)
            ->mapWithKeys(fn (object $row) => [(int) $row->without_rice_of => true]);

        return $rows
            ->reject(fn (object $row) => self::isWithoutRiceItem($row->dish_name))
            ->map(function (object $row) use ($types, $withoutRice) {
                // A stored path becomes a public URL the table and cards can use;
                // absolute URLs (fixtures, factory data) are left alone.
                if ($row->image && ! str_starts_with($row->image, 'http')) {
                    $row->image = Storage::disk('public')->url($row->image);
                }

                $row->dish_name = self::label($row->dish_name);
                $row->dish_types = self::asList($types[$row->dish_id] ?? collect());
                $row->without_rice = (int) isset($withoutRice[(int) $row->dish_id]);

                return $row;
            })
            ->values();
    }

    // Is this the item list's "X Without Rice" (the same plate with the rice taken off)? Such a row is kept
    // as a record, with its item code, and is never shown or sold as a dish of its own.
    public static function isWithoutRiceItem(?string $name): bool
    {
        return (bool) preg_match('/\swithout rice$/i', trim((string) $name));
    }

    // SQL: does the `dishes` row of the query have an active, live "X Without Rice" item linked to it?
    public static function canBeWithoutRiceSql(): string
    {
        return 'EXISTS (SELECT 1 FROM dishes AS plain WHERE plain.without_rice_of = dishes.dish_id'
            . ' AND plain.deleted_at IS NULL AND plain.is_active = 1)';
    }

    // The price of one plate WITHOUT rice, as a SQL select on the dishes table: the dish price less what
    // System Configuration takes off (Setting::riceLess), for a dish that has an active without-rice item;
    // NULL when it has no such choice (no such item, nothing set, or no price left to pay). The one place
    // that says what "can be had without rice" means. The amount is a number the setting guarantees (two
    // decimals), so it is safe to print into the SQL.
    public static function noRicePriceSql(): Expression
    {
        $less = number_format(Setting::riceLess(), 2, '.', '');

        return DB::raw('CASE WHEN ' . self::canBeWithoutRiceSql() . ' AND ' . $less . ' > 0 AND dishes.price > ' . $less
            . ' THEN dishes.price - ' . $less . ' END as no_rice_price');
    }

    // Is any live dish offered without rice? (The page guides only talk about it then.)
    public static function anyWithoutRice(): bool
    {
        return Setting::riceLess() > 0 && TableCache::remember([self::TABLE], 'dish.any_without_rice', fn () => DB::table(self::TABLE)
            ->whereNull('deleted_at')
            ->whereNotNull('without_rice_of')
            ->where('is_active', true)
            ->exists());
    }

    // How a dish name is shown. The stored name keeps the item list's spelling, which is all capitals:
    // that is shown in title case, a name with its own mix of capitals is left alone.
    public static function label(?string $name): string
    {
        $name = (string) $name;

        return $name === mb_strtoupper($name) ? Str::title($name) : $name;
    }

    // A synced dish with no price or no type yet. Takes a row of getAll() or forImport().
    public static function needsDetails(object|array $dish): bool
    {
        $dish = (array) $dish;

        return ($dish['item_code'] ?? null) !== null
            && ((float) $dish['price'] <= 0 || empty($dish['dish_types'] ?? $dish['types'] ?? []));
    }

    // Get one dish, for the edit drawer.
    public static function findById(int $dishId): ?object
    {
        return DB::table(self::TABLE)
            ->where('dish_id', $dishId)
            ->whereNull('deleted_at')
            ->first();
    }

    // Check whether a live dish exists (before updating or deleting it).
    public static function existsById(int $dishId): bool
    {
        return DB::table(self::TABLE)
            ->where('dish_id', $dishId)
            ->whereNull('deleted_at')
            ->exists();
    }

    // Check whether a dish type still has live dishes.
    public static function existsForDishType(int $dishTypeId): bool
    {
        return DB::table(self::PIVOT)
            ->join(self::TABLE, self::TABLE . '.dish_id', '=', self::PIVOT . '.dish_id')
            ->where(self::PIVOT . '.dish_type_id', $dishTypeId)
            ->whereNull(self::TABLE . '.deleted_at')
            ->exists();
    }

    // Every live dish with what the import file carries, keyed by dish id (two queries, whatever the size):
    // the filled-in template is written from it, and an upload is compared with it to find the dishes
    // that exist, the ones that really changed, and the names that are taken. `types` is the dish's
    // type ids keyed by lower case name, `type_names` the names in the order the template prints them.
    public static function forImport(): array
    {
        $types = self::typesByDish();

        return DB::table(self::TABLE)
            ->whereNull('deleted_at')
            ->where('dish_name', 'not like', '% without rice')
            ->orderBy('dish_name')
            ->get(['dish_id', 'item_code', 'dish_name', 'description', 'price', 'calories', 'is_active'])
            ->mapWithKeys(function (object $row) use ($types) {
                $own = $types[$row->dish_id] ?? collect();

                return [(int) $row->dish_id => [
                    'dish_id' => (int) $row->dish_id,
                    'dish_name' => (string) $row->dish_name,
                    'item_code' => $row->item_code,
                    'description' => $row->description,
                    'price' => $row->price,
                    'calories' => $row->calories === null ? null : (int) $row->calories,
                    'is_active' => (bool) $row->is_active,
                    'types' => $own->mapWithKeys(fn (object $type) => [mb_strtolower(trim((string) $type->type_name)) => (int) $type->dish_type_id])->all(),
                    'type_names' => $own->pluck('type_name')->all(),
                ]];
            })
            ->all();
    }

    // Types of every dish, keyed by dish id: the feed needs them in one query.
    public static function typesByDish(): Collection
    {
        return DB::table(self::PIVOT)
            ->join('dish_types', 'dish_types.dish_type_id', '=', self::PIVOT . '.dish_type_id')
            ->whereNull('dish_types.deleted_at')
            ->orderBy('dish_types.type_name')
            ->get([self::PIVOT . '.dish_id', 'dish_types.dish_type_id', 'dish_types.type_name'])
            ->groupBy('dish_id');
    }

    // Types of one dish, for the edit and view drawers.
    public static function typesOfDish(int $dishId): array
    {
        return self::asList(
            DB::table(self::PIVOT)
                ->join('dish_types', 'dish_types.dish_type_id', '=', self::PIVOT . '.dish_type_id')
                ->where(self::PIVOT . '.dish_id', $dishId)
                ->whereNull('dish_types.deleted_at')
                ->orderBy('dish_types.type_name')
                ->get(['dish_types.dish_type_id', 'dish_types.type_name'])
        );
    }

    // The price changes of one dish, newest first, with who made each (null once that account is gone).
    public static function priceHistory(int $dishId): Collection
    {
        return DB::table(self::PRICE_HISTORY . ' as h')
            ->leftJoin('users as u', 'u.id', '=', 'h.changed_by')
            ->where('h.dish_id', $dishId)
            ->orderByDesc('h.dish_price_history_id')
            ->select(['h.old_price', 'h.new_price', 'h.changed_at'])
            ->selectRaw(User::fullNameSql('u') . ' as changed_by_name')
            ->get();
    }

    /* -------- Writes -------- */

    // Create a dish with its types and return its id.
    public static function createDish(array $attributes): int
    {
        $now = now();

        $dishId = (int) DB::table(self::TABLE)->insertGetId(
            self::values($attributes) + ['created_at' => $now, 'updated_at' => $now]
        );

        self::syncTypes($dishId, $attributes['dish_types'] ?? []);

        return $dishId;
    }

    // Update many dishes in ONE transaction with a handful of statements (the import: an UPDATE per dish
    // would be a round trip each on a remote database). Each entry carries `dish_id`, every data column of
    // `createDish()` except the picture, and `dish_types` = the new type ids, or null to leave the types
    // alone. The picture and `created_at` are never touched. A dish deleted since the file was checked
    // stops the whole thing (DishGoneException): an upsert would otherwise write into a deleted row.
    // Returns how many dishes were updated.
    public static function updateMany(array $updates): int
    {
        if ($updates === []) {
            return 0;
        }

        return DB::transaction(function () use ($updates) {
            $ids = array_map(fn (array $update) => (int) $update['dish_id'], $updates);

            $oldPrices = [];

            foreach (array_chunk($ids, 500) as $chunk) {
                $oldPrices += DB::table(self::TABLE)->whereIn('dish_id', $chunk)->whereNull('deleted_at')->lockForUpdate()->pluck('price', 'dish_id')->all();
            }

            if (count($oldPrices) !== count(array_unique($ids))) {
                throw new DishGoneException();
            }

            $now = now();

            foreach (array_chunk($updates, 100) as $chunk) {
                DB::table(self::TABLE)->upsert(
                    array_map(fn (array $update) => ['dish_id' => (int) $update['dish_id']]
                        + Arr::except(self::values($update), ['image'])
                        + ['created_at' => $now, 'updated_at' => $now], $chunk),
                    ['dish_id'],
                    [...array_diff(self::COLUMNS, ['image']), 'updated_at'],
                );
            }

            self::recordPriceChanges($oldPrices, array_column($updates, 'price', 'dish_id'));
            self::syncWithoutRicePrices();

            // The type links of the dishes whose types changed: one delete, one bulk insert.
            $retyped = array_values(array_filter($updates, fn (array $update) => $update['dish_types'] !== null));

            foreach (array_chunk($retyped, 500) as $chunk) {
                DB::table(self::PIVOT)->whereIn('dish_id', array_map(fn (array $update) => (int) $update['dish_id'], $chunk))->delete();
            }

            $links = [];

            foreach ($retyped as $update) {
                foreach (array_unique(array_map('intval', $update['dish_types'])) as $dishTypeId) {
                    $links[] = ['dish_id' => (int) $update['dish_id'], 'dish_type_id' => $dishTypeId];
                }
            }

            foreach (array_chunk($links, 500) as $chunk) {
                DB::table(self::PIVOT)->insert($chunk);
            }

            return count($updates);
        });
    }

    // Update a dish; returns the number of changed rows (0 when it is gone).
    public static function updateDish(int $dishId, array $attributes): int
    {
        // One transaction with the row locked, so two saves at once cannot log the same old price.
        $changed = DB::transaction(function () use ($dishId, $attributes) {
            $oldPrice = DB::table(self::TABLE)->where('dish_id', $dishId)->whereNull('deleted_at')->lockForUpdate()->value('price');

            $changed = DB::table(self::TABLE)
                ->where('dish_id', $dishId)
                ->whereNull('deleted_at')
                ->update(self::values($attributes) + ['updated_at' => now()]);

            if ($changed > 0 && array_key_exists('price', $attributes)) {
                self::recordPriceChanges([$dishId => $oldPrice], [$dishId => $attributes['price']]);
                self::syncWithoutRicePrices();
            }

            return $changed;
        });

        // Only touch the types when they were part of this update.
        if (array_key_exists('dish_types', $attributes)) {
            self::syncTypes($dishId, $attributes['dish_types']);
        }

        return $changed;
    }

    // Point every "X Without Rice" row at the dish X (and every other row at nothing), by name, as the rows
    // are now. Only the rows that change are written, in ONE statement per 500. Returns how many changed.
    public static function linkWithoutRiceItems(): int
    {
        $dishes = DB::table(self::TABLE)->whereNull('deleted_at')->orderBy('dish_id')->get(['dish_id', 'dish_name', 'without_rice_of']);
        $bases = [];

        foreach ($dishes as $dish) {
            if (! self::isWithoutRiceItem($dish->dish_name)) {
                $bases[DishImport::fold($dish->dish_name)] ??= (int) $dish->dish_id;
            }
        }

        $changes = [];

        foreach ($dishes as $dish) {
            $target = self::isWithoutRiceItem($dish->dish_name)
                ? ($bases[DishImport::fold(preg_replace('/\s+without rice$/i', '', trim($dish->dish_name)))] ?? null)
                : null;

            if (($dish->without_rice_of === null ? null : (int) $dish->without_rice_of) !== $target) {
                $changes[(int) $dish->dish_id] = $target;
            }
        }

        foreach (array_chunk($changes, 500, true) as $chunk) {
            $cases = '';

            foreach ($chunk as $id => $target) {
                $cases .= ' WHEN ' . $id . ' THEN ' . ($target === null ? 'NULL' : $target);
            }

            DB::table(self::TABLE)->whereIn('dish_id', array_keys($chunk))
                ->update(['without_rice_of' => DB::raw('CASE dish_id' . $cases . ' END'), 'updated_at' => now()]);
        }

        self::syncWithoutRicePrices();

        return count($changes);
    }

    // Keep the stored price of every "X Without Rice" row equal to what a plate without rice costs: the
    // price of its dish X less System Configuration's amount (never below 0; with no amount it is X's own
    // price). The row is a record that no screen lists and orders never read its price (they use
    // noRicePriceSql), so this is only so the database table reads right. Called whenever a dish's price
    // or the amount changes and by the sync's linking. No price history is written for these rows.
    // One read, then one UPDATE per 500 rows that really differ. Returns how many it changed.
    public static function syncWithoutRicePrices(?float $amount = null): int
    {
        // The setting's own save passes the new amount: its cached copy is still the old one until commit.
        $less = $amount ?? Setting::riceLess();

        $rows = DB::table(self::TABLE . ' as item')
            ->join(self::TABLE . ' as plain', 'plain.dish_id', '=', 'item.without_rice_of')
            ->whereNull('item.deleted_at')
            ->whereNull('plain.deleted_at')
            ->get(['item.dish_id', 'item.price as item_price', 'plain.price as plain_price']);

        $changes = [];

        foreach ($rows as $row) {
            $price = round(max((float) $row->plain_price - $less, 0), 2);

            if (round((float) $row->item_price, 2) !== $price) {
                $changes[(int) $row->dish_id] = $price;
            }
        }

        foreach (array_chunk($changes, 500, true) as $chunk) {
            $cases = '';

            foreach ($chunk as $id => $price) {
                $cases .= ' WHEN ' . $id . ' THEN ' . number_format($price, 2, '.', '');
            }

            DB::table(self::TABLE)->whereIn('dish_id', array_keys($chunk))
                ->update(['price' => DB::raw('CASE dish_id' . $cases . ' END'), 'updated_at' => now()]);
        }

        return count($changes);
    }

    // Soft delete many dishes with ONE statement per 500; returns how many were removed. Only the sync
    // calls it (nobody deletes a dish by hand): the row and the picture's file are kept.
    public static function deleteMany(array $dishIds): int
    {
        $now = now();
        $removed = 0;

        foreach (array_chunk(array_map('intval', $dishIds), 500) as $chunk) {
            $removed += DB::table(self::TABLE)
                ->whereIn('dish_id', $chunk)
                ->whereNull('deleted_at')
                ->update(['deleted_at' => $now, 'updated_at' => $now]);
        }

        return $removed;
    }

    /* -------- Internals -------- */

    // One history row per price that really moved; both arrays are keyed by dish id.
    protected static function recordPriceChanges(array $oldPrices, array $newPrices): void
    {
        $rows = [];
        $now = now();

        foreach ($newPrices as $dishId => $price) {
            if (round((float) $oldPrices[$dishId], 2) !== round((float) $price, 2)) {
                $rows[] = ['dish_id' => $dishId, 'old_price' => $oldPrices[$dishId], 'new_price' => $price, 'changed_by' => auth()->id(), 'changed_at' => $now];
            }
        }

        foreach (array_chunk($rows, 100) as $chunk) {
            DB::table(self::PRICE_HISTORY)->insert($chunk);
        }
    }

    // Replace the dish's types with this set.
    protected static function syncTypes(int $dishId, array $dishTypeIds): void
    {
        DB::table(self::PIVOT)->where('dish_id', $dishId)->delete();

        $rows = [];

        foreach (array_unique(array_map('intval', $dishTypeIds)) as $dishTypeId) {
            $rows[] = ['dish_id' => $dishId, 'dish_type_id' => $dishTypeId];
        }

        if ($rows) {
            DB::table(self::PIVOT)->insert($rows);
        }
    }

    // Pivot rows as plain arrays, so every response has the same shape.
    protected static function asList(Collection $rows): array
    {
        return $rows->map(fn (object $row) => [
            'dish_type_id' => (int) $row->dish_type_id,
            'type_name' => $row->type_name,
        ])->values()->all();
    }

    // Keep only the writable columns, and store the flag (is_active) as 0 or 1.
    protected static function values(array $attributes): array
    {
        $values = Arr::only($attributes, self::COLUMNS);

        if (array_key_exists('is_active', $values)) {
            $values['is_active'] = (int) (bool) $values['is_active'];
        }

        return $values;
    }

    // Dish types of this dish (Eloquent side of the model).
    public function dishTypes()
    {
        return $this->belongsToMany(DishType::class, self::PIVOT, 'dish_id', 'dish_type_id');
    }
}
