<?php

namespace Tests\Feature;

use App\Jobs\SendGoogleChatMessages;
use App\Mail\NotificationMail;
use App\Models\Dish;
use App\Models\DishRequest;
use App\Models\DishType;
use App\Models\Setting;
use App\Models\User;
use App\Support\OrderNotifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

// Request Dish, and the people picked in System Configuration -> Notifications -> Dish requests.
// The test queue is `sync`, so the job runs inside the request.
class DishRequestTest extends TestCase
{
    use RefreshDatabase;

    private function rows(User $user)
    {
        return DB::table('user_notifications')->where('user_id', $user->id)->orderBy('id')->get();
    }

    private function ask(User $user, array $data = [])
    {
        return $this->actingAs($user)->postJson(route('dish-requests.store'), $data + [
            'dish_name' => 'Ube Cake',
            'dish_types' => [DishType::factory()->create()->dish_type_id],
            'price' => '95',
        ]);
    }

    private function settingsPayload(array $extra = []): array
    {
        return ['session_start_time' => '09:00', 'session_end_time' => '17:00'] + $extra;
    }

    public function test_requests_need_the_permission(): void
    {
        $user = $this->userWith('view dishes');

        $this->ask($user)->assertForbidden();
        $this->actingAs($user)->getJson(route('dish-requests.index'))->assertForbidden();
        $this->actingAs($user)->deleteJson(route('dish-requests.destroy', 1))->assertForbidden();
        $this->actingAs($user)->get(route('dish-requests.index'))->assertForbidden();
        $this->get(route('dishes.index'))->assertOk()->assertDontSee(route('dish-requests.index'), false);
        $this->assertDatabaseCount('dish_requests', 0);
    }

    public function test_a_request_is_saved_and_the_picked_users_are_told(): void
    {
        $asker = $this->userWith('request dishes');
        $picked = $this->userWith('view dishes');
        $notPicked = $this->userWith('view dishes');
        Setting::setDishRequestWatchers([$picked->id, $asker->id]);

        $this->ask($asker, ['notes' => 'For Friday'])->assertOk();

        $this->assertDatabaseHas('dish_requests', ['dish_name' => 'Ube Cake', 'status' => 'pending', 'requested_by' => $asker->id]);

        $row = $this->rows($picked)->first();
        $this->assertSame(OrderNotifier::DISH_REQUESTED, $row->type);
        $this->assertSame('Dish requested: Ube Cake', $row->title);
        $this->assertSame('Requested by ' . $asker->name . ' · For Friday', $row->body);
        $this->assertSame('/dishes', $row->url);

        // Not the one who asked, and nobody who was not picked.
        $this->assertCount(0, $this->rows($asker));
        $this->assertCount(0, $this->rows($notPicked));
    }

    public function test_the_page_has_the_form_and_the_notification_opens_it(): void
    {
        $picked = $this->userWith('request dishes');
        Setting::setDishRequestWatchers([$picked->id]);

        $this->ask($this->userWith('request dishes'))->assertOk();
        $this->assertSame('/dish-requests', $this->rows($picked)->first()->url);

        $this->actingAs($picked)->get(route('dish-requests.index'))
            ->assertOk()
            ->assertSee('id="request-dish-form"', false)
            ->assertSee('id="request-dish-list"', false);
    }

    public function test_the_dish_fields_are_checked_and_kept(): void
    {
        Storage::fake('public');
        $user = $this->userWith('request dishes');

        $this->ask($user, ['price' => '0', 'dish_types' => []])->assertStatus(422)->assertJsonValidationErrors(['price', 'dish_types']);

        $this->actingAs($user)->post(route('dish-requests.store'), [
            'dish_name' => 'Ube Cake',
            'dish_types' => [DishType::factory()->create()->dish_type_id],
            'price' => '95',
            'description' => 'Purple',
            'calories' => '300',
            'includes_rice' => '1',
            'image' => UploadedFile::fake()->image('ube.jpg'),
        ], ['Accept' => 'application/json'])->assertOk();

        $row = DB::table('dish_requests')->first();
        $this->assertEquals([95, 'Purple', 300, 1], [(float) $row->price, $row->description, $row->calories, $row->includes_rice]);
        Storage::disk('public')->assertExists($row->image);
    }

    public function test_a_dish_that_exists_or_was_asked_for_cannot_be_requested(): void
    {
        Dish::factory()->create(['dish_name' => 'SAUSAGE ROLL']);
        $user = $this->userWith('request dishes');

        $this->ask($user, ['dish_name' => 'sausage roll'])->assertStatus(422)->assertJsonValidationErrors('dish_name');
        $this->ask($user)->assertOk();
        $this->ask($user, ['dish_name' => ' UBE CAKE '])->assertStatus(422);
        $this->ask($user, ['dish_name' => ''])->assertStatus(422);

        $this->assertDatabaseCount('dish_requests', 1);
    }

    public function test_a_request_is_cancelled_by_its_owner_or_by_whoever_syncs(): void
    {
        $owner = $this->userWith('request dishes');
        $other = $this->userWith('request dishes');
        $syncer = $this->userWith('request dishes', 'sync dishes');
        $id = DishRequest::create('Ube Cake', null, $owner->id);

        $this->assertNull($this->actingAs($other)->getJson(route('dish-requests.index'))->json('0.cancel_url'));
        $this->actingAs($other)->deleteJson(route('dish-requests.destroy', $id))->assertForbidden();
        $this->actingAs($syncer)->deleteJson(route('dish-requests.destroy', $id))->assertOk();

        $this->assertNull(DishRequest::findById($id));
    }

    public function test_the_email_and_chat_switches_are_its_own(): void
    {
        Mail::fake();
        Bus::fake([SendGoogleChatMessages::class]);
        Setting::setEmailNotifications(true);
        $picked = $this->userWith();
        Setting::setDishRequestWatchers([$picked->id]);

        $this->ask($this->userWith('request dishes'))->assertOk();
        Mail::assertNothingSent();

        Setting::setDishRequestChannels(true, null);
        $this->ask($this->userWith('request dishes'), ['dish_name' => 'Flan'])->assertOk();

        Mail::assertSent(NotificationMail::class, fn (NotificationMail $mail) => $mail->hasTo($picked->email));
        Bus::assertNotDispatched(SendGoogleChatMessages::class);
    }

    public function test_the_settings_page_saves_who_is_told_and_how(): void
    {
        $picked = $this->userWith();
        $this->actingAs($this->superAdmin());

        $this->putJson(route('settings.update'), $this->settingsPayload([
            'dish_request_watchers' => ['', (string) $picked->id],
            'dish_request_email' => 1,
            'dish_request_google_chat' => 0,
        ]))->assertOk();

        $this->assertSame([$picked->id], Setting::dishRequestWatchers());
        $this->assertTrue(Setting::dishRequestEmail());
        $this->assertFalse(Setting::dishRequestGoogleChat());

        // A caller that sends none of them changes nothing.
        $this->putJson(route('settings.update'), $this->settingsPayload())->assertOk();
        $this->assertSame([$picked->id], Setting::dishRequestWatchers());

        $this->get(route('settings.index'))->assertOk()
            ->assertSee('id="dish-request-watchers"', false)
            ->assertSee('value="' . $picked->id . '" selected', false);

        $this->putJson(route('settings.update'), $this->settingsPayload(['dish_request_watchers' => [999999]]))->assertStatus(422);
    }
}
