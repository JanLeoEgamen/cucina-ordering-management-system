<?php

namespace Tests\Feature;

use App\Models\Dish;
use App\Models\DishType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

// Dish Masterlist -> Bulk edit: the table of details (the import's rules) and a picture per dish.
class DishBulkEditTest extends TestCase
{
    use RefreshDatabase;

    private function synced(string $name = 'ARROZ CALDO', string $code = '1'): int
    {
        return (int) Dish::factory()->create(['dish_name' => $name, 'item_code' => $code, 'price' => 0, 'description' => null, 'calories' => null])->dish_id;
    }

    private function row(int $id, array $values = []): array
    {
        return $values + ['id' => $id, 'types' => [], 'price' => '', 'calories' => '', 'includes_rice' => false, 'description' => ''];
    }

    private function save(array $rows, bool $preview = false)
    {
        return $this->actingAs($this->userWith('view dishes', 'edit dishes'))
            ->postJson(route('dishes.bulk-edit.save'), ['preview' => $preview, 'rows' => $rows]);
    }

    public function test_only_people_with_edit_dishes_get_in(): void
    {
        $id = $this->synced();
        $this->actingAs($this->userWith('view dishes'));

        $this->get(route('dishes.bulk-edit'))->assertForbidden();
        $this->postJson(route('dishes.bulk-edit.save'), [])->assertForbidden();
        $this->postJson(route('dishes.image', $id))->assertForbidden();
    }

    public function test_the_page_lists_every_dish(): void
    {
        $this->synced();

        $this->actingAs($this->userWith('view dishes', 'edit dishes'))->get(route('dishes.bulk-edit'))
            ->assertOk()->assertSee('Arroz Caldo')->assertSee('id="bulk-edit-form"', false);
    }

    public function test_a_preview_saves_nothing_and_a_save_stores_the_details(): void
    {
        $id = $this->synced();
        $type = DishType::factory()->create();
        $rows = [$this->row($id, ['types' => [$type->dish_type_id], 'price' => '65', 'includes_rice' => true, 'calories' => '300'])];

        $this->save($rows, true)->assertOk()->assertJsonPath('message', '1 dish will be updated.');
        $this->assertDatabaseHas('dishes', ['dish_id' => $id, 'price' => 0]);

        $this->save($rows)->assertOk();

        // The name stays the item list's own spelling.
        $this->assertDatabaseHas('dishes', ['dish_id' => $id, 'dish_name' => 'ARROZ CALDO', 'price' => 65, 'calories' => 300, 'includes_rice' => true]);
        $this->assertDatabaseHas('dish_dish_types', ['dish_id' => $id, 'dish_type_id' => $type->dish_type_id]);
        $this->assertDatabaseHas('dish_price_histories', ['dish_id' => $id, 'new_price' => 65]);
    }

    public function test_the_name_and_status_cannot_be_changed_here(): void
    {
        $id = $this->synced();
        $type = DishType::factory()->create();

        $this->save([$this->row($id, ['types' => [$type->dish_type_id], 'price' => '65', 'dish_name' => 'HACKED', 'is_active' => false])])->assertOk();

        $this->assertDatabaseHas('dishes', ['dish_id' => $id, 'dish_name' => 'ARROZ CALDO', 'is_active' => true, 'price' => 65]);
    }

    public function test_one_bad_row_saves_nothing_and_is_named(): void
    {
        $good = $this->synced();
        $noType = $this->synced('BEEF STEAK', '2');
        $onlyText = $this->synced('CHICKEN PIE', '3');
        $type = DishType::factory()->create();

        $this->save([
            $this->row($good, ['types' => [$type->dish_type_id], 'price' => '65']),
            $this->row($noType, ['price' => '90']),
            $this->row($onlyText, ['description' => 'Flaky']),
        ])->assertStatus(422)->assertJsonValidationErrors(['rows.' . $noType, 'rows.' . $onlyText])
            ->assertJsonMissingValidationErrors('rows.' . $good);

        $this->assertSame(0, DB::table('dishes')->where('price', '>', 0)->count());
    }

    public function test_a_picture_replaces_the_old_one_and_only_pictures_are_taken(): void
    {
        Storage::fake('public');
        $id = $this->synced();
        $this->actingAs($this->userWith('edit dishes'));

        $this->postJson(route('dishes.image', $id), ['image' => UploadedFile::fake()->create('x.svg', 1, 'image/svg+xml')])->assertStatus(422);

        $this->postJson(route('dishes.image', $id), ['image' => UploadedFile::fake()->image('a.jpg')])->assertOk();
        $first = DB::table('dishes')->where('dish_id', $id)->value('image');
        Storage::disk('public')->assertExists($first);

        $this->postJson(route('dishes.image', $id), ['image' => UploadedFile::fake()->image('b.jpg')])->assertOk();
        Storage::disk('public')->assertMissing($first);
        Storage::disk('public')->assertExists(DB::table('dishes')->where('dish_id', $id)->value('image'));
    }
}
