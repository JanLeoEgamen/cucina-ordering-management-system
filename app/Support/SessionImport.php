<?php

namespace App\Support;

use App\Models\Dish;
use App\Models\ReadyToEatMealSession;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PhpOffice\PhpSpreadsheet\Cell\DataValidation;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx as XlsxReader;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Throwable;

// Importing Ready-To-Eat Meal / Snack Cart Sessions from an Excel file (the session page -> Import).
// Same idea as DishImport: a template with dropdowns, a check that says what would happen, then all or
// nothing. The "Sessions" sheet has one row per dish. Date and times are filled once, on the session's
// first dish row; the rows below that leave them empty belong to it, until an empty row. (Rows that
// repeat the same date and times, or ID, are the same session too.) "Lists" feeds the dropdowns.
//
// Rules:
//  - only today and later: a past date is refused, so a past session can never be added or changed;
//  - MODE_ADD skips a session that is already there, MODE_UPDATE changes it (matched by ID, else by window);
//  - an update never removes a dish from a session and never deletes a session;
//  - "Total Stock" is every plate the session offers, the ordered ones included, so uploading the same
//    file twice, or customers ordering meanwhile, cannot add stock back.
class SessionImport
{
    public const MODE_ADD = 'add';

    public const MODE_UPDATE = 'update';

    public const MAX_ROWS = 2000;

    public const MAX_STOCK = 100000;

    public const SHEET = 'Sessions';

    public const SHEET_LISTS = 'Lists';

    // How far ahead the date dropdown goes (a later date can still be typed).
    private const DAYS_LISTED = 180;

    // key => [heading, sheet column]. The ID column is only filled in the "current sessions" file.
    private const COLUMNS = [
        'session_id' => ['ID', 'A'],
        'order_date' => ['Session Date', 'B'],
        'start_time' => ['Start Time', 'C'],
        'end_time' => ['End Time', 'D'],
        'dish' => ['Dish', 'E'],
        'stock' => ['Total Stock', 'F'],
    ];

    private const ALIASES = ['sessionid' => 'session_id', 'date' => 'order_date', 'start' => 'start_time', 'end' => 'end_time', 'dishname' => 'dish', 'stock' => 'stock'];

    /* -------- Template -------- */

