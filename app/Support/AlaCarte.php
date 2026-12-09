<?php

namespace App\Support;

use App\Exceptions\AlaCarteRefusedException;
use Illuminate\Support\Collection;

// Ala carte = a plate WITHOUT its rice. A dish can go without rice while an active "X Without Rice" item is linked to it (dishes.without_rice_of)
// and System Configuration says how much less such a plate costs; no linked item or no amount, no choice. Shared by the regular checkout (OrderController) and the pre-order checkout
// (PreOrderController) so both do exactly the same thing:
//
//   rules() / clean()   the request fields a checkout accepts
//   prices()            which dishes of a menu have the choice, and at what price
//   judge()             check the customer's counts against the dishes, found NOW
//   lines()             split one dish into its "with rice" and "without rice" order lines
//   suffix()            the words printed after a dish's name on a line sold without rice
//
// A menu row carries `no_rice_price`, null when there is no such choice (see Dish::noRicePriceSql). The server does all the math; the JavaScript only previews it.
class AlaCarte
{
    // The request fields of a checkout. ala_carte[menu row id] = how many of that dish's plates are
    // WITHOUT rice; expected_no_rice_prices[menu row id] = the price the cart showed for one of them.
    // Whether it may be used is judged in judge(), not by a rule, so the answer can carry fresh prices.
    public static function rules(): array
    {
        return [
            'ala_carte' => ['nullable', 'array'],
            'ala_carte.*' => ['integer', 'min:1', 'max:100000'],
            'expected_no_rice_prices' => ['nullable', 'array'],
            'expected_no_rice_prices.*' => ['numeric', 'min:0'],
        ];
    }

    // The posted counts as [int id => int count], keeping only positive ones (like the items).
    public static function clean(mixed $raw): array
    {
        $counts = [];

        foreach ((array) $raw as $id => $count) {
            if (is_numeric($id) && (int) $count > 0) {
                $counts[(int) $id] = (int) $count;
            }
        }

        return $counts;
    }

    // The words after the dish's name on a line sold without rice ("Adobo (no rice)").
    public static function suffix(): string
    {
        return ' (' . __('no rice') . ')';
    }

    // Menu row id => the price of one plate without rice, for the dishes that have the choice. What the
    // menu page is drawn with, and what a refused order sends back. `$idField` is the rows' id column.
    public static function prices(iterable $offered, string $idField): array
    {
        $prices = [];

        foreach ($offered as $dish) {
            if ($dish->no_rice_price !== null) {
                $prices[(int) $dish->{$idField}] = $dish->no_rice_price;
            }
        }

        return $prices;
    }

    // Judge what the customer asked for and return it as [id => count] (empty when nothing was asked).
    // Throws AlaCarteRefusedException (show its message with the fresh prices) when it cannot be sold.
    // $validated holds `items` and the cleaned `ala_carte`; $offered is the menu keyed by id.
    public static function judge(array $validated, Collection $offered): array
    {
        $counts = $validated['ala_carte'] ?? [];

        foreach ($counts as $id => $count) {
            $dish = $offered->get((int) $id);

            // A dish that left the menu is refused by the caller's own "no longer on the menu" check.
            if (! $dish) {
                continue;
            }

            if ($count > (int) ($validated['items'][$id] ?? 0)) {
                throw new AlaCarteRefusedException('You asked for more plates of ' . $dish->dish_name . ' without rice than you ordered.');
            }

            if ($dish->no_rice_price === null) {
                throw new AlaCarteRefusedException($dish->dish_name . ' cannot be ordered without rice.');
            }

            $expected = $validated['expected_no_rice_prices'][$id] ?? null;

            if ($expected !== null && round((float) $expected, 2) !== $dish->no_rice_price) {
                throw new AlaCarteRefusedException('The price changed: ' . $dish->dish_name . ' without rice is now ₱'
                    . number_format($dish->no_rice_price, 2) . ' (was ₱' . number_format((float) $expected, 2) . ').');
            }
        }

        return $counts;
    }

    // One menu dish as order lines: the plates WITH rice at the dish's price, and the plates WITHOUT rice
    // at the price without rice. Cents, not floats: 3 x 0.10 must be 0.30. The lines carry only the
    // price columns and `no_rice`; the caller adds its own ids and names.
    public static function lines(object $dish, int $quantity, int $withoutRice): array
    {
        $withoutRice = $dish->no_rice_price === null ? 0 : max(0, min($withoutRice, $quantity));
        $withRice = $quantity - $withoutRice;
        $lines = [];

        if ($withRice > 0) {
            $lines[] = [
                'quantity' => $withRice,
                'unit_price' => (float) $dish->price,
                'sub_total' => round((float) $dish->price * $withRice, 2),
                'no_rice' => false,
            ];
        }

        if ($withoutRice > 0) {
            $lines[] = [
                'quantity' => $withoutRice,
                'unit_price' => $dish->no_rice_price,
                'sub_total' => round($dish->no_rice_price * $withoutRice, 2),
                'no_rice' => true,
            ];
        }

        return $lines;
    }
}
