<?php

namespace App\Support;

use App\Models\Dish;
use App\Models\DishRequest;
use Illuminate\Support\Facades\DB;

// Dish Masterlist -> Sync: the masterlist follows the company item list (view `items_dbase` of the
// `items` connection, read only). An item is a dish by its code, else by its name. The name and the
// Active / Inactive status come from the item. A new item arrives with no price and no types ("needs
// details", not sellable until filled in); a dish with no item is removed (soft delete); an item that
// comes back restores its dish with the details it had. Waiting dish requests with the same name are
// approved. An item named "X Without Rice" is stored like any other (its item code is kept for the records)
// but is not a dish people see: it is linked to the dish X (dishes.without_rice_of, Dish::linkWithoutRiceItems),
// which can be had without rice for as long as that item is active.
class ItemSync
{
    public const VIEW = 'items_dbase';

    public const SOURCE = 'EBT';

    public const CREATED_BY = 'ccgaspar';

    // The items to follow, one per code: code => [name, active, created_at, updated_at].
    public static function items(): array
    {
        $rows = DB::connection('items')->table(self::VIEW)
            ->where('db_source', self::SOURCE)
            ->where('i_createdby', self::CREATED_BY)
            ->get(['i_bositemcode', 'i_bositemdesc', 'i_active', 'i_datecreated', 'i_lastupdated']);

        $items = [];

        // Several source rows can share a code: an active one wins, then the latest.
        foreach ($rows->sortBy(fn (object $row) => [self::isActive($row->i_active), (string) $row->i_lastupdated]) as $row) {
            $code = trim((string) $row->i_bositemcode);
            $name = mb_substr(trim(preg_replace('/\s+/', ' ', (string) $row->i_bositemdesc)), 0, 255);

            // "CK_" names and codes written with commas (40,000,000) are copies of real items.
            if ($code === '' || $name === '' || mb_strlen($code) > 50 || str_contains($code, ',') || str_starts_with(strtoupper($name), 'CK_')) {
                continue;
            }

            $items[$code] = [
                'name' => $name,
                'active' => self::isActive($row->i_active),
                'created_at' => self::date($row->i_datecreated),
                'updated_at' => self::date($row->i_lastupdated),
            ];
        }

        return $items;
    }