    // `$current`: fill the sheet with the sessions of `$type` that have not ended.
    public static function template(string $type, bool $current = false): Spreadsheet
    {
        $book = new Spreadsheet();
        $label = ReadyToEatMealSession::KINDS[$type]['label'];

        self::instructionsSheet($book->getActiveSheet(), $label);

        $sheet = $book->createSheet();
        $sheet->setTitle(self::SHEET);

        foreach (self::COLUMNS as $key => [$heading, $letter]) {
            $sheet->setCellValue($letter . '1', $heading . ($key === 'session_id' ? '' : ' *'));
            $sheet->getColumnDimension($letter)->setWidth($key === 'dish' ? 34 : ($key === 'session_id' ? 8 : 15));
        }

        $sheet->getStyle('A:A')->applyFromArray([
            'font' => ['italic' => true, 'color' => ['rgb' => '6B7280']],
            'fill' => ['fillType' => 'solid', 'startColor' => ['rgb' => 'E5E7EB']],
        ]);
        DishImport::header($sheet, 'A1:F1');
        $sheet->freezePane('A2');

        DishImport::put($sheet, 'H1', 'Fill the date and times once, on the first dish of a session. Leave an empty row between sessions.');
        $sheet->getStyle('H1')->getFont()->setItalic(true);

        $row = 2;

        if ($current) {
            $previous = null;

            foreach (self::currentRows($type) as $line) {
                $same = $line['session_id'] === $previous;

                // An empty row between sessions, as the hint asks for.
                if ($previous !== null && ! $same) {
                    $row++;
                }

                $previous = $line['session_id'];

                foreach (self::COLUMNS as $key => [, $letter]) {
                    DishImport::put($sheet, $letter . $row, $same && ! in_array($key, ['dish', 'stock'], true) ? null : $line[$key]);
                }

                $row++;
            }
        }

        // The dropdowns' sources.
        $lists = $book->createSheet();
        $lists->setTitle(self::SHEET_LISTS);
        $dishes = Dish::getAll()->pluck('dish_name')->values()->all();
        $dates = array_map(fn (int $days) => self::day(today()->addDays($days)->toDateString()), range(0, self::DAYS_LISTED));
        // Quarter hours from 6 AM round the clock, so the usual times are at the top of the list.
        $times = array_map(fn (int $quarter) => today()->setTime(6, 0)->addMinutes($quarter * 15)->format('g:i A'), range(0, 95));

        foreach (['A' => ['Dishes', $dishes], 'B' => ['Dates', $dates], 'C' => ['Times', $times]] as $letter => [$heading, $values]) {
            $lists->setCellValue($letter . '1', $heading);
            $lists->getColumnDimension($letter)->setWidth($letter === 'A' ? 34 : 14);

            foreach ($values as $index => $value) {
                DishImport::put($lists, $letter . ($index + 2), $value);
            }
        }

        DishImport::header($lists, 'A1:C1');

        $lastRow = max(self::MAX_ROWS + 1, $row);
        $source = fn (string $letter, int $count) => "'" . self::SHEET_LISTS . "'!\$" . $letter . "\$2:\$" . $letter . "\$" . (max(1, $count) + 1);
        $pick = fn (string $letter, string $from, string $message, string $style) => DishImport::validation($sheet, $letter . '2:' . $letter . $lastRow, DataValidation::TYPE_LIST, $from, null, $message, $style);

        // Date and time only inform: a later date or a time between the quarters may be typed.
        $pick('B', $source('B', count($dates)), 'Pick a date, or type it as YYYY-MM-DD. Only today and later.', DataValidation::STYLE_INFORMATION);
        $pick('C', $source('C', count($times)), 'Pick a time, or type it like 9:00 AM.', DataValidation::STYLE_INFORMATION);
        $pick('D', $source('C', count($times)), 'Pick a time, or type it like 9:00 AM.', DataValidation::STYLE_INFORMATION);
        $pick('E', $source('A', count($dishes)), 'Pick a dish from the list (add new dishes in the Dish Masterlist first).', DataValidation::STYLE_STOP);
        DishImport::validation($sheet, 'F2:F' . $lastRow, DataValidation::TYPE_WHOLE, '0', (string) self::MAX_STOCK, 'Stock must be a whole number, 0 or more.');

        $book->setActiveSheetIndex(0);

        return $book;
    }

    private static function instructionsSheet(\PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $help, string $label): void
    {
        $help->setTitle('Instructions');

        $lines = [
            'How to import ' . $label . 's',
            '1. Open the "Sessions" sheet. One row is one dish.',
            '2. On the first dish of a session, pick its Session Date, Start Time and End Time.',
            '3. Add its other dishes on the rows below, leaving the date and times empty.',
            '4. Leave an empty row, then start the next session.',
            '5. Save as .xlsx. In the app press Import, choose the file, Check file, Confirm import.',
            '',
            'Good to know',
            'Only today and later are accepted. Sessions dated before today are never changed.',
            'Total Stock is every plate the session offers, plates already ordered included.',
            'An import never deletes a session or removes a dish from one: use Edit for that.',
            'Leave the grey ID column as it is. A new session has no ID.',
            'Type plain values, not formulas. Nobody is notified about imported sessions.',
            '',
            'Example',
        ];

        foreach ($lines as $index => $line) {
            DishImport::put($help, 'A' . ($index + 1), $line);
        }

        $top = count($lines) + 1;
        $example = [
            ['Session Date', 'Start Time', 'End Time', 'Dish', 'Total Stock'],
            ['2026-12-04 Fri', '9:00 AM', '12:00 PM', 'Chicken Adobo', 30],
            [null, null, null, 'Pancit', 20],
            [null, null, null, null, null],
            ['2026-12-05 Sat', '9:00 AM', '12:00 PM', 'Chicken Adobo', 25],
        ];

        foreach ($example as $offset => $cells) {
            foreach ($cells as $position => $value) {
                DishImport::put($help, 'ABCDE'[$position] . ($top + $offset), $value);
            }
        }

        DishImport::header($help, 'A' . $top . ':E' . $top);
        $help->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        $help->getStyle('A8')->getFont()->setBold(true);
        $help->getStyle('A15')->getFont()->setBold(true);

        foreach (['A' => 18, 'B' => 14, 'C' => 14, 'D' => 28, 'E' => 14] as $letter => $width) {
            $help->getColumnDimension($letter)->setWidth($width);
        }
    }

