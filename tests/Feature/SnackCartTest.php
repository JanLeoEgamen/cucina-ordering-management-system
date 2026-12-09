<?php

namespace Tests\Feature;

use App\Models\Dish;
use App\Models\Order;
use App\Models\PaymentMethod;
use App\Models\ReadyToEatMealSession;
use App\Models\ReadyToEatMealSessionDish;
use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

// Snack Cart Sessions: a second kind of session that runs beside the meal session, shares the
// menu and cart, and splits a mixed checkout into one order per session.
class SnackCartTest extends TestCase
{
    use RefreshDatabase;

    private function offer(bool $snack, float $price = 100, array $dish = []): ReadyToEatMealSessionDish
    {
        $factory = ReadyToEatMealSession::factory();
        $session = ($snack ? $factory->snackCart() : $factory)->create();

        return ReadyToEatMealSessionDish::factory()->create([
            'ready_to_eat_meal_session_id' => $session->ready_to_eat_meal_session_id,
            'dish_id' => Dish::factory()->create($dish + ['price' => $price, 'is_active' => true])->dish_id,
            'available_stock' => 10,
        ]);
    }

    private function cart(ReadyToEatMealSessionDish $meal, ReadyToEatMealSessionDish $cart, string $method): array
    {
        return [
            'ready_to_eat_meal_session_id' => $meal->ready_to_eat_meal_session_id,
            'snack_cart_session_id' => $cart->ready_to_eat_meal_session_id,
            'payment_method_id' => PaymentMethod::factory()->create(['method_name' => $method, 'is_active' => true])->method_id,
            'items' => [$meal->ready_to_eat_meal_session_dish_id => 1, $cart->ready_to_eat_meal_session_dish_id => 2],
        ];
    }

    public function test_one_session_of_each_kind_may_be_open_but_not_two_snack_ones(): void
    {
        $day = now()->addDay()->toDateString();
        $window = ['order_date' => $day, 'start_time' => '09:00', 'end_time' => '12:00'];
        $dish = Dish::factory()->create(['is_active' => true]);
        $posted = $window + ['dish_ids' => [$dish->dish_id], 'stocks' => [$dish->dish_id => 5]];
        $this->actingAs($this->superAdmin());

        $this->postJson(route('ready-to-eat-meal-sessions.store'), $posted)->assertOk();
        $this->postJson(route('snack-cart-sessions.store'), $posted)->assertOk();
        $this->postJson(route('snack-cart-sessions.store'), $posted)->assertStatus(422)->assertJsonValidationErrors('start_time');

        $this->assertSame(1, ReadyToEatMealSession::query()->where('session_type', ReadyToEatMealSession::SNACK_CART)->count());
        $this->getJson(route('snack-cart-sessions.index'), ['X-Requested-With' => 'XMLHttpRequest'])->assertJsonCount(1, 'data');
        $this->get(route('snack-cart-sessions.index'))->assertOk()->assertSee('Snack Cart Sessions');
    }

    public function test_each_kind_has_its_own_permissions_and_ids(): void
    {
        $meal = $this->offer(false);
        $cart = $this->offer(true);
        $this->actingAs($this->userWith('view snack-cart-sessions', 'delete snack-cart-sessions'));

        $this->get(route('ready-to-eat-meal-sessions.index'))->assertForbidden();
        $this->get(route('snack-cart-sessions.show', $cart->ready_to_eat_meal_session_id))->assertOk();
        // A meal session's id is not reachable through the snack cart routes.
        $this->get(route('snack-cart-sessions.show', $meal->ready_to_eat_meal_session_id))->assertNotFound();
        $this->deleteJson(route('snack-cart-sessions.destroy', $meal->ready_to_eat_meal_session_id))->assertNotFound();
        $this->assertNull(ReadyToEatMealSession::query()->find($meal->ready_to_eat_meal_session_id)->deleted_at);
    }

