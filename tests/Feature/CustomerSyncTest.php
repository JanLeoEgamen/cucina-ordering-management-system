<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

// Users -> Sync: accounts get their number from the `customers_dbase` view of the `items` connection.
class CustomerSyncTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['database.connections.items' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        DB::purge('items');

        Schema::connection('items')->create('customers_dbase', function (Blueprint $table) {
            foreach (['customer_number', 'bos_customer_name', 'so_warehouse_code'] as $column) {
                $table->string($column)->nullable();
            }
        });
    }

    private function customer(string $number, string $name, string $warehouse = 'CKSLS601'): void
    {
        DB::connection('items')->table('customers_dbase')->insert([
            'customer_number' => $number,
            'bos_customer_name' => $name,
            'so_warehouse_code' => $warehouse,
        ]);
    }

    private function person(string $first, string $last, array $overrides = []): User
    {
        $user = User::factory()->create(['first_name' => $first, 'last_name' => $last]);

        if ($overrides !== []) {
            DB::table('users')->where('id', $user->id)->update($overrides);
        }

        return $user;
    }

    private function sync(array $data = [])
    {
        return $this->actingAs($this->superAdmin())->postJson(route('users.sync'), $data);
    }

    private function link(User $user): array
    {
        $row = DB::table('users')->where('id', $user->id)->first();

        return [$row->customer_number, $row->bos_customer_name];
    }

    public function test_a_user_gets_the_number_of_the_customer_with_the_same_name_in_the_warehouse(): void
    {
        $adrian = $this->person('Adrian', 'Dela  Cruz');
        $other = $this->person('Kate', 'Regaton');
        $this->customer('EMP00002', 'ADRIAN DELA CRUZ');
        $this->customer('EMP00010', 'KATE REGATON', 'OTHER');

        $this->sync()->assertOk();

        $this->assertSame(['EMP00002', 'ADRIAN DELA CRUZ'], $this->link($adrian));
        $this->assertSame([null, null], $this->link($other));
        // Nothing else about the account changes.
        $this->assertSame('Adrian', DB::table('users')->where('id', $adrian->id)->value('first_name'));
    }

    public function test_the_preview_says_what_would_happen_and_writes_nothing(): void
    {
        $user = $this->person('Aaron', 'Ramirez');
        $this->customer('EMP00001', 'AARON RAMIREZ');

        $response = $this->sync(['preview' => 1])->assertOk();

        $this->assertStringContainsString('1 user to get their customer number.', $response->json('message'));
        $this->assertSame([null, null], $this->link($user));
    }

    public function test_a_name_that_no_longer_matches_is_cleared_and_a_new_number_replaces_the_old(): void
    {
        $gone = $this->person('Old', 'Name', ['customer_number' => 'EMP00009', 'bos_customer_name' => 'SOMEONE ELSE']);
        $renumbered = $this->person('Ally', 'Trias', ['customer_number' => 'EMP00008', 'bos_customer_name' => 'ALLY TRIAS']);
        $this->customer('EMP00014', 'ALLY TRIAS');

        $this->sync()->assertOk();

        $this->assertSame([null, null], $this->link($gone));
        $this->assertSame(['EMP00014', 'ALLY TRIAS'], $this->link($renumbered));
    }

    public function test_namesakes_are_not_guessed_and_a_link_already_made_is_kept(): void
    {
        $linked = $this->person('Ronald', 'Cortezano', ['customer_number' => 'EMP00013', 'bos_customer_name' => 'RONALD CORTEZANO']);
        $namesake = $this->person('Ronald', 'Cortezano');
        $twice = $this->person('Aira', 'Balderama');
        $this->customer('EMP00013', 'RONALD CORTEZANO');
        $this->customer('EMP00003', 'AIRA BALDERAMA');
        $this->customer('EMP00099', 'AIRA BALDERAMA');

        $response = $this->sync()->assertOk();

        $this->assertSame(['EMP00013', 'RONALD CORTEZANO'], $this->link($linked));
        $this->assertSame([null, null], $this->link($namesake));
        $this->assertSame([null, null], $this->link($twice));
        $this->assertStringContainsString('2 users skipped', $response->json('message'));
    }

    public function test_a_deleted_account_is_left_alone(): void
    {
        $deleted = $this->person('Kate', 'Regaton', ['deleted_at' => now()]);
        $this->customer('EMP00010', 'KATE REGATON');

        $this->sync()->assertOk();

        $this->assertSame([null, null], $this->link($deleted));
    }

    public function test_an_empty_or_unreadable_list_changes_nothing(): void
    {
        $user = $this->person('Aaron', 'Ramirez', ['customer_number' => 'EMP00001', 'bos_customer_name' => 'AARON RAMIREZ']);

        $this->sync()->assertStatus(422);
        $this->artisan('users:sync')->assertFailed();

        Schema::connection('items')->drop('customers_dbase');
        $response = $this->sync()->assertStatus(422);

        $this->assertStringNotContainsString('select', $response->json('message'));
        $this->assertSame(['EMP00001', 'AARON RAMIREZ'], $this->link($user));
    }

    public function test_it_needs_the_permission(): void
    {
        $this->actingAs($this->userWith('view users', 'edit users'))->postJson(route('users.sync'))->assertForbidden();
        $this->actingAs($this->userWith('view users', 'edit users'))->get(route('users.index'))->assertDontSee('id="sync-users"', false);
        $this->actingAs($this->userWith('view users', 'sync users'))->get(route('users.index'))->assertSee('id="sync-users"', false);
    }

    public function test_the_table_and_the_record_carry_the_number(): void
    {
        $user = $this->person('Aaron', 'Ramirez');
        $this->customer('EMP00001', 'AARON RAMIREZ');
        $admin = $this->superAdmin();

        // Read once first: the sync's write has to drop the cached table.
        $this->actingAs($admin)->getJson(route('users.index'), ['X-Requested-With' => 'XMLHttpRequest'])->assertOk();
        $this->actingAs($admin)->postJson(route('users.sync'))->assertOk();

        $feed = $this->actingAs($admin)->getJson(route('users.index'), ['X-Requested-With' => 'XMLHttpRequest'])->json('data');

        $this->assertSame('EMP00001', collect($feed)->firstWhere('id', $user->id)['customer_number']);
        $this->actingAs($admin)->getJson(route('users.edit', $user->id))
            ->assertJson(['customer_number' => 'EMP00001', 'bos_customer_name' => 'AARON RAMIREZ']);
    }

    public function test_a_person_who_registers_with_the_name_of_a_customer_gets_the_number_at_once(): void
    {
        $this->customer('EMP00002', 'ADRIAN DELA CRUZ');
        $this->customer('EMP00003', 'ADRIAN DELA CROSS');

        $this->post(route('register'), [
            'first_name' => 'adrian',
            'last_name' => 'Dela  Cruz',
            'company_id' => Company::factory()->create()->company_id,
            'employee_id' => 'E-1',
            'email' => 'adrian@example.com',
            'password' => 'Passw0rd!',
            'password_confirmation' => 'Passw0rd!',
        ])->assertRedirect();

        $user = User::where('email', 'adrian@example.com')->first();
        $this->assertSame(['EMP00002', 'ADRIAN DELA CRUZ'], $this->link($user));
    }

    public function test_a_name_with_no_customer_or_two_accounts_is_left_for_the_nightly_run(): void
    {
        $this->customer('EMP00001', 'AARON RAMIREZ');
        $this->person('Aaron', 'Ramirez');

        $this->post(route('register'), [
            'first_name' => 'Aaron',
            'last_name' => 'Ramirez',
            'company_id' => Company::factory()->create()->company_id,
            'employee_id' => 'E-1',
            'email' => 'second@example.com',
            'password' => 'Passw0rd!',
            'password_confirmation' => 'Passw0rd!',
        ])->assertRedirect();

        // A namesake exists: nobody is guessed.
        $this->assertSame([null, null], $this->link(User::where('email', 'second@example.com')->first()));
    }

    public function test_a_google_sign_up_is_matched_when_its_profile_is_completed(): void
    {
        $this->customer('EMP00004', 'ANA REYES');
        $user = User::factory()->profileIncomplete()->create(['first_name' => 'Ana', 'last_name' => 'Reyez']);

        $this->actingAs($user)->post(route('profile.complete.store'), [
            'first_name' => 'Ana',
            'last_name' => 'Reyes',
            'company_id' => Company::factory()->create()->company_id,
            'employee_id' => 'E-2002',
        ])->assertRedirect();

        $this->assertSame(['EMP00004', 'ANA REYES'], $this->link($user));
    }

    public function test_changing_the_name_in_the_profile_matches_or_clears_the_number(): void
    {
        $this->customer('EMP00001', 'AARON RAMIREZ');
        $user = $this->person('Aron', 'Ramirez');
        $company = Company::factory()->create();
        $data = fn (string $first) => ['first_name' => $first, 'last_name' => 'Ramirez', 'company_id' => $company->company_id, 'employee_id' => 'E-1', 'email' => $user->email];

        $this->actingAs($user)->patch(route('profile.update'), $data('Aaron'))->assertRedirect();
        $this->assertSame(['EMP00001', 'AARON RAMIREZ'], $this->link($user));

        $this->actingAs($user)->patch(route('profile.update'), $data('Aron'))->assertRedirect();
        $this->assertSame([null, null], $this->link($user));
    }

    public function test_an_unreachable_customer_database_never_breaks_a_sign_up(): void
    {
        config(['database.connections.items' => ['driver' => 'sqlite', 'database' => 'Z:/no/such/folder/items.sqlite', 'prefix' => '']]);
        DB::purge('items');

        $this->post(route('register'), [
            'first_name' => 'Aaron',
            'last_name' => 'Ramirez',
            'company_id' => Company::factory()->create()->company_id,
            'employee_id' => 'E-1',
            'email' => 'aaron@example.com',
            'password' => 'Passw0rd!',
            'password_confirmation' => 'Passw0rd!',
        ])->assertRedirect();

        $this->assertNotNull(User::where('email', 'aaron@example.com')->first());
    }

    public function test_the_nightly_command_syncs_and_is_scheduled(): void
    {
        $user = $this->person('Aaron', 'Ramirez');
        $this->customer('EMP00001', 'AARON RAMIREZ');

        $this->artisan('users:sync')->assertSuccessful();

        $this->assertSame(['EMP00001', 'AARON RAMIREZ'], $this->link($user));
        $this->assertTrue(collect(app(Schedule::class)->events())->contains(fn ($event) => str_contains((string) $event->command, 'users:sync')));
    }
}