    // The open sessions of the kind from today on, one line per dish still in the Masterlist.
    private static function currentRows(string $type): array
    {
        $sessions = self::upcoming($type)->filter(fn (object $session) => $session->status !== 'ended');
        $dishes = self::dishRows($sessions->keys()->all());
        $names = Dish::getAll()->pluck('dish_name', 'dish_id');
        $rows = [];

        foreach ($sessions as $id => $session) {
            foreach ($dishes[$id] ?? [] as $dishId => $dish) {
                if ($dish->deleted_at === null && isset($names[$dishId])) {
                    $rows[] = [
                        'session_id' => $id,
                        'order_date' => self::day($session->order_date),
                        'start_time' => self::clock($session->start_time),
                        'end_time' => self::clock($session->end_time),
                        'dish' => $names[$dishId],
                        'stock' => (int) $dish->available_stock + (int) $dish->reserved_stock,
                    ];
                }
            }
        }

        return $rows;
    }

    // Sessions of the kind dated today or later, keyed by id, with 'Y-m-d' and 'H:i' values.
    private static function upcoming(string $type): \Illuminate\Support\Collection
    {
        return DB::table('ready_to_eat_meal_sessions')
            ->where('session_type', $type)
            ->whereNull('deleted_at')
            ->whereDate('order_date', '>=', today()->toDateString())
            ->orderBy('order_date')
            ->orderBy('start_time')
            ->get(['ready_to_eat_meal_session_id', 'order_date', 'start_time', 'end_time', 'ended_at', 'is_active'])
            ->mapWithKeys(function (object $session) {
                $session->status = ReadyToEatMealSession::statusOf($session);
                $session->order_date = Carbon::parse($session->order_date)->toDateString();
                $session->start_time = substr((string) $session->start_time, 0, 5);
                $session->end_time = substr((string) $session->end_time, 0, 5);

                return [(int) $session->ready_to_eat_meal_session_id => $session];
            });
    }

    // [session id => [dish id => row]], the dishes that left a session included (they can come back).
    private static function dishRows(array $sessionIds): array
    {
        $rows = [];

        foreach (DB::table('ready_to_eat_meal_session_dishes')->whereIn('ready_to_eat_meal_session_id', $sessionIds)->get() as $row) {
            $rows[(int) $row->ready_to_eat_meal_session_id][(int) $row->dish_id] = $row;
        }

        return $rows;
    }

    /* -------- Reading -------- */

    // Returns ['new' => [...], 'updates' => [...], 'skipped' => [...], 'unchanged' => n, 'errors' => [...]].
    // With any error the caller must store nothing.
    public static function read(string $path, string $type, string $mode = self::MODE_ADD): array
    {
        try {
            $reader = new XlsxReader();
            $reader->setReadDataOnly(true);
            $reader->setReadEmptyCells(false);

            if (! $reader->canRead($path)) {
                return self::failed('This is not an Excel (.xlsx) file. Download the template and fill it in.');
            }

            $sheet = $reader->load($path)->getSheetByName(self::SHEET);

            if (! $sheet) {
                return self::failed('The file has no "' . self::SHEET . '" sheet. Download the template again and keep its sheets.');
            }

            // Formulas are never calculated (see DishImport::grid).
            $grid = DishImport::grid($sheet, self::MAX_ROWS, 'rows');
        } catch (\LengthException $problem) {
            return self::failed($problem->getMessage());
        } catch (Throwable $exception) {
            Log::warning('Session import: the file could not be read.', ['error' => $exception->getMessage()]);

            return self::failed('The file could not be read. Save it as an Excel workbook (.xlsx), or download the template again.');
        }

        return self::judge($grid, $type, $mode);
    }

