<?php

namespace Tests\Feature;

use App\Models\Dish;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DishPriceHistoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_real_price_changes_are_recorded_with_who_made_them(): void
    {
        $user = $this->superAdmin();
        $this->actingAs($user);
        $dishId = Dish::createDish(['dish_name' => 'Adobo', 'price' => 100]);

        Dish::updateDish($dishId, ['price' => '100.00']);
        $this->assertCount(0, Dish::priceHistory($dishId));

        Dish::updateDish($dishId, ['price' => 120]);
        // The import's bulk path, with every column it sends.
        Dish::updateMany([[
            'dish_id' => $dishId, 'dish_name' => 'Adobo', 'description' => null, 'price' => 95.5, 'calories' => null,
            'main_ingredients' => null, 'includes_rice' => false, 'is_active' => true, 'dish_types' => null,
        ]]);

        $history = $this->getJson(route('dishes.edit', $dishId))->assertOk()->json('price_history');

        $this->assertSame([[120.0, 95.5], [100.0, 120.0]], array_map(
            fn (array $row) => [(float) $row['old_price'], (float) $row['new_price']],
            $history
        ));
        $this->assertSame($user->name, trim($history[0]['changed_by_name']));
    }
}
