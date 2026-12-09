<?php

namespace Tests\Feature;

use App\Models\Dish;
use App\Models\DishType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DishTest extends TestCase
{
    use RefreshDatabase;

    private function user(): User
    {
        // The CRUD routes are permission gated (see DishController::middleware()).
        return $this->superAdmin();
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'dish_types' => [DishType::factory()->create()->dish_type_id],
            'dish_name' => 'Grilled Chicken',
            'description' => 'Charcoal grilled',
            'image' => UploadedFile::fake()->image('dish.jpg'),
            'price' => '12.50',
            'calories' => 480,
            'is_active' => '1',
        ], $overrides);
    }

    /**
     * The table feed is the index route answering its own AJAX request.
     */
    private function feed(string $route, array $parameters = [])
    {
        return $this->actingAs($this->user())
            ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->getJson(route($route, $parameters));
    }

    public function test_guests_cannot_reach_the_dish_pages(): void
    {
        $this->get(route('dishes.index'))->assertRedirect(route('login'));
        $this->getJson(route('dishes.index'))->assertUnauthorized();
    }

    public function test_the_table_feed_lists_live_dishes_with_their_action_urls(): void
    {
        $type = DishType::factory()->create(['type_name' => 'Mains']);
        $live = Dish::factory()->create(['dish_name' => 'Live Dish']);
        $live->dishTypes()->attach($type->dish_type_id);
        $gone = Dish::factory()->create(['dish_name' => 'Gone Dish']);
        $gone->dishTypes()->attach($type->dish_type_id);
        $gone->delete();

        $rows = $this->feed('dishes.index')->assertOk()->json('data');

        $this->assertCount(1, $rows);
        $this->assertSame('Live Dish', $rows[0]['dish_name']);
        $this->assertSame([['dish_type_id' => $type->dish_type_id, 'type_name' => 'Mains']], $rows[0]['dish_types']);
        $this->assertSame($live->image, $rows[0]['image']);

        // Status and actions are rendered server side, so the URLs travel with them.
        $this->assertStringContainsString('<span', $rows[0]['is_active']);
        $this->assertStringContainsString(__('Active'), $rows[0]['is_active']);
        $this->assertStringContainsString(route('dishes.edit', $live->dish_id), $rows[0]['action']);
        $this->assertStringContainsString(route('dishes.update', $live->dish_id), $rows[0]['action']);
        // Nobody deletes a dish by hand.
        $this->assertStringNotContainsString('data-row-action="delete"', $rows[0]['action']);
        $this->assertStringContainsString('data-row-action="view"', $rows[0]['action']);
        $this->assertStringContainsString('data-view-url="' . route('dishes.edit', $live->dish_id) . '"', $rows[0]['action']);

        $this->assertArrayNotHasKey('update_url', $rows[0]);
        $this->assertArrayNotHasKey('delete_url', $rows[0]);
        $this->assertArrayNotHasKey('restore_url', $rows[0]);
    }

    public function test_the_edit_endpoint_returns_the_record_for_the_drawer(): void
    {
        $type = DishType::factory()->create(['type_name' => 'Mains']);
        $dish = Dish::factory()->create(['dish_name' => 'Editable']);
        $dish->dishTypes()->attach($type->dish_type_id);

        $this->actingAs($this->user())
            ->getJson(route('dishes.edit', $dish->dish_id))
            ->assertOk()
            ->assertJsonPath('dish_name', 'Editable')
            ->assertJsonPath('dish_types.0.type_name', 'Mains')
            ->assertJsonStructure([
                'dish_id', 'dish_name', 'description', 'dish_types',
                'image', 'price', 'calories', 'is_active',
            ]);
    }

    public function test_the_edit_endpoint_carries_the_status_badge_for_the_view_drawer(): void
    {
        $dish = Dish::factory()->create(['dish_name' => 'Hidden', 'is_active' => false]);

        $response = $this->actingAs($this->user())
            ->getJson(route('dishes.edit', $dish->dish_id))
            ->assertOk();

        $this->assertStringContainsString('data-status="inactive"', $response->json('status'));
        $this->assertStringContainsString(__('Inactive'), $response->json('status'));
    }

    public function test_the_edit_endpoint_and_the_writes_answer_404_for_missing_dishes(): void
    {
        $user = $this->user();
        $dish = Dish::factory()->create(['dish_name' => 'Doomed']);
        $id = $dish->dish_id;
        $dish->delete();

        $this->actingAs($user)->getJson(route('dishes.edit', $id))->assertNotFound();
        $this->actingAs($user)->put(route('dishes.update', $id), $this->payload())->assertNotFound();

        $this->assertSoftDeleted('dishes', ['dish_id' => $id]);
        $this->assertDatabaseHas('dishes', ['dish_id' => $id, 'dish_name' => 'Doomed']);
    }

    public function test_index_renders_the_table_and_both_drawers(): void
    {
        $this->actingAs($this->user())->get(route('dishes.index'))
            ->assertOk()
            ->assertSee('id="dishes-table"', false)
            ->assertSee('>#</th>', false)
            ->assertSee('>Image</th>', false)
            ->assertSee('data-view-mode="table"', false)
            ->assertSee('data-view-mode="card"', false)
            ->assertSee('id="dishes-cards"', false)
            ->assertSee('id="request-dish-form"', false)
            ->assertSee('id="edit-dish-form"', false);
    }

    // Send the edit form for a dish that is not linked to the item list; returns its id.
    private function save(array $payload, ?int $dishId = null): int
    {
        $dishId ??= Dish::factory()->create(['image' => null])->dish_id;

        $this->actingAs($this->user())->put(route('dishes.update', $dishId), $payload)->assertOk();

        return $dishId;
    }

    public function test_there_is_no_way_to_create_a_dish_by_hand(): void
    {
        $this->actingAs($this->superAdmin())->post('/dishes', $this->payload())->assertStatus(405);
    }

    public function test_a_dish_can_carry_several_dish_types(): void
    {
        $main = DishType::factory()->create(['type_name' => 'Mains']);
        $salad = DishType::factory()->create(['type_name' => 'Salads']);

        $this->save($this->payload([
            'dish_name' => 'Mixed Plate',
            'dish_types' => [$main->dish_type_id, $salad->dish_type_id],
        ]));

        $dish = Dish::getAll()->firstWhere('dish_name', 'Mixed Plate');

        $this->assertSame(['Mains', 'Salads'], array_column($dish->dish_types, 'type_name'));
    }

    public function test_a_synced_dish_keeps_its_name_and_status_whatever_is_posted(): void
    {
        $dish = Dish::factory()->create(['dish_name' => 'SAUSAGE ROLL', 'price' => 0, 'is_active' => true]);
        DB::table('dishes')->update(['item_code' => '40000010']);

        $this->save($this->payload(['dish_name' => 'Renamed', 'is_active' => '0', 'price' => '45']), $dish->dish_id);

        $this->assertDatabaseHas('dishes', ['dish_name' => 'SAUSAGE ROLL', 'is_active' => true, 'price' => 45]);
    }

    public function test_updating_a_dish_replaces_its_dish_types(): void
    {
        $main = DishType::factory()->create(['type_name' => 'Mains']);
        $salad = DishType::factory()->create(['type_name' => 'Salads']);

        $dish = Dish::factory()->create(['dish_name' => 'Switcher']);
        $dish->dishTypes()->attach($main->dish_type_id);

        $this->actingAs($this->user())
            ->put(route('dishes.update', $dish), $this->payload(['dish_types' => [$salad->dish_type_id]]))
            ->assertOk();

        $this->assertSame(['Salads'], array_column(Dish::typesOfDish($dish->dish_id), 'type_name'));
    }

    public function test_an_unchecked_toggle_stores_an_inactive_dish(): void
    {
        // The availability toggle posts nothing for the checkbox and "0" for its
        // hidden companion, which is exactly what this covers.
        $this->save($this->payload(['is_active' => '0']));

        $this->assertDatabaseHas('dishes', ['dish_name' => 'Grilled Chicken', 'is_active' => false]);
    }

    /**
     * @return list<array{0: string, 1: mixed, 2: string}>
     */
    public static function invalidPayloads(): array
    {
        return [
            'dish_name missing' => ['dish_name', null, 'dish_name'],
            'dish_name too long' => ['dish_name', str_repeat('a', 256), 'dish_name'],
            'unknown dish type' => ['dish_types', [99999], 'dish_types.0'],
            'price missing' => ['price', null, 'price'],
            'price not numeric' => ['price', 'free', 'price'],
            'price negative' => ['price', '-1', 'price'],
            'calories negative' => ['calories', -5, 'calories'],
            'calories not an integer' => ['calories', 'lots', 'calories'],
            'image not an image' => ['image', UploadedFile::fake()->create('document.pdf', 100, 'application/pdf'), 'image'],
            'image too large' => ['image', UploadedFile::fake()->image('large.jpg')->size(2500), 'image'],
        ];
    }

    #[DataProvider('invalidPayloads')]
    public function test_validation_rejects_invalid_input(string $field, mixed $value, string $expectedError): void
    {
        $payload = $this->payload([$field => $value]);

        $dish = Dish::factory()->create(['dish_name' => 'Untouched']);

        $this->actingAs($this->user())
            ->withHeaders(['Accept' => 'application/json'])
            ->put(route('dishes.update', $dish->dish_id), $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors($expectedError);

        $this->assertDatabaseHas('dishes', ['dish_id' => $dish->dish_id, 'dish_name' => 'Untouched']);
    }

    public function test_nullable_columns_may_be_omitted(): void
    {
        $payload = array_diff_key($this->payload(), array_flip(['description', 'image', 'calories']));

        $dishId = Dish::factory()->create(['image' => null, 'calories' => null])->dish_id;

        $this->save($payload, $dishId);

        $this->assertDatabaseHas('dishes', ['dish_name' => 'Grilled Chicken', 'calories' => null, 'image' => null]);
    }

    public function test_a_dish_image_is_stored_on_the_public_disk(): void
    {
        $this->save($this->payload());

        $dish = DB::table('dishes')->where('dish_name', 'Grilled Chicken')->first();

        $this->assertNotNull($dish->image);
        $this->assertStringStartsWith('dishes/', $dish->image);
        $this->assertTrue(Storage::disk('public')->exists($dish->image));
    }

    public function test_updating_a_dish_replaces_its_image_and_deletes_the_previous_one(): void
    {
        $dishId = $this->save($this->payload());
        $previousImage = DB::table('dishes')->where('dish_id', $dishId)->value('image');

        $this->assertTrue(Storage::disk('public')->exists($previousImage));

        $this->actingAs($this->user())
            ->put(route('dishes.update', $dishId), $this->payload(['image' => UploadedFile::fake()->image('replacement.jpg')]))
            ->assertOk();

        $this->assertFalse(Storage::disk('public')->exists($previousImage));
        $this->assertTrue(Storage::disk('public')->exists(DB::table('dishes')->where('dish_id', $dishId)->value('image')));
    }

    public function test_a_dish_cannot_be_deleted_by_hand(): void
    {
        $dish = Dish::factory()->create();

        $this->actingAs($this->superAdmin())->deleteJson('/dishes/' . $dish->dish_id)->assertStatus(405);

        $this->assertDatabaseHas('dishes', ['dish_id' => $dish->dish_id, 'deleted_at' => null]);
    }
}