    public function test_the_menu_shows_both_sessions_with_the_location(): void
    {
        Setting::set(Setting::SNACK_CART_LOCATION, 'Lobby B');
        $meal = $this->offer(false, 100, ['dish_name' => 'Adobo']);
        $cart = $this->offer(true, 50, ['dish_name' => 'Siomai']);

        $this->actingAs($this->superAdmin())->get(route('menu.index'))
            ->assertOk()
            ->assertSee('Adobo')
            ->assertSee('View details of Siomai, Snack Cart')
            ->assertSee('View details of Adobo, Ready-To-Eat')
            ->assertDontSee('Siomai (Snack Cart)')
            ->assertSee('Collect any time at Lobby B')
            ->assertSee('Collect your Snack Cart items any time at Lobby B.')
            ->assertSee('data-snack-session-id="' . $cart->ready_to_eat_meal_session_id . '"', false);

        $this->getJson(route('menu.stock', [
            'ready_to_eat_meal_session_id' => $meal->ready_to_eat_meal_session_id,
            'snack_cart_session_id' => $cart->ready_to_eat_meal_session_id,
        ]))->assertOk()
            ->assertJsonPath('stock.' . $meal->ready_to_eat_meal_session_dish_id, 10)
            ->assertJsonPath('stock.' . $cart->ready_to_eat_meal_session_dish_id, 10);
    }