    public static function judge(array $grid, string $type, string $mode = self::MODE_ADD): array
    {
        $headings = self::ALIASES;

        foreach (self::COLUMNS as $key => [$heading]) {
            $headings[DishImport::normalise($heading)] = $key;
        }

        $columns = DishImport::locateColumns(array_shift($grid) ?? [], $headings);
        $missing = array_diff(array_keys(self::COLUMNS), array_keys($columns), ['session_id']);

        if ($missing !== []) {
            $names = array_map(fn (string $key) => self::COLUMNS[$key][0], $missing);

            return self::failed('Column ' . implode(', ', $names) . ' is missing on the Sessions sheet. Download the template again and keep its headings in row 1.');
        }

        $dishIds = [];

        $dishNames = [];

        foreach (Dish::getAll() as $dish) {
            $dishIds[DishImport::fold($dish->dish_name)][] = (int) $dish->dish_id;
            $dishNames[(int) $dish->dish_id] = $dish->dish_name;
        }

        $existing = self::upcoming($type);
        $open = $existing->filter(fn (object $session) => $session->status !== 'ended');
        $byWindow = $open->mapWithKeys(fn (object $session, int $id) => [self::window($session->order_date, $session->start_time, $session->end_time) => $id]);

        $today = today()->toDateString();
        $errors = [];
        $groups = []; // one per session in the file
        $head = null; // the session cells the rows below inherit
        $headKeys = ['session_id', 'order_date', 'start_time', 'end_time'];

        foreach ($grid as $index => $cells) {
            $number = $index + 2;
            $raw = [];

            foreach (array_keys(self::COLUMNS) as $key) {
                $raw[$key] = isset($columns[$key]) ? ($cells[$columns[$key]] ?? null) : null;
            }

            $text = array_map(fn ($value) => DishImport::text($value), $raw);

            if (implode('', $text) === '') {
                $head = null; // an empty row ends the session

                continue;
            }

            // No ID, date or times: another dish of the session above.
            $inherited = implode('', array_intersect_key($text, array_flip($headKeys))) === '';

            if (! $inherited) {
                $head = array_intersect_key($raw, array_flip($headKeys));
            } elseif ($head === null) {
                $errors[] = 'Row ' . $number . ': fill in the Session Date, Start Time and End Time. Only a row directly below a session may leave them empty.';

                continue;
            } else {
                $raw = array_merge($raw, $head);
                $text = array_map(fn ($value) => DishImport::text($value), $raw);
            }

            $problems = [];
            $sessionProblems = []; // reported once, on the row that carries the date and times

            if (array_filter($text, fn (string $value) => str_starts_with($value, '=')) !== []) {
                $errors[] = 'Row ' . $number . ': a cell holds a formula; type the value instead.';

                continue;
            }

            $date = self::date($raw['order_date']);
            $start = self::time($raw['start_time']);
            $end = self::time($raw['end_time']);

            if ($date === null) {
                $sessionProblems[] = 'Session Date must be a date like ' . $today . '.';
            } elseif ($date < $today) {
                $sessionProblems[] = 'Session Date ' . $date . ' has passed. Only today and later can be imported.';
            }

            if ($start === null || $end === null) {
                $sessionProblems[] = 'Start Time and End Time must be times like 9:00 AM.';
            } elseif ($end <= $start) {
                $sessionProblems[] = 'The end time must be after the start time.';
            }

            $dish = $dishIds[DishImport::fold($text['dish'])] ?? [];

            if (count($dish) !== 1) {
                $problems[] = $text['dish'] === '' ? 'Dish is required.'
                    : ($dish === [] ? '"' . $text['dish'] . '" is not a dish in the Dish Masterlist.' : 'Two dishes are named "' . $text['dish'] . '"; rename one first.');
            }

            if (! ctype_digit($text['stock']) || (int) $text['stock'] > self::MAX_STOCK) {
                $problems[] = 'Total Stock must be a whole number from 0 to ' . self::MAX_STOCK . '.';
            }

            $id = null;

            if ($text['session_id'] !== '') {
                $id = ctype_digit($text['session_id']) ? (int) $text['session_id'] : 0;

                if (! $open->has($id)) {
                    $sessionProblems[] = 'ID ' . $text['session_id'] . ' is not an upcoming session here (ended, past and deleted sessions cannot be changed). Download the file again.';
                }
            }

            if (! $inherited) {
                $problems = array_merge($sessionProblems, $problems);
            }

            if ($problems) {
                $errors[] = 'Row ' . $number . ': ' . implode(' ', $problems);
            }

            if ($problems || $sessionProblems) {
                continue;
            }

            $window = self::window($date, $start, $end);
            $id ??= $byWindow[$window] ?? null;
            $key = $id === null ? $window : '#' . $id;
            $groups[$key] ??= ['row' => $number, 'id' => $id, 'date' => $date, 'start' => $start, 'end' => $end, 'dishes' => []];

            if (self::window($groups[$key]['date'], $groups[$key]['start'], $groups[$key]['end']) !== $window) {
                $errors[] = 'Row ' . $number . ': the date and times differ from row ' . $groups[$key]['row'] . ' of the same session. They must match on every row.';
            } elseif (isset($groups[$key]['dishes'][$dish[0]])) {
                $errors[] = 'Row ' . $number . ': "' . $text['dish'] . '" is already in this session.';
            } else {
                $groups[$key]['dishes'][$dish[0]] = ['stock' => (int) $text['stock'], 'row' => $number, 'name' => $text['dish']];
            }
        }

        $new = [];
        $updates = [];
        $skipped = [];
        $unchanged = 0;
        $moved = []; // groups whose window has to be checked for a clash
        $details = []; // what the review step shows, one card per session of the file
        $plates = fn (int $number) => $number . ($number === 1 ? ' plate' : ' plates');
        $stored = self::dishRows(array_values(array_filter(array_column($groups, 'id'))));

        foreach ($groups as $group) {
            $label = $group['date'] . ' ' . $group['start'] . '-' . $group['end'];

            // A window that is over already would be saved (or moved) as ended.
            $passed = Carbon::parse($group['date'] . ' ' . $group['end'])->lte(now());

            if ($group['id'] === null) {
                if ($passed) {
                    $errors[] = 'Row ' . $group['row'] . ': ' . $label . ' has already passed.';
                }

                $new[] = ['order_date' => $group['date'], 'start_time' => $group['start'], 'end_time' => $group['end'], 'dishes' => array_map(fn (array $dish) => $dish['stock'], $group['dishes'])];
                $moved[] = $group;

                $total = array_sum(array_column($group['dishes'], 'stock'));
                $details[] = self::card('New', $group, count($group['dishes']) . (count($group['dishes']) === 1 ? ' dish, ' : ' dishes, ') . $plates($total), array_map(
                    fn (int $dishId, array $dish) => [$dishNames[$dishId], $plates($dish['stock'])],
                    array_keys($group['dishes']),
                    array_values($group['dishes']),
                ));

                continue;
            }

            if ($mode !== self::MODE_UPDATE) {
                $skipped[] = $label;
                $details[] = self::card('Skipped', $group, 'Already there. It will not be changed.');

                continue;
            }

            $session = $open[$group['id']];
            $window = null;

            if (self::window($session->order_date, $session->start_time, $session->end_time) !== self::window($group['date'], $group['start'], $group['end'])) {
                $window = ['order_date' => $group['date'], 'start_time' => $group['start'], 'end_time' => $group['end']];
                $moved[] = $group;

                if ($passed) {
                    $errors[] = 'Row ' . $group['row'] . ': ' . $label . ' has already passed.';
                }
            }

            $set = [];
            $insert = [];
            $lines = []; // the dishes that change, for the review

            foreach ($group['dishes'] as $dishId => $dish) {
                $row = $stored[$group['id']][$dishId] ?? null;

                if ($row === null) {
                    $insert[$dishId] = $dish['stock'];
                    $lines[] = [$dishNames[$dishId], 'added, ' . $plates($dish['stock'])];

                    continue;
                }

                if ($dish['stock'] < (int) $row->reserved_stock) {
                    $errors[] = 'Row ' . $dish['row'] . ': ' . (int) $row->reserved_stock . ' plates of "' . $dish['name'] . '" are already ordered, so Total Stock cannot be lower.';
                } elseif ($row->deleted_at !== null || $dish['stock'] !== (int) $row->available_stock + (int) $row->reserved_stock) {
                    $set[$dishId] = $dish['stock'];
                    $lines[] = [$dishNames[$dishId], $row->deleted_at !== null
                        ? 'added back, ' . $plates($dish['stock'])
                        : ((int) $row->available_stock + (int) $row->reserved_stock) . ' → ' . $plates($dish['stock'])];
                }
            }

            if ($window === null && $set === [] && $insert === []) {
                $unchanged++;
                $details[] = self::card('No change', $group, 'Same as it is now.');
            } else {
                $details[] = self::card('Update', $group, $window === null
                    ? 'Date and times stay. Dishes not listed here stay as they are.'
                    : 'Moved from ' . self::when($session->order_date, $session->start_time, $session->end_time) . '.', $lines);

                $updates[] = ['id' => $group['id'], 'window' => $window, 'set' => $set, 'insert' => $insert];
            }
        }

        $errors = array_merge($errors, self::clashes($open, $moved, $mode));

        if ($groups === [] && $errors === []) {
            return self::failed('The file has no sessions. Fill in the Sessions sheet from row 2.');
        }

        if (count($errors) > DishImport::MAX_REPORTED) {
            $more = count($errors) - DishImport::MAX_REPORTED;
            $errors = array_slice($errors, 0, DishImport::MAX_REPORTED);
            $errors[] = 'and ' . $more . ' more row' . ($more === 1 ? '' : 's') . ' with problems.';
        }

        return $errors ? self::failed(...$errors) : ['new' => $new, 'updates' => $updates, 'skipped' => $skipped, 'unchanged' => $unchanged, 'details' => $details, 'errors' => []];
    }

