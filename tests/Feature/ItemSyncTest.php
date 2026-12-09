<?php

namespace Tests\Feature;

use App\Models\Dish;
use App\Models\DishRequest;
use App\Models\DishType;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Tests\TestCase;

// Dish Masterlist -> Sync: the masterlist follows the `items_dbase` view of the `items` connection.
class ItemSyncTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['database.connections.items' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        DB::purge('items');

        Schema::connection('items')->create('items_dbase', function (Blueprint $table) {
            foreach (['i_bositemcode', 'i_bositemdesc', 'i_active', 'i_datecreated', 'i_lastupdated', 'db_source', 'i_createdby'] as $column) {
                $table->string($column)->nullable();
            }
        });
    }

    private function item(string $code, string $name, string $active = 'TRUE', array $overrides = []): void
    {
        DB::connection('items')->table('items_dbase')->insert($overrides + [
            'i_bositemcode' => $code,
            'i_bositemdesc' => $name,
            'i_active' => $active,
            'i_datecreated' => '2026-08-19 00:00:00',
            'i_lastupdated' => '2026-08-19 00:00:00',
            'db_source' => 'EBT',
            'i_createdby' => 'ccgaspar',
        ]);
    }

    private function sync(array $data = [])
    {
        return $this->actingAs($this->superAdmin())->postJson(route('dishes.sync'), $data);
    }

    private function live(): array
    {
        return DB::table('dishes')->whereNull('deleted_at')->orderBy('dish_name')->pluck('dish_name')->all();
    }

    // Dish => its "Without Rice" item, as stored.
    private function links(): array
    {
        return DB::table('dishes as plain')->join('dishes as d', 'd.dish_id', '=', 'plain.without_rice_of')
            ->orderBy('d.dish_name')->get(['plain.dish_name as plain', 'd.dish_name as dish'])->pluck('plain', 'dish')->all();
    }

    public function test_a_without_rice_item_is_stored_with_its_code_and_linked_to_its_dish(): void
    {
        $this->item('1', 'BEEF SALPICAO');
        $this->item('2', 'BEEF SALPICAO WITHOUT RICE');
        $this->item('3', 'Chicken Yakitori without rice'); // no dish of that name
        $this->item('4', 'PORK ADOBO');

        $this->sync()->assertOk();

        // Every item is a row, with its code: the record is kept.
        $this->assertSame(['1', '2', '3', '4'], DB::table('dishes')->orderBy('item_code')->pluck('item_code')->all());
        // Only the linked one points at a dish; the orphan is stored and linked to nothing.
        $this->assertSame(['BEEF SALPICAO' => 'BEEF SALPICAO WITHOUT RICE'], $this->links());
        $this->assertNull(DB::table('dishes')->where('item_code', '3')->value('without_rice_of'));

        // No screen lists them: the dishes are the two plain ones.
        $this->assertSame(['Beef Salpicao', 'Pork Adobo'], Dish::getAll()->pluck('dish_name')->all());
        $this->assertTrue((bool) Dish::getAll()->firstWhere('dish_name', 'Beef Salpicao')->without_rice);
        $this->assertFalse((bool) Dish::getAll()->firstWhere('dish_name', 'Pork Adobo')->without_rice);
    }

    public function test_a_synced_without_rice_item_gets_its_dishs_price_less_the_amount(): void
    {
        \App\Models\Setting::setRiceLess(15);
        $this->item('1', 'PORK ADOBO');
        $this->sync()->assertOk();
        DB::table('dishes')->where('item_code', '1')->update(['price' => 120]);

        $this->item('2', 'PORK ADOBO WITHOUT RICE');
        $this->sync()->assertOk();

        $this->assertEquals(105, DB::table('dishes')->where('item_code', '2')->value('price'));
    }
    public function test_the_link_follows_the_item_list_on_every_sync(): void
    {
        $this->item('2', 'ADOBO WITHOUT RICE');
        $this->sync()->assertOk();
        $this->assertSame([], $this->links()); // its dish is not in the list yet

        $this->item('1', 'ADOBO');
        $this->sync()->assertOk();
        $this->assertSame(['ADOBO' => 'ADOBO WITHOUT RICE'], $this->links());
        $this->assertTrue((bool) Dish::getAll()->first()->without_rice);

        // Switched off in the list: the row stays (with its code), the dish can no longer go without rice.
        DB::connection('items')->table('items_dbase')->where('i_bositemcode', '2')->update(['i_active' => 'FALSE']);
        $this->sync()->assertOk();
        $this->assertDatabaseHas('dishes', ['item_code' => '2', 'is_active' => 0]);
        $this->assertFalse((bool) Dish::getAll()->first()->without_rice);

        // Renamed so it no longer matches: unlinked, still stored.
        DB::connection('items')->table('items_dbase')->where('i_bositemcode', '2')->update(['i_active' => 'TRUE', 'i_bositemdesc' => 'ADOBO WITH EGG WITHOUT RICE']);
        $this->sync()->assertOk();
        $this->assertSame([], $this->links());
        $this->assertDatabaseHas('dishes', ['item_code' => '2', 'dish_name' => 'ADOBO WITH EGG WITHOUT RICE']);
    }

    public function test_only_people_with_sync_dishes_may_sync(): void
    {
        $this->item('1', 'SAUSAGE ROLL');

        $this->actingAs($this->userWith('view dishes', 'edit dishes'))->postJson(route('dishes.sync'))->assertForbidden();
        $this->assertSame([], $this->live());
    }

    public function test_only_the_filtered_items_arrive_with_their_status_and_no_details(): void
    {
        $this->item('1', 'SAUSAGE ROLL');
        $this->item('2', 'OLD PIE', 'FALSE');
        $this->item('3', 'OTHER SOURCE', 'TRUE', ['db_source' => 'BOS']);
        $this->item('4', 'OTHER PERSON', 'TRUE', ['i_createdby' => 'someone']);
        $this->item('', 'NO CODE');
        $this->item('40,000,000', 'ARROZ CALDO');
        $this->item('40000099', 'CK_CHAMPORADO');

        $this->sync()->assertOk();

        $this->assertSame(['OLD PIE', 'SAUSAGE ROLL'], $this->live());
        $this->assertDatabaseHas('dishes', ['item_code' => '1', 'price' => 0, 'is_active' => true, 'source_created_at' => '2026-08-19 00:00:00']);
        $this->assertDatabaseHas('dishes', ['item_code' => '2', 'is_active' => false]);
        $this->assertTrue(Dish::getAll()->every(fn (object $dish) => Dish::needsDetails($dish)));
    }

    public function test_a_preview_changes_nothing_and_names_what_would_go(): void
    {
        Dish::factory()->create(['dish_name' => 'Homemade']);
        $this->item('1', 'SAUSAGE ROLL');

        $message = $this->sync(['preview' => 1])->assertOk()->json('message');

        $this->assertStringContainsString('1 dish to add.', $message);
        $this->assertStringContainsString('REMOVE, not in the item list (Homemade)', $message);
        $this->assertSame(['Homemade'], $this->live());
    }

    public function test_a_same_name_dish_is_linked_keeps_its_details_and_takes_the_items_status(): void
    {
        $dish = Dish::factory()->create(['dish_name' => 'Sausage Roll', 'price' => 45, 'is_active' => true]);
        Dish::factory()->create(['dish_name' => 'Homemade']);
        $this->item('40000010', 'SAUSAGE ROLL', 'FALSE');

        $this->sync()->assertOk();

        // The same row, its spelling and price kept; the unmatched dish is removed (not destroyed).
        $this->assertDatabaseHas('dishes', ['dish_id' => $dish->dish_id, 'item_code' => '40000010', 'dish_name' => 'Sausage Roll', 'price' => 45, 'is_active' => false, 'deleted_at' => null]);
        $this->assertSame(['Sausage Roll'], $this->live());
        $this->assertDatabaseCount('dishes', 2);

        $this->assertSame('The masterlist is already up to date.', $this->sync()->json('message'));
    }

    public function test_a_rename_follows_the_code_and_a_returning_item_restores_its_dish(): void
    {
        $this->item('1', 'SAUSAGE ROLL');
        $this->item('2', 'CHICKEN PIE');
        $this->sync();
        DB::table('dishes')->where('item_code', '1')->update(['price' => 45]);
        $id = DB::table('dishes')->where('item_code', '1')->value('dish_id');

        DB::connection('items')->table('items_dbase')->where('i_bositemcode', '1')->delete();
        $this->sync();
        $this->assertSame(['CHICKEN PIE'], $this->live());

        $this->item('1', 'JUMBO SAUSAGE ROLL');
        $this->sync();

        $this->assertDatabaseHas('dishes', ['dish_id' => $id, 'dish_name' => 'JUMBO SAUSAGE ROLL', 'price' => 45, 'deleted_at' => null]);
        $this->assertDatabaseCount('dishes', 2);
    }

    public function test_capital_names_are_stored_as_they_are_and_only_shown_in_title_case(): void
    {
        $this->item('1', 'BEEF GYUDON');
        $this->sync();
        $admin = $this->superAdmin();

        $this->assertSame(['BEEF GYUDON'], $this->live());
        $this->assertSame('Beef Gyudon', Dish::getAll()->first()->dish_name);
        $this->actingAs($admin)->getJson(route('dishes.edit', Dish::query()->value('dish_id')))
            ->assertJsonPath('dish_name', 'Beef Gyudon');

        // A name typed with its own capitals is left alone.
        $this->assertSame('BBQ Ribs', Dish::label('BBQ Ribs'));
    }

    public function test_two_items_with_one_name_make_one_dish(): void
    {
        $this->item('1', 'SAUSAGE ROLL');
        $this->item('2', 'Sausage  Roll');

        $this->assertStringContainsString('1 item(s) skipped', $this->sync()->json('message'));
        $this->assertCount(1, $this->live());
    }

    public function test_an_empty_or_unreadable_item_list_removes_nothing(): void
    {
        Dish::factory()->create(['dish_name' => 'Homemade']);

        $this->sync()->assertStatus(422);

        Schema::connection('items')->drop('items_dbase');
        $this->assertStringNotContainsString('items_dbase', $this->sync()->assertStatus(422)->json('message'));

        $this->assertSame(['Homemade'], $this->live());
    }

    public function test_a_waiting_request_with_the_same_name_is_approved(): void
    {
        $user = $this->userWith();
        $approved = DishRequest::create('sausage roll', null, $user->id);
        $waiting = DishRequest::create('Ube Cake', null, $user->id);
        $this->item('1', 'SAUSAGE ROLL');

        $this->assertStringContainsString('1 dish request(s) approved.', $this->sync()->json('message'));

        $this->assertSame(DishRequest::APPROVED, DishRequest::findById($approved)->status);
        $this->assertSame(DishRequest::PENDING, DishRequest::findById($waiting)->status);
    }

    public function test_the_synced_dish_gets_the_details_that_were_requested(): void
    {
        $type = DishType::factory()->create(['type_name' => 'Mains']);
        DishRequest::create('Ube Cake', null, $this->userWith()->id, [
            'dish_types' => [$type->dish_type_id, 9999], 'price' => 95, 'description' => 'Purple',
            'calories' => 300, 'image' => 'dishes/ube.jpg',
        ]);
        $this->item('1', 'UBE CAKE');

        $this->sync()->assertOk();

        $this->assertDatabaseHas('dishes', ['item_code' => '1', 'price' => 95, 'description' => 'Purple', 'calories' => 300, 'image' => 'dishes/ube.jpg']);
        $dish = Dish::getAll()->first();
        $this->assertSame(['Mains'], array_column($dish->dish_types, 'type_name'));
        $this->assertFalse(Dish::needsDetails($dish));
    }

    public function test_the_masterlist_prompts_on_every_visit_while_dishes_need_details(): void
    {
        $this->item('1', 'SAUSAGE ROLL');
        $this->sync();
        $prompt = 'data-overlay="dish-details-prompt"';

        // Someone who cannot fill them in is never asked.
        $this->actingAs($this->userWith('view dishes'))->get(route('dishes.index'))->assertDontSee($prompt, false);

        $editor = $this->userWith('view dishes', 'edit dishes');
        $this->actingAs($editor)->get(route('dishes.index'))->assertSee($prompt, false)->assertSee('1 dish needs details');
        $this->get(route('dishes.index'))->assertSee($prompt, false);

        // Filled in: nothing left to ask about.
        $type = DishType::factory()->create();
        $dishId = (int) DB::table('dishes')->value('dish_id');
        DB::table('dishes')->update(['price' => 45]);
        DB::table('dish_dish_types')->insert(['dish_id' => $dishId, 'dish_type_id' => $type->dish_type_id]);
        $this->get(route('dishes.index'))->assertDontSee($prompt, false);
    }

    public function test_migrations_are_refused_on_the_item_database(): void
    {
        config(['database.connections.items.database' => 'company_items']);

        // Fired by hand: Laravel does not dispatch console events while testing.
        $refused = function (string $command, array $input = []): bool {
            try {
                event(new CommandStarting($command, new ArrayInput($input), new NullOutput));
            } catch (\RuntimeException) {
                return true;
            }

            return false;
        };

        $this->assertTrue($refused('migrate', ['--database' => 'items']));
        $this->assertTrue($refused('db:wipe', ['--database' => 'items']));
        $this->assertFalse($refused('migrate:fresh'));

        // DB_DATABASE pointed at the item database.
        config(['database.connections.' . config('database.default') . '.database' => 'company_items']);
        $this->assertTrue($refused('migrate:fresh'));
        $this->assertTrue($refused('db:seed'));
        $this->assertFalse($refused('route:list'));
    }

    public function test_the_nightly_command_syncs_and_leaves_an_empty_list_alone(): void
    {
        Dish::factory()->create(['dish_name' => 'Homemade']);

        $this->artisan('dishes:sync')->assertFailed();
        $this->assertSame(['Homemade'], $this->live());

        $this->item('1', 'SAUSAGE ROLL');
        $this->artisan('dishes:sync')->assertSuccessful();
        $this->assertSame(['SAUSAGE ROLL'], $this->live());

        $this->assertTrue(collect(app(Schedule::class)->events())->contains(fn ($event) => str_contains((string) $event->command, 'dishes:sync')));
    }

    public function test_the_dashboard_asks_for_the_missing_details_until_they_are_filled_in(): void
    {
        $this->item('1', 'SAUSAGE ROLL');
        $this->sync();
        $admin = $this->superAdmin();

        $this->actingAs($admin)->get(route('dashboard'))->assertSee('synced dish needs its details');

        $dish = Dish::query()->first();
        $this->actingAs($admin)->put(route('dishes.update', $dish->dish_id), [
            'price' => '45',
            'dish_types' => [DishType::factory()->create()->dish_type_id],
        ])->assertOk();

        $this->actingAs($admin)->get(route('dashboard'))->assertDontSee('synced dish needs its details');
    }
}