    public function test_a_mixed_cart_becomes_two_orders_with_their_own_proof_and_stock(): void
    {
        Storage::fake('public');
        $meal = $this->offer(false, 100);
        $cart = $this->offer(true, 50);

        $response = $this->actingAs($this->superAdmin())->post(route('orders.store'), $this->cart($meal, $cart, 'GCash') + [
            'reference_number' => 'REF-12345',
            'proof_of_payment' => UploadedFile::fake()->image('proof.jpg'),
        ], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('total_amount', 200);

        [$first, $second] = Order::query()->orderBy('order_id')->get()->all();

        $this->assertSame($first->order_number . ' & ' . $second->order_number, $response->json('order_number'));
        $this->assertSame([100.0, 100.0], [(float) $first->total_amount, (float) $second->total_amount]);
        $this->assertNotNull($first->checkout_group);
        $this->assertSame($first->checkout_group, $second->checkout_group);
        // The snack cart order is ready at once; the meal waits for staff.
        $this->assertNull($first->ready_at);
        $this->assertNotNull($second->ready_at);

        $proofs = \DB::table('payments')->orderBy('order_id')->pluck('proof_of_payment')->all();
        $this->assertNotSame($proofs[0], $proofs[1]);
        Storage::disk('public')->assertExists($proofs);

        $this->assertSame(9, (int) $meal->fresh()->available_stock);
        $this->assertSame(8, (int) $cart->fresh()->available_stock);

        // The Payments feed says which session each order is from.
        $names = collect($this->getJson(route('payments.index'), ['X-Requested-With' => 'XMLHttpRequest'])->json('data'))
            ->pluck('session_name', 'order_number');
        $this->assertSame('Ready-To-Eat', $names[$first->order_number]);
        $this->assertSame('Snack Cart', $names[$second->order_number]);

        // One reference on the two orders of one checkout is not a repeated reference.
        $repeated = \App\Models\Payment::repeatedReferences(now()->subDay()->toDateTimeString(), now()->addDay()->toDateTimeString(), 10);
        $this->assertCount(0, $repeated['groups']);
    }

    public function test_a_discount_is_shared_out_so_the_orders_add_up_to_what_was_shown(): void
    {
        Setting::setDiscountMode('orders');
        // 10% of 0.05 rounds up twice (0.01 + 0.01) but is 0.02 on 0.15: the last order takes the rest.
        $meal = $this->offer(false, 0.05);
        $cart = $this->offer(true, 0.05);
        $discount = \App\Models\Discount::createDiscount(['discount_name' => 'Staff', 'percent' => 10, 'requires_proof' => false, 'is_active' => true]);

        $this->actingAs($this->superAdmin())->postJson(route('orders.store'), $this->cart($meal, $cart, PaymentMethod::CASH_ON_PICKUP) + ['discount_id' => $discount])
            ->assertOk()->assertJsonPath('total_amount', 0.13);

        $this->assertEqualsWithDelta(0.13, (float) Order::query()->sum('total_amount'), 0.0001);
        $this->assertEqualsWithDelta(0.02, (float) Order::query()->sum('discount_amount'), 0.0001);
    }

    public function test_a_snack_plate_cannot_go_without_rice_and_nothing_is_stored(): void
    {
        $meal = $this->offer(false, 100);
        $cart = $this->offer(true, 50);

        // Both can go without rice: the choice is still the meal's only.
        Setting::setRiceLess(10);
        foreach ([$meal, $cart] as $line) {
            Dish::factory()->create(['dish_name' => 'Plain ' . $line->dish_id . ' Without Rice', 'without_rice_of' => $line->dish_id, 'price' => 0]);
        }

        $this->actingAs($this->superAdmin())->postJson(route('orders.store'), $this->cart($meal, $cart, PaymentMethod::CASH_ON_PICKUP) + [
            'ala_carte' => [$cart->ready_to_eat_meal_session_dish_id => 1],
        ])->assertStatus(422);

        $this->assertSame(0, Order::query()->count());
        $this->assertSame(10, (int) $cart->fresh()->available_stock);
    }

    public function test_a_snack_only_order_needs_no_meal_session_and_says_where_to_collect(): void
    {
        Setting::set(Setting::SNACK_CART_LOCATION, 'Lobby B');
        $cart = $this->offer(true, 50);
        $user = $this->superAdmin();

        $this->actingAs($user)->postJson(route('orders.store'), [
            'snack_cart_session_id' => $cart->ready_to_eat_meal_session_id,
            'payment_method_id' => PaymentMethod::factory()->create(['method_name' => PaymentMethod::CASH_ON_PICKUP, 'is_active' => true])->method_id,
            'items' => [$cart->ready_to_eat_meal_session_dish_id => 1],
        ])->assertOk();

        $this->assertNull(Order::query()->first()->checkout_group);
        $this->assertStringContainsString('Lobby B', (string) \DB::table('user_notifications')->where('user_id', $user->id)->value('body'));
        $this->get(route('my-orders.index'))->assertOk()->assertSee('at Lobby B');
    }

    public function test_the_rename_migration_moves_what_was_stored_under_the_old_name(): void
    {
        $this->superAdmin();
        $session = ReadyToEatMealSession::factory()->create();
        \DB::table('ready_to_eat_meal_sessions')->where('ready_to_eat_meal_session_id', $session->ready_to_eat_meal_session_id)->update(['session_type' => 'trolley_cart']);
        \DB::table('permissions')->where('name', 'view snack-cart-sessions')->update(['name' => 'view trolley-cart-sessions']);
        $id = \DB::table('permissions')->where('name', 'view trolley-cart-sessions')->value('id');
        Setting::set('trolley_cart.location', 'Gate 2');

        (require database_path('migrations/2026_12_03_130000_rename_trolley_cart_to_snack_cart.php'))->up();

        $this->assertSame(ReadyToEatMealSession::SNACK_CART, \DB::table('ready_to_eat_meal_sessions')->where('ready_to_eat_meal_session_id', $session->ready_to_eat_meal_session_id)->value('session_type'));
        // Same row, so everyone who held it still does.
        $this->assertSame($id, \DB::table('permissions')->where('name', 'view snack-cart-sessions')->value('id'));
        $this->assertSame('Gate 2', \DB::table('settings')->where('key', 'snack_cart.location')->value('value'));
    }

    public function test_the_location_is_saved_in_system_configuration(): void
    {
        $this->actingAs($this->superAdmin())->putJson(route('settings.update'), [
            'session_start_time' => '09:00',
            'session_end_time' => '17:00',
            'snack_cart_location' => 'Gate 2',
        ])->assertOk();

        $this->assertSame('Gate 2', Setting::snackCartLocation());
    }
}