    // The menu offers ONE live session per kind (ReadyToEatMealSession::overlaps), so no new or moved
    // window may run into another open one, judged on what the sessions will be AFTER the file.
    private static function clashes(\Illuminate\Support\Collection $open, array $moved, string $mode): array
    {
        $after = [];

        foreach ($open as $id => $session) {
            $after['#' . $id] = [$session->order_date, $session->start_time, $session->end_time];
        }

        foreach ($moved as $group) {
            $after[$group['id'] === null ? 'new' . $group['row'] : '#' . $group['id']] = [$group['date'], $group['start'], $group['end']];
        }

        $errors = [];

        foreach ($moved as $group) {
            $own = $group['id'] === null ? 'new' . $group['row'] : '#' . $group['id'];

            foreach ($after as $key => [$date, $start, $end]) {
                if ($key !== $own && $date === $group['date'] && $group['start'] < $end && $group['end'] > $start) {
                    $errors[] = 'Row ' . $group['row'] . ': ' . $group['date'] . ' ' . $group['start'] . '-' . $group['end'] . ' overlaps another session (' . $start . '-' . $end . ').';

                    break;
                }
            }
        }

        return $errors;
    }

    /* -------- Storing -------- */

    // Save what read() accepted, in one transaction. Nobody is notified: a month of sessions would
    // send everyone a month of "a new session is open" messages at once.
    public static function store(array $result, string $type, int $userId): void
    {
        DB::transaction(function () use ($result, $type, $userId) {
            $now = now();
            $inserts = [];
            $add = function (int $sessionId, array $dishes) use (&$inserts, $now) {
                foreach ($dishes as $dishId => $stock) {
                    $inserts[] = [
                        'ready_to_eat_meal_session_id' => $sessionId,
                        'dish_id' => $dishId,
                        'available_stock' => $stock,
                        'reserved_stock' => 0,
                        'is_available' => 1,
                        'is_active' => 1,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }
            };

            foreach ($result['new'] as $session) {
                $add(DB::table('ready_to_eat_meal_sessions')->insertGetId([
                    'session_type' => $type,
                    'order_date' => $session['order_date'],
                    'start_time' => $session['start_time'],
                    'end_time' => $session['end_time'],
                    'created_by' => $userId,
                    'is_active' => 1,
                    'created_at' => $now,
                    'updated_at' => $now,
                ], 'ready_to_eat_meal_session_id'), $session['dishes']);
            }

            foreach ($result['updates'] as $update) {
                if ($update['window'] !== null) {
                    DB::table('ready_to_eat_meal_sessions')
                        ->where('ready_to_eat_meal_session_id', $update['id'])
                        ->update($update['window'] + ['updated_at' => $now]);
                }

                // One UPDATE per distinct total (stocks repeat a lot), not one per dish.
                $byTotal = [];

                foreach ($update['set'] as $dishId => $total) {
                    $byTotal[$total][] = $dishId;
                }

                foreach ($byTotal as $total => $dishIds) {
                    $total = (int) $total;

                    // Worked out from reserved_stock inside the statement, so an order placed since the
                    // check is counted. No subtraction below zero: MySQL refuses it on unsigned columns.
                    DB::table('ready_to_eat_meal_session_dishes')
                        ->where('ready_to_eat_meal_session_id', $update['id'])
                        ->whereIn('dish_id', $dishIds)
                        ->update([
                            'available_stock' => DB::raw('CASE WHEN reserved_stock > ' . $total . ' THEN 0 ELSE ' . $total . ' - reserved_stock END'),
                            'is_available' => 1,
                            'is_active' => 1,
                            'deleted_at' => null,
                            'updated_at' => $now,
                        ]);
                }

                $add($update['id'], $update['insert']);
            }

            foreach (array_chunk($inserts, 500) as $chunk) {
                DB::table('ready_to_eat_meal_session_dishes')->insert($chunk);
            }
        });
    }

    // The sentence the person reads: `$done` false = what a check found, true = what was saved.
    public static function summary(array $result, bool $done): string
    {
        $count = fn (int $number) => $number . ($number === 1 ? ' session' : ' sessions');
        $adds = count($result['new']);
        $updates = count($result['updates']);
        $sentences = [];

        if ($adds + $updates === 0) {
            $sentences[] = 'Nothing to import.';
        }

        if ($adds > 0) {
            $sentences[] = $count($adds) . ($done ? ' imported.' : ' to add.');
        }

        if ($updates > 0) {
            $sentences[] = $count($updates) . ($done ? ' updated.' : ' to update.');
        }

        if ($result['unchanged'] > 0) {
            $sentences[] = $count($result['unchanged']) . ' unchanged.';
        }

        if ($result['skipped'] !== []) {
            $sentences[] = $count(count($result['skipped'])) . ' skipped because already there.';
        }

        return implode(' ', $sentences);
    }

    /* -------- Cells -------- */

    // One card of the review step; `lines` are [dish, what happens to it].
    private static function card(string $tag, array $group, string $note, array $lines = []): array
    {
        return ['tag' => $tag, 'title' => self::when($group['date'], $group['start'], $group['end']), 'note' => $note, 'lines' => $lines];
    }

    private static function when(string $date, string $start, string $end): string
    {
        return Carbon::parse($date)->format('D, M j, Y') . ' · ' . self::clock($start) . ' to ' . self::clock($end);
    }

    // "2026-12-04 Fri": the weekday makes the right date easy to pick.
    private static function day(string $date): string
    {
        return Carbon::parse($date)->format('Y-m-d D');
    }

    // "09:00" -> "9:00 AM".
    private static function clock(string $time): string
    {
        return Carbon::parse($time)->format('g:i A');
    }

    private static function window(string $date, string $start, string $end): string
    {
        return $date . ' ' . $start . ' ' . $end;
    }

    // A date cell is a number when Excel recognised it, else "2026-12-05" with or without its weekday.
    private static function date(mixed $value): ?string
    {
        if (is_int($value) || is_float($value)) {
            return $value > 1 && $value < 100000 ? ExcelDate::excelToDateTimeObject($value)->format('Y-m-d') : null;
        }

        $text = DishImport::text($value);

        return preg_match('/^(\d{4})-(\d{2})-(\d{2})(?: [A-Za-z]{3})?$/', $text, $part) && checkdate((int) $part[2], (int) $part[3], (int) $part[1]) ? substr($text, 0, 10) : null;
    }

    // A time cell is a fraction of a day when Excel recognised it, else "9:00", "09:00" or "1:30 PM".
    private static function time(mixed $value): ?string
    {
        if (is_int($value) || is_float($value)) {
            $minutes = (int) round($value * 1440);

            return $value >= 0 && $minutes < 1440 ? sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60) : null;
        }

        if (! preg_match('/^(\d{1,2}):([0-5]\d)(?::00)?\s*([AaPp][Mm])?$/', DishImport::text($value), $part)) {
            return null;
        }

        $hour = (int) $part[1];

        if (($part[3] ?? '') !== '') {
            if ($hour < 1 || $hour > 12) {
                return null;
            }

            $hour = $hour % 12 + (strtolower($part[3]) === 'pm' ? 12 : 0);
        }

        return $hour < 24 ? sprintf('%02d:%s', $hour, $part[2]) : null;
    }

    private static function failed(string ...$messages): array
    {
        return ['new' => [], 'updates' => [], 'skipped' => [], 'unchanged' => 0, 'details' => [], 'errors' => array_values($messages)];
    }
}
