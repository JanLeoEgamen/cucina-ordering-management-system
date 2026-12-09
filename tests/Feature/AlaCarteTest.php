<?php

namespace Tests\Feature;

use App\Models\Dish;
use App\Models\DishType;
use App\Models\Discount;
use App\Models\OrderItem;
use App\Models\ReadyToEatMealSession;
use App\Models\PaymentMethod;
use App\Models\PreOrderItem;
use App\Models\PreOrderSession;
use App\Models\PreOrderSessionDish;
use App\Models\ReadyToEatMealSessionDish;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

// Ala carte: a plate WITHOUT its rice. A dish can go without rice while an active "X Without Rice" item is
// linked to it (dishes.without_rice_of, written by the item sync), System Configuration says how much less such a plate costs, and the customer picks
// how many plates go without rice at checkout (regular orders and pre-orders). The server does all the math.
class AlaCarteTest extends TestCase
{
    use RefreshDatabase;

    private ReadyToEatMealSession $session;

    private ReadyToEatMealSessionDish $line;

    private PaymentMethod $cash;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Storage::fake('local');

        $this->session = ReadyToEatMealSession::factory()->create();
        // Adobo at ₱100, ₱20 less without rice: ₱80.
        Setting::setRiceLess(20);
        $this->line = ReadyToEatMealSessionDish::factory()->create([
            'ready_to_eat_meal_session_id' => $this->session->ready_to_eat_meal_session_id,
            'dish_id' => Dish::factory()->withoutRice()->create(['dish_name' => 'Adobo', 'price' => 100])->dish_id,
            'available_stock' => 10,
        ]);
        $this->cash = PaymentMethod::factory()->create(['method_name' => PaymentMethod::CASH_ON_PICKUP]);
    }

    private function customer(): User
    {
        return $this->userWith('view menu', 'create orders', 'view my orders');
    }

    private function place(array $extra = [], int $quantity = 3)
    {
        return $this->actingAs($this->customer())->postJson(route('orders.store'), $extra + [
            'ready_to_eat_meal_session_id' => $this->session->ready_to_eat_meal_session_id,
            'payment_method_id' => $this->cash->method_id,
            'items' => [$this->line->ready_to_eat_meal_session_dish_id => $quantity],
        ]);
    }

    private function noRice(int $count): array
    {
        return ['ala_carte' => [$this->line->ready_to_eat_meal_session_dish_id => $count]];
    }

    private function orderId(): int
    {
        return (int) DB::table('orders')->orderByDesc('order_id')->value('order_id');
    }

    private function stock(): int
    {
        return (int) DB::table('ready_to_eat_meal_session_dishes')->where('ready_to_eat_meal_session_dish_id', $this->line->ready_to_eat_meal_session_dish_id)->value('available_stock');
    }

    // What System Configuration takes off a plate without rice (0 = not offered).
    private function less(float $amount): void
    {
        Setting::setRiceLess($amount);
    }
    private function poll()
    {
        return $this->actingAs($this->customer())
            ->getJson(route('menu.stock', ['ready_to_eat_meal_session_id' => $this->session->ready_to_eat_meal_session_id]))
            ->assertOk();
    }

    /* -------- the mark on the Dish Masterlist -------- */

    private function saveDish(int $dishId, array $extra = [])
    {
        return $this->actingAs($this->superAdmin())->putJson(route('dishes.update', $dishId), $extra + [
            'dish_types' => [DishType::factory()->create()->dish_type_id],
            'dish_name' => DB::table('dishes')->where('dish_id', $dishId)->value('dish_name'),
            'price' => '100',
            'is_active' => '1',
        ]);
    }

    private function marked(int $dishId): bool
    {
        return DB::table('dishes')->where('without_rice_of', $dishId)->where('is_active', 1)->whereNull('deleted_at')->exists();
    }

    public function test_the_item_is_a_record_and_no_screen_lists_it(): void
    {
        $this->assertTrue($this->marked($this->line->dish_id));
        $this->assertDatabaseHas('dishes', ['dish_name' => 'Adobo Without Rice']);

        $this->assertSame(['Adobo'], Dish::getAll()->pluck('dish_name')->all());
        $this->assertSame(['Adobo'], array_column(Dish::forImport(), 'dish_name'));
        $this->actingAs($this->superAdmin())->get(route('dishes.bulk-edit'))->assertOk()->assertDontSee('Adobo Without Rice');
    }

    public function test_no_form_changes_the_link(): void
    {
        $this->saveDish($this->line->dish_id, ['without_rice' => '0', 'without_rice_of' => 5])->assertOk();
        $this->assertTrue($this->marked($this->line->dish_id));

        $plain = Dish::factory()->create(['dish_name' => 'Sinigang']);
        $this->saveDish($plain->dish_id, ['without_rice' => '1'])->assertOk();
        $this->assertFalse($this->marked($plain->dish_id));
    }
    public function test_the_edit_drawer_carries_the_mark(): void
    {
        $this->assertEquals(1, $this->actingAs($this->superAdmin())->getJson(route('dishes.edit', $this->line->dish_id))->assertOk()->json('without_rice'));
    }

    public function test_the_bulk_edit_never_touches_the_link(): void
    {
        $id = $this->line->dish_id;
        DB::table('dishes')->where('dish_id', $id)->update(['item_code' => '1', 'price' => 0]);

        $this->actingAs($this->userWith('view dishes', 'edit dishes'))->postJson(route('dishes.bulk-edit.save'), ['preview' => false, 'rows' => [
            ['id' => $id, 'types' => [DishType::factory()->create()->dish_type_id], 'price' => '110', 'calories' => '', 'description' => ''],
        ]])->assertOk();

        $this->assertEquals(110, DB::table('dishes')->where('dish_id', $id)->value('price'));
        $this->assertTrue($this->marked($id));
    }
    private function storedPrice(): float
    {
        return (float) DB::table('dishes')->where('dish_name', 'Adobo Without Rice')->value('price');
    }

    public function test_the_stored_price_without_rice_follows_the_dish_price(): void
    {
        // The edit form.
        $this->saveDish($this->line->dish_id, ['price' => '150'])->assertOk();
        $this->assertSame(130.0, $this->storedPrice());

        // The bulk edit.
        $this->actingAs($this->userWith('view dishes', 'edit dishes'))->postJson(route('dishes.bulk-edit.save'), ['preview' => false, 'rows' => [
            ['id' => $this->line->dish_id, 'types' => [DishType::factory()->create()->dish_type_id], 'price' => '110', 'calories' => '', 'description' => ''],
        ]])->assertOk();
        $this->assertSame(90.0, $this->storedPrice());
    }

    public function test_the_stored_price_without_rice_follows_the_amount_in_the_settings(): void
    {
        Setting::setRiceLess(35);
        $this->assertSame(65.0, $this->storedPrice());

        // More than the plate costs: never a negative price.
        Setting::setRiceLess(500);
        $this->assertSame(0.0, $this->storedPrice());

        // Nothing taken off: the dish's own price.
        Setting::setRiceLess(0);
        $this->assertSame(100.0, $this->storedPrice());
    }

    public function test_the_price_of_the_without_rice_row_leaves_the_price_history_alone(): void
    {
        $before = DB::table('dish_price_histories')->count();
        $this->saveDish($this->line->dish_id, ['price' => '150'])->assertOk();

        // One entry, for the dish itself.
        $this->assertSame($before + 1, DB::table('dish_price_histories')->count());
        $this->assertSame(0, DB::table('dish_price_histories')->where('dish_id', DB::table('dishes')->where('dish_name', 'Adobo Without Rice')->value('dish_id'))->count());
    }
    /* -------- the menu -------- */

    public function test_the_menu_tells_the_page_the_price_without_rice(): void
    {
        $html = $this->actingAs($this->customer())->get(route('menu.index'))->assertOk()->getContent();

        $this->assertStringContainsString('data-ala-carte=\'{"prices":{"' . $this->line->ready_to_eat_meal_session_dish_id . '":80}}\'', $html);
    }

    public function test_no_choice_without_the_item_without_an_amount_or_with_nothing_left_to_pay(): void
    {
        $cases = [
            'no amount' => fn () => $this->less(0),
            'nothing left to pay' => fn () => $this->less(100),
            'more than the price' => fn () => $this->less(150),
            'item switched off' => fn () => DB::table('dishes')->where('without_rice_of', $this->line->dish_id)->update(['is_active' => 0]),
            'item removed' => fn () => DB::table('dishes')->where('without_rice_of', $this->line->dish_id)->update(['deleted_at' => now()]),
            'no item' => fn () => DB::table('dishes')->where('without_rice_of', $this->line->dish_id)->update(['without_rice_of' => null]),
        ];

        foreach ($cases as $why => $change) {
            $this->less(20);
            DB::table('dishes')->where('dish_name', 'Adobo Without Rice')->update(['without_rice_of' => $this->line->dish_id, 'is_active' => 1, 'deleted_at' => null]);
            $change();

            $this->assertSame([], $this->poll()->json('ala_carte.prices'), $why);
            $this->place($this->noRice(1))->assertStatus(422)
                ->assertJsonFragment(['message' => 'Adobo cannot be ordered without rice. Please review your cart.']);
        }

        $this->assertDatabaseCount('orders', 0);
    }
    public function test_the_stock_poll_carries_the_price_without_rice(): void
    {
        $id = $this->line->ready_to_eat_meal_session_dish_id;

        $this->poll()->assertJsonPath('ala_carte.prices.' . $id, 80);

        $this->less(10);

        $this->poll()->assertJsonPath('ala_carte.prices.' . $id, 90)->assertJsonPath('prices.' . $id, 100);
    }

    /* -------- placing an order -------- */

    public function test_plates_without_rice_are_their_own_line_at_the_price_without_rice(): void
    {
        $this->place($this->noRice(1) + ['expected_no_rice_prices' => [$this->line->ready_to_eat_meal_session_dish_id => 80]])
            ->assertOk()
            // 2 x 100 + 1 x 80
            ->assertJsonPath('total_amount', 280);

        $orderId = $this->orderId();
        $lines = OrderItem::ofOrder($orderId);

        $this->assertCount(2, $lines);
        $this->assertSame(['Adobo', 2, 100.0, 200.0, false], [$lines[0]['dish_name'], $lines[0]['quantity'], $lines[0]['unit_price'], $lines[0]['sub_total'], $lines[0]['no_rice']]);
        $this->assertSame(['Adobo (no rice)', 1, 80.0, 80.0, true], [$lines[1]['dish_name'], $lines[1]['quantity'], $lines[1]['unit_price'], $lines[1]['sub_total'], $lines[1]['no_rice']]);

        $this->assertEquals(280, DB::table('payments')->where('order_id', $orderId)->value('amount'));

        // Every plate holds stock, with or without rice.
        $this->assertSame(7, $this->stock());
    }

    public function test_every_plate_without_rice_and_none_at_all_still_work(): void
    {
        $this->place($this->noRice(3))->assertOk()->assertJsonPath('total_amount', 240);
        $this->assertCount(1, OrderItem::ofOrder($this->orderId()));

        $this->place([])->assertOk()->assertJsonPath('total_amount', 300);
        $this->assertFalse(OrderItem::ofOrder($this->orderId())[0]['no_rice']);
    }

    public function test_a_discount_takes_its_percent_of_the_price_without_rice(): void
    {
        Setting::setDiscountMode('orders');
        $discount = Discount::factory()->create(['discount_name' => 'Staff', 'percent' => 10, 'requires_proof' => false]);

        // 2 x 100 + 1 x 80 = 280; 10% off = 252
        $this->place($this->noRice(1) + ['discount_id' => $discount->discount_id])
            ->assertOk()->assertJsonPath('subtotal_amount', 280)->assertJsonPath('total_amount', 252);
    }

    public function test_more_plates_without_rice_than_ordered_are_refused(): void
    {
        $this->place($this->noRice(4), 3)->assertStatus(422);
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_a_price_that_moved_since_the_cart_was_drawn_is_refused_with_the_new_one(): void
    {
        $id = $this->line->ready_to_eat_meal_session_dish_id;
        $this->less(30);

        $this->place($this->noRice(1) + ['expected_no_rice_prices' => [$id => 80]])
            ->assertStatus(422)
            ->assertJsonPath('ala_carte.prices.' . $id, 70);

        $this->assertDatabaseCount('orders', 0);

        $this->place($this->noRice(1) + ['expected_no_rice_prices' => [$id => 70]])->assertOk()->assertJsonPath('total_amount', 270);
    }

    public function test_a_posted_price_cannot_be_trusted_the_server_prices_it(): void
    {
        $this->place($this->noRice(1) + ['unit_price' => 1, 'total_amount' => 1])->assertOk()->assertJsonPath('total_amount', 280);
    }

    public function test_changing_prices_later_never_rewrites_a_placed_order(): void
    {
        $this->place($this->noRice(1))->assertOk();
        $orderId = $this->orderId();

        $this->less(50);
        DB::table('dishes')->where('dish_id', $this->line->dish_id)->update(['price' => 120]);

        $this->assertSame(80.0, OrderItem::ofOrder($orderId)[1]['unit_price']);
        $this->assertEquals(280, DB::table('orders')->where('order_id', $orderId)->value('total_amount'));
    }

    public function test_cancelling_gives_back_the_plates_of_both_lines(): void
    {
        $this->place($this->noRice(1))->assertOk();
        $this->assertSame(7, $this->stock());

        $this->assertSame([$this->line->ready_to_eat_meal_session_dish_id => 3], OrderItem::takenByOrder($this->orderId()));

        $this->actingAs($this->superAdmin())->postJson(route('orders.cancel', $this->orderId()))->assertOk();

        $this->assertSame(10, $this->stock());
    }

    public function test_the_order_feeds_print_the_line_as_no_rice(): void
    {
        $this->place($this->noRice(1))->assertOk();

        $items = OrderItem::itemsByOrder([$this->orderId()])->get($this->orderId());

        $this->assertSame(['Adobo', 'Adobo (no rice)'], array_column($items, 'dish_name'));
    }

    /* -------- pre-orders -------- */

    private function preOrderLine(): array
    {
        $session = PreOrderSession::factory()->create(['min_quantity' => 10]);
        $line = PreOrderSessionDish::factory()->create([
            'pre_order_session_id' => $session->pre_order_session_id,
            'dish_id' => Dish::factory()->withoutRice(20)->create(['dish_name' => 'Pancit', 'price' => 100])->dish_id,
        ]);

        return [$session, $line];
    }

    private function placePreOrder(PreOrderSession $session, PreOrderSessionDish $line, array $extra = [], int $quantity = 10)
    {
        return $this->actingAs($this->userWith('view pre-order-menu', 'create pre-orders', 'view my pre-orders'))
            ->postJson(route('pre-orders.store'), $extra + [
                'pre_order_session_id' => $session->pre_order_session_id,
                'payment_method_id' => $this->cash->method_id,
                'items' => [$line->pre_order_session_dish_id => $quantity],
            ]);
    }

    public function test_a_pre_order_can_have_plates_without_rice(): void
    {
        [$session, $line] = $this->preOrderLine();

        // 6 x 100 + 4 x 80 = 920; all 10 plates still count toward the minimum.
        $this->placePreOrder($session, $line, ['ala_carte' => [$line->pre_order_session_dish_id => 4]])
            ->assertOk()->assertJsonPath('total_amount', 920)->assertJsonPath('plates', 10);

        $items = PreOrderItem::itemsByOrder([(int) DB::table('pre_orders')->value('pre_order_id')])->first();

        $this->assertSame(['Pancit', 6, 100.0, false], [$items[0]['dish_name'], $items[0]['quantity'], $items[0]['unit_price'], $items[0]['no_rice']]);
        $this->assertSame(['Pancit (no rice)', 4, 80.0, true], [$items[1]['dish_name'], $items[1]['quantity'], $items[1]['unit_price'], $items[1]['no_rice']]);
    }

    public function test_a_pre_order_refuses_a_moved_price_and_too_many_plates(): void
    {
        [$session, $line] = $this->preOrderLine();
        $id = $line->pre_order_session_dish_id;

        $this->placePreOrder($session, $line, ['ala_carte' => [$id => 11]])->assertStatus(422);
        $this->placePreOrder($session, $line, ['ala_carte' => [$id => 4], 'expected_no_rice_prices' => [$id => 60]])
            ->assertStatus(422)->assertJsonPath('ala_carte.prices.' . $id, 80);

        $this->assertDatabaseCount('pre_orders', 0);
    }

    public function test_the_pre_order_menu_has_the_rice_row_only_for_dishes_with_an_amount(): void
    {
        [$session] = $this->preOrderLine();
        PreOrderSessionDish::factory()->create([
            'pre_order_session_id' => $session->pre_order_session_id,
            'dish_id' => Dish::factory()->create(['price' => 50])->dish_id,
        ]);

        $html = $this->actingAs($this->userWith('view pre-order-menu', 'create pre-orders'))
            ->get(route('pre-order-menu.index'))->assertOk()->getContent();

        $this->assertSame(1, substr_count($html, 'data-rice-row'));
    }
}