    // Bring the masterlist in line with `$items`. `$apply` false = only say what would happen.
    // Returns ['added', 'updated', 'removed' (names), 'skipped' (names), 'approved'].
    public static function run(array $items, bool $apply): array
    {
        return DB::transaction(function () use ($items, $apply) {
            // Live rows first, so a name match prefers one over a deleted namesake.
            $dishes = DB::table('dishes')->orderByRaw('case when deleted_at is null then 0 else 1 end')
                ->orderBy('dish_id')->lockForUpdate()->get();

            $byCode = $dishes->whereNotNull('item_code')->keyBy('item_code');
            $byName = [];

            foreach ($dishes->whereNull('item_code') as $dish) {
                $byName[DishImport::fold($dish->dish_name)] ??= $dish;
            }

            // The items that already have their dish go first, so they keep their names.
            uksort($items, fn ($a, $b) => (int) $byCode->has($b) <=> (int) $byCode->has($a));

            $now = now();
            $adds = $writes = $kept = $names = $skipped = [];
            $updated = 0;

            foreach ($items as $code => $item) {
                $code = (string) $code; // a numeric array key comes back as an int
                $fold = DishImport::fold($item['name']);
                $dish = $byCode[$code] ?? $byName[$fold] ?? null;
                unset($byName[$fold]);

                // Dish names stay unique: a second item with the same name is left out (and listed).
                if (isset($names[$fold])) {
                    $skipped[] = $item['name'];

                    if ($dish) {
                        $kept[$dish->dish_id] = true;
                    }

                    continue;
                }

                $names[$fold] = true;

                if (! $dish) {
                    $adds[] = [
                        'item_code' => $code,
                        'dish_name' => $item['name'],
                        'price' => 0,
                        'is_active' => (int) $item['active'],
                        'source_created_at' => $item['created_at'],
                        'source_updated_at' => $item['updated_at'],
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];

                    continue;
                }

                $kept[$dish->dish_id] = true;

                $want = [
                    // A difference of case only keeps the stored spelling.
                    'dish_name' => DishImport::fold($dish->dish_name) === $fold ? $dish->dish_name : $item['name'],
                    'item_code' => $code,
                    'source_created_at' => $item['created_at'],
                    'source_updated_at' => $item['updated_at'],
                    'is_active' => (int) $item['active'],
                    'deleted_at' => null,
                ];

                foreach ($want as $column => $value) {
                    if ((string) $dish->{$column} !== (string) $value) {
                        $writes[] = array_merge((array) $dish, $want, ['updated_at' => $now]);
                        $updated++;

                        break;
                    }
                }
            }

            $removed = $dishes->whereNull('deleted_at')->reject(fn (object $dish) => isset($kept[$dish->dish_id]));

            $result = [
                'added' => count($adds),
                'updated' => $updated,
                'removed' => $removed->pluck('dish_name')->values()->all(),
                'skipped' => $skipped,
                'approved' => 0,
            ];

            if (! $apply) {
                return $result;
            }

            Dish::deleteMany($removed->pluck('dish_id')->all());

            foreach (array_chunk($writes, 100) as $chunk) {
                DB::table('dishes')->upsert($chunk, ['dish_id'], ['dish_name', 'item_code', 'source_created_at', 'source_updated_at', 'is_active', 'deleted_at', 'updated_at']);
            }

            foreach (array_chunk($adds, 100) as $chunk) {
                DB::table('dishes')->insert($chunk);
            }

            // The "X Without Rice" rows point at their dish X (or at nothing), as the names are now.
            Dish::linkWithoutRiceItems();

            $result['approved'] = DishRequest::approveMatching(
                DB::table('dishes')->whereNull('deleted_at')->pluck('dish_id', 'dish_name')
                    ->mapWithKeys(fn ($id, $name) => [DishImport::fold((string) $name) => $id])->all()
            );

            return $result;
        });
    }

    // The sentence the person reads before confirming (`$done` false) and after.
    public static function summary(array $result, bool $done): string
    {
        $dishes = fn (int $count) => $count . ($count === 1 ? ' dish' : ' dishes');
        $some = fn (array $names) => implode(', ', array_map([Dish::class, 'label'], array_slice($names, 0, 8))) . (count($names) > 8 ? ', ...' : '');
        $sentences = [];

        if ($result['added']) {
            $sentences[] = $dishes($result['added']) . ($done ? ' added: fill in their details.' : ' to add.');
        }

        if ($result['updated']) {
            $sentences[] = $dishes($result['updated']) . ($done ? ' updated.' : ' to update.');
        }

        if ($result['removed']) {
            $sentences[] = $dishes(count($result['removed'])) . ($done ? ' removed.' : ' to REMOVE, not in the item list (' . $some($result['removed']) . ').');
        }

        if ($result['skipped']) {
            $sentences[] = count($result['skipped']) . ' item(s) skipped, same name as another (' . $some($result['skipped']) . ').';
        }

        if ($result['approved']) {
            $sentences[] = $result['approved'] . ' dish request(s) approved.';
        }

        return $sentences ? implode(' ', $sentences) : 'The masterlist is already up to date.';
    }

    private static function isActive(mixed $value): bool
    {
        return in_array(strtoupper(trim((string) $value)), ['TRUE', '1', 'Y', 'YES'], true);
    }

    private static function date(mixed $value): ?string
    {
        $time = str_starts_with((string) $value, '0000') ? false : strtotime((string) $value);

        return $time ? date('Y-m-d H:i:s', $time) : null;
    }
}
