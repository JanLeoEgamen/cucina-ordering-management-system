<?php

namespace Tests\Feature;

use App\Models\Dish;
use App\Models\ReadyToEatMealSession;
use App\Models\ReadyToEatMealSessionDish;
use App\Support\SessionImport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

// Importing Ready-To-Eat Meal / Snack Cart Sessions from Excel.
class SessionImportTest extends TestCase
{
    use RefreshDatabase;

    private const HEADINGS = ['ID', 'Session Date *', 'Start Time *', 'End Time *', 'Dish *', 'Total Stock *'];

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-03 08:00:00');
        Dish::factory()->create(['dish_name' => 'Adobo']);
        Dish::factory()->create(['dish_name' => 'Pancit']);
    }

    protected function tearDown(): void
    {
        gc_collect_cycles(); // PhpSpreadsheet books (see DishImportTest)

        parent::tearDown();
    }

    private function upload(array $rows): UploadedFile
    {
        $book = new Spreadsheet();
        $book->getActiveSheet()->setTitle('Sessions')->fromArray([self::HEADINGS, ...$rows], null, 'A1', true);

        $path = tempnam(sys_get_temp_dir(), 'session-import');
        (new Xlsx($book))->save($path);
        $bytes = file_get_contents($path);
        @unlink($path);

        return UploadedFile::fake()->createWithContent('sessions.xlsx', $bytes);
    }

    private function import(array $rows, array $extra = [], string $resource = 'ready-to-eat-meal-sessions', $user = null)
    {
        return $this->actingAs($user ?? $this->superAdmin())
            ->postJson(route($resource . '.import'), ['file' => $this->upload($rows)] + $extra);
    }

    // [dish name => [available, reserved]] of one session.
    private function stock(int $sessionId): array
    {
        $stock = [];

        foreach (ReadyToEatMealSession::dishesOfSession($sessionId) as $dish) {
            $stock[$dish['dish_name']] = [$dish['available_stock'], $dish['reserved_stock']];
        }

        return $stock;
    }

    private function sessionId(string $date): int
    {
        return (int) DB::table('ready_to_eat_meal_sessions')->whereDate('order_date', $date)->value('ready_to_eat_meal_session_id');
    }

    public function test_preview_saves_nothing_and_confirm_adds_sessions_once(): void
    {
        $rows = [
            [null, '2026-12-04', '09:00', '12:00', 'Adobo', 30],
            [null, '2026-12-04', '09:00', '12:00', 'pancit', 20],
            [null, '2026-12-05', '1:00 PM', '3:00 PM', 'Adobo', 10],
        ];

        $this->import($rows, ['preview' => 1])->assertOk()->assertJsonPath('message', '2 sessions to add.')
            ->assertJsonPath('details.0.title', 'Fri, Dec 4, 2026 · 9:00 AM to 12:00 PM')
            ->assertJsonPath('details.0.note', '2 dishes, 50 plates')
            ->assertJsonPath('details.0.lines.1', ['Pancit', '20 plates']);
        $this->assertSame(0, DB::table('ready_to_eat_meal_sessions')->count());

        $this->import($rows)->assertOk()->assertJsonPath('message', '2 sessions imported.');
        $this->assertSame(['Adobo' => [30, 0], 'Pancit' => [20, 0]], $this->stock($this->sessionId('2026-12-04')));
        $this->assertStringStartsWith('13:00', DB::table('ready_to_eat_meal_sessions')->whereDate('order_date', '2026-12-05')->value('start_time'));

        // The same file again skips them.
        $this->import($rows)->assertOk();
        $this->assertSame(2, DB::table('ready_to_eat_meal_sessions')->count());
    }

    public function test_date_and_times_are_filled_once_per_session(): void
    {
        $this->import([
            [null, '2026-12-04 Fri', '9:00 AM', '12:00 PM', 'Adobo', 30],
            [null, null, null, null, 'Pancit', 20],
        ])->assertOk();

        $this->assertSame(['Adobo' => [30, 0], 'Pancit' => [20, 0]], $this->stock($this->sessionId('2026-12-04')));

        // After an empty row there is no session to belong to.
        $this->import([
            [null, '2026-12-07', '09:00', '12:00', 'Adobo', 30],
            [null, null, null, null, null, null],
            [null, null, null, null, 'Pancit', 20],
        ])->assertStatus(422)->assertSee('Row 4: fill in the Session Date');
    }

    public function test_excel_date_and_time_cells_are_read(): void
    {
        // 46360 = 2026-12-04; 0.375 = 09:00.
        $this->import([[null, 46360, 0.375, 0.5, 'Adobo', 5]])->assertOk();

        $this->assertSame(1, DB::table('ready_to_eat_meal_sessions')->whereDate('order_date', '2026-12-04')->count());
    }

    public function test_bad_rows_store_nothing(): void
    {
        $this->import([
            [null, '2026-12-04', '09:00', '12:00', 'Adobo', 30],
            [null, '2026-12-02', '09:00', '12:00', 'Adobo', 30], // yesterday
            [null, '2026-12-03', '06:00', '07:00', 'Adobo', 30], // over already
            [null, '2026-12-04', '11:00', '13:00', 'Adobo', 30], // overlaps row 2
            [null, '2026-12-06', '09:00', '08:00', 'Nope', -1],
        ])->assertStatus(422)->assertJsonValidationErrors('file')
            ->assertSee('has passed')->assertSee('overlaps')->assertSee('not a dish');

        $this->assertSame(0, DB::table('ready_to_eat_meal_sessions')->count());
    }

    public function test_update_keeps_ordered_plates_and_never_removes_a_dish(): void
    {
        $this->import([
            [null, '2026-12-04', '09:00', '12:00', 'Adobo', 30],
            [null, '2026-12-04', '09:00', '12:00', 'Pancit', 20],
        ])->assertOk();

        $id = $this->sessionId('2026-12-04');
        $adobo = DB::table('ready_to_eat_meal_session_dishes')->where('available_stock', 30)->value('ready_to_eat_meal_session_dish_id');
        ReadyToEatMealSessionDish::reserve((int) $adobo, 8);

        $rows = [[$id, '2026-12-04', '10:00', '12:00', 'Adobo', 40]];

        $this->import($rows, ['mode' => 'update', 'preview' => 1])->assertOk()
            ->assertJsonPath('details.0.tag', 'Update')
            ->assertJsonPath('details.0.lines.0', ['Adobo', '30 → 40 plates']);

        // Twice on purpose: a total does not add up.
        $this->import($rows, ['mode' => 'update'])->assertOk()->assertJsonPath('message', '1 session updated.');
        $this->import($rows, ['mode' => 'update'])->assertOk();

        $this->assertSame(['Adobo' => [32, 8], 'Pancit' => [20, 0]], $this->stock($id));

        $this->import([[$id, '2026-12-04', '10:00', '12:00', 'Adobo', 7]], ['mode' => 'update'])
            ->assertStatus(422)->assertSee('already ordered');
    }

    public function test_a_past_session_cannot_be_updated(): void
    {
        $this->import([[null, '2026-12-04', '09:00', '12:00', 'Adobo', 30]])->assertOk();
        $id = $this->sessionId('2026-12-04');

        // Moving it to a window that is over today would end it.
        $this->import([[$id, '2026-12-03', '06:00', '07:00', 'Adobo', 1]], ['mode' => 'update'])
            ->assertStatus(422)->assertSee('already passed');

        Carbon::setTestNow('2026-12-05 08:00:00');

        $this->import([[$id, '2026-12-06', '09:00', '12:00', 'Adobo', 1]], ['mode' => 'update'])->assertStatus(422);
        $this->assertSame(1, DB::table('ready_to_eat_meal_sessions')->whereDate('order_date', '2026-12-04')->count());
    }

    public function test_snack_cart_is_its_own_kind_and_update_needs_edit(): void
    {
        $rows = [[null, '2026-12-04', '09:00', '12:00', 'Adobo', 30]];

        $this->import($rows)->assertOk();
        // The same window as a snack cart session is a different session, not a clash.
        $this->import($rows, [], 'snack-cart-sessions')->assertOk()->assertJsonPath('message', '1 session imported.');
        $this->assertSame(1, DB::table('ready_to_eat_meal_sessions')->where('session_type', 'snack_cart')->count());

        $creator = $this->userWith('create snack-cart-sessions');
        $this->import($rows, ['mode' => 'update'], 'snack-cart-sessions', $creator)->assertForbidden();
        $this->import($rows, [], 'ready-to-eat-meal-sessions', $creator)->assertForbidden();
        $this->actingAs($creator)->get(route('snack-cart-sessions.import.template', ['current' => 1]))->assertForbidden();
    }

    public function test_the_downloaded_current_file_imports_back_unchanged(): void
    {
        $this->import([[null, '2026-12-04', '09:00', '12:00', 'Adobo', 30]])->assertOk();

        $path = tempnam(sys_get_temp_dir(), 'session-template');
        (new Xlsx(SessionImport::template(ReadyToEatMealSession::READY_TO_EAT, true)))->save($path);

        $book = IOFactory::load($path);
        $this->assertSame(['Instructions', 'Sessions', 'Lists'], $book->getSheetNames());
        $this->assertSame('2026-12-04 Fri', $book->getSheetByName('Sessions')->getCell('B2')->getValue());

        $result = SessionImport::read($path, ReadyToEatMealSession::READY_TO_EAT, SessionImport::MODE_UPDATE);
        @unlink($path);

        $this->assertSame([], $result['errors']);
        $this->assertSame(1, $result['unchanged']);

        $this->actingAs($this->superAdmin())->get(route('ready-to-eat-meal-sessions.index'))->assertSee('import-sessions-form');
    }
}
