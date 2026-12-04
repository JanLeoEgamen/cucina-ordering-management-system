<?php

namespace Tests\Feature;

use App\Jobs\DeliverNotification;
use App\Jobs\SendNotificationEmails;
use App\Models\Company;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use App\Support\OrderNotifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// The test queue is sync, so a send without a time runs inside the request.
class AnnouncementTest extends TestCase
{
    use RefreshDatabase;

    private function send(User $sender, array $overrides = [])
    {
        return $this->actingAs($sender)->post(route('announcements.store'), $overrides + [
            'title' => 'Closed Friday',
            'message' => 'No orders.',
            'audience' => 'all',
            'when' => 'now',
        ]);
    }

    private function at(Carbon $when): array
    {
        return ['when' => 'later', 'send_date' => $when->toDateString(), 'send_time' => $when->format('H:i')];
    }

    private function told(): array
    {
        return DB::table('user_notifications')->pluck('user_id')->map(fn ($id) => (int) $id)->sort()->values()->all();
    }

    private function idsOf(User ...$users): array
    {
        return collect($users)->pluck('id')->sort()->values()->all();
    }

    public function test_everyone_but_the_sender_and_deleted_accounts_is_told(): void
    {
        $sender = $this->userWith('send announcements');
        [$first, $second] = User::factory()->count(2)->create()->all();
        User::factory()->create()->delete();

        $this->send($sender, ['message' => "No orders.\r\nSee you Monday."])->assertRedirect(route('announcements.index'));

        $this->assertSame($this->idsOf($first, $second), $this->told());

        $row = DB::table('user_notifications')->first();
        $this->assertSame('announcement', $row->type);
        $this->assertSame("No orders.\nSee you Monday.", $row->body);
        $this->assertSame(2, (int) DB::table('announcements')->value('recipients_count'));

        $this->actingAs($sender)->get(route('announcements.index'))
            ->assertOk()->assertSee('Closed Friday')->assertSee('2 people');
    }

    public function test_only_the_chosen_roles_or_companies_are_told(): void
    {
        $sender = $this->userWith('send announcements');
        $company = Company::createCompany(['company_name' => 'Acme', 'is_active' => true]);
        $customer = User::factory()->create();
        $customer->assignRole(Role::CUSTOMER);
        $employee = User::factory()->create(['company_id' => $company]);

        $this->send($sender, ['audience' => 'roles', 'role_ids' => [Role::where('name', Role::CUSTOMER)->value('id')]])
            ->assertSessionHasNoErrors();
        $this->assertSame($this->idsOf($customer), $this->told());

        DB::table('user_notifications')->delete();

        $this->send($sender, ['audience' => 'companies', 'company_ids' => [$company]])->assertSessionHasNoErrors();
        $this->assertSame($this->idsOf($employee), $this->told());

        $this->actingAs($sender)->get(route('announcements.index'))->assertSee('Companies: Acme')->assertSee('Roles: Customer');
    }

    public function test_a_scheduled_one_waits_for_its_time_and_goes_out_once(): void
    {
        $sender = $this->userWith('send announcements');
        User::factory()->create();
        Bus::fake();

        $this->send($sender, $this->at(now()->addDay()))->assertSessionHasNoErrors();

        $id = (int) DB::table('announcements')->value('announcement_id');
        Bus::assertDispatched(DeliverNotification::class, fn ($job) => $job->delay !== null && $job->delay->greaterThan(now()->addHours(23)));

        // Too early (what a sync queue would do): nothing is written.
        OrderNotifier::deliverAnnouncement($id);
        $this->assertDatabaseCount('user_notifications', 0);
        $this->actingAs($sender)->get(route('announcements.index'))->assertSee('Scheduled for');

        $this->travel(2)->days();
        OrderNotifier::deliverAnnouncement($id);
        OrderNotifier::deliverAnnouncement($id);
        $this->assertDatabaseCount('user_notifications', 1);

        $this->actingAs($sender)->delete(route('announcements.destroy', $id))->assertSessionHasErrors('announcement');
    }

    public function test_a_cancelled_one_is_never_sent(): void
    {
        $sender = $this->userWith('send announcements');
        User::factory()->create();
        Bus::fake();
        $this->send($sender, $this->at(now()->addDay()));
        $id = (int) DB::table('announcements')->value('announcement_id');

        $this->actingAs($sender)->delete(route('announcements.destroy', $id))->assertSessionHasNoErrors();
        $this->travel(2)->days();
        OrderNotifier::deliverAnnouncement($id);

        $this->assertDatabaseCount('user_notifications', 0);
        $this->actingAs($sender)->delete(route('announcements.destroy', $id))->assertNotFound();
    }

    public function test_it_needs_the_permission(): void
    {
        $user = $this->userWith('view menu');

        $this->actingAs($user)->get(route('announcements.index'))->assertForbidden();
        $this->send($user)->assertForbidden();
        $this->actingAs($user)->delete(route('announcements.destroy', 1))->assertForbidden();
        $this->assertDatabaseCount('announcements', 0);
    }

    public function test_bad_input_is_refused(): void
    {
        // More posts than the 6 a minute the route allows.
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);

        $sender = $this->userWith('send announcements');

        $this->actingAs($sender)->post(route('announcements.store'), [])->assertSessionHasErrors(['title', 'message', 'audience', 'when']);
        $this->send($sender, ['title' => str_repeat('a', 161), 'message' => str_repeat('b', 501)])->assertSessionHasErrors(['title', 'message']);
        $this->send($sender, ['audience' => 'roles'])->assertSessionHasErrors('role_ids');
        $this->send($sender, ['audience' => 'companies', 'company_ids' => [999999]])->assertSessionHasErrors('company_ids.0');
        $this->send($sender, $this->at(now()->subHour()))->assertSessionHasErrors('send_time');
        $this->send($sender, ['when' => 'later', 'send_date' => now()->addDay()->toDateString()])->assertSessionHasErrors('send_time');
        $this->send($sender, ['when' => 'later', 'send_time' => '09:00'])->assertSessionHasErrors('send_date');
        // "Schedule" with nothing picked must not silently send now.
        $this->send($sender, ['when' => 'later'])->assertSessionHasErrors(['send_date', 'send_time']);
        $this->assertDatabaseCount('announcements', 0);

        // "Now" ignores a date left over in the hidden fields.
        Bus::fake();
        $this->send($sender, ['send_date' => now()->addDay()->toDateString(), 'send_time' => '09:00'])->assertSessionHasNoErrors();
        Bus::assertDispatched(DeliverNotification::class, fn ($job) => $job->delay === null || ! $job->delay->isFuture());
    }

    public function test_email_goes_out_in_batches_and_only_when_switched_on(): void
    {
        $sender = $this->userWith('send announcements');
        User::factory()->count(60)->create();
        Bus::fake([SendNotificationEmails::class]);

        $this->send($sender);
        Bus::assertNotDispatched(SendNotificationEmails::class);

        Setting::setEmailNotifications(true);
        $this->send($sender);

        $sizes = Bus::dispatched(SendNotificationEmails::class)->map(fn ($job) => count($job->mails))->all();
        $this->assertSame([50, 10], array_values($sizes));
    }
}
