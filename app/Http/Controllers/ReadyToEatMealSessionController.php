<?php

namespace App\Http\Controllers;

use App\Models\Dish;
use App\Models\Order;
use App\Models\ReadyToEatMealSession;
use App\Models\Setting;
use App\Support\OrderNotifier;
use App\Support\SessionImport;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Yajra\DataTables\Facades\DataTables;

// The staff pages of one kind of session. SnackCartSessionController extends this with its own
// TYPE: same screens and rules, its own routes and permissions.
class ReadyToEatMealSessionController extends Controller implements HasMiddleware
{
    protected const TYPE = ReadyToEatMealSession::READY_TO_EAT;

    // Each method only runs with the matching permission.
    public static function middleware(): array
    {
        $resource = ReadyToEatMealSession::KINDS[static::TYPE]['resource'];

        return [
            new Middleware('permission:view ' . $resource, only: ['index', 'show']),
            new Middleware('permission:create ' . $resource, only: ['store', 'import', 'importTemplate']),
            new Middleware('permission:edit ' . $resource, only: ['edit', 'update']),
            new Middleware('permission:delete ' . $resource, only: ['destroy']),
            new Middleware('permission:end ' . $resource, only: ['end']),
            // Announcing is part of handing orders over, so it follows the Complete permission
            // (the session page itself still needs `view ready-to-eat-meal-sessions`).
            new Middleware('permission:complete orders', only: ['announceReady']),
        ];
    }

    // Display the page, and the table feed for its AJAX request.
    public function index(Request $request)
    {
        if ($request->ajax()) {
            $dishes = ReadyToEatMealSession::dishesBySession();

            return DataTables::collection(ReadyToEatMealSession::getAll()->where('session_type', static::TYPE)->values())
                ->skipPaging()
                ->addColumn('dishes', fn (object $session) => $dishes[$session->ready_to_eat_meal_session_id] ?? [])
                ->addColumn('status', fn (object $session) => $this->sessionBadge($session->status))
                ->addColumn('action', function (object $session) {
                    $view = 'mx-0.5 rounded-full border border-gray-200 px-3 py-1.5 font-medium text-slate-600 dark:border-gray-600 transition hover:bg-slate-100 hover:text-slate-900 focus:outline-none focus:ring-2 focus:ring-slate-300 dark:text-slate-400 dark:hover:bg-slate-700/40 dark:hover:text-slate-200';
                    $edit = 'mx-0.5 rounded-full border border-gray-300 px-3 py-1.5 font-medium text-indigo-600 dark:border-gray-500 transition hover:bg-indigo-50 hover:text-indigo-900 focus:outline-none focus:ring-2 focus:ring-indigo-300 dark:text-indigo-400 dark:hover:bg-indigo-900/30 dark:hover:text-indigo-200';
                    $end = 'mx-0.5 rounded-full border border-amber-200 px-3 py-1.5 font-medium text-amber-600 dark:border-amber-800 transition hover:bg-amber-50 hover:text-amber-900 focus:outline-none focus:ring-2 focus:ring-amber-300 dark:text-amber-400 dark:hover:bg-amber-900/30 dark:hover:text-amber-200';
                    $delete = 'mx-0.5 rounded-full border border-red-200 px-3 py-1.5 font-medium text-red-600 dark:border-red-900 transition hover:bg-red-50 hover:text-red-900 focus:outline-none focus:ring-2 focus:ring-red-300 dark:text-red-400 dark:hover:bg-red-900/30 dark:hover:text-red-200';

                    $buttons = '';
                    $resource = $this->kind('resource');

                    // A button only shows when the matching permission lets the click through.
                    if (auth()->user()->can('view ' . $resource)) {
                        // Read only, on a page of its own: the session, its stock
                        // and its orders (see show()).
                        $buttons .= '<a href="' . e(route($resource . '.show', $session->ready_to_eat_meal_session_id)) . '"'
                            . ' data-row-link="view"'
                            . ' class="' . $view . '">' . e(__('View')) . '</a>';
                    }

                    if (auth()->user()->can('edit ' . $resource)) {
                        $buttons .= '<button type="button" data-row-action="edit"'
                            . ' data-id="' . $session->ready_to_eat_meal_session_id . '"'
                            . ' data-loading-label="' . e(__('Loading...')) . '"'
                            . ' data-edit-url="' . e(route($resource . '.edit', $session->ready_to_eat_meal_session_id)) . '"'
                            . ' data-update-url="' . e(route($resource . '.update', $session->ready_to_eat_meal_session_id)) . '"'
                            . ' class="' . $edit . '">' . e(__('Edit')) . '</button>';
                    }

                    // Ending is the creator's call, so the button is theirs too.
                    if ($this->canEnd($session)) {
                        $buttons .= '<button type="button" data-row-action="end"'
                            . ' data-id="' . $session->ready_to_eat_meal_session_id . '"'
                            . ' data-subject="' . e($session->order_date) . '"'
                            . ' data-end-url="' . e(route($resource . '.end', $session->ready_to_eat_meal_session_id)) . '"'
                            . ' class="' . $end . '">' . e(__('End')) . '</button>';
                    }

                    if (auth()->user()->can('delete ' . $resource)) {
                        $buttons .= '<button type="button" data-row-action="delete"'
                            . ' data-id="' . $session->ready_to_eat_meal_session_id . '"'
                            . ' data-delete-url="' . e(route($resource . '.destroy', $session->ready_to_eat_meal_session_id)) . '"'
                            . ' class="' . $delete . '">' . e(__('Delete')) . '</button>';
                    }

                    return $buttons;
                })
                ->rawColumns(['status', 'action'])
                ->toJson();
        }

        return view('ready-to-eat-meal-sessions.index', [
            'kind' => ReadyToEatMealSession::KINDS[static::TYPE],
            // The dish list in the create and edit drawers offers every live dish.
            'dishes' => Dish::getAll()->reject(fn (object $dish) => Dish::needsDetails($dish))->values(),
            // The times a new session starts with (System Configuration).
            'sessionWindow' => Setting::sessionWindow(),
        ]);
    }

    // One session on a page of its own: its facts, the stock it offers and, in
    // a table (or cards), every order placed in it. The same URL answers the
    // orders table's AJAX request with its feed.
    public function show(Request $request, $id)
    {
        $session = $this->findSession((int) $id);

        if (! $session) {
            return $request->ajax()
                ? $this->errorResponse($this->kind('label') . ' not found.', 404)
                : abort(404);
        }

        // Each row is decorated for the order popup (badges, proof URL, action URLs): the
        // same decoration the Orders page uses, so both pages offer the same actions.
        $orders = collect(Order::ofSession((int) $id))->map(fn (object $order) => $this->orderRow($order));

        if ($request->ajax()) {
            return DataTables::collection($orders)
                ->skipPaging()
                ->rawColumns(['status_badge', 'payment_badge'])
                ->toJson();
        }

        // A cancelled order is not sales.
        $sold = $orders->reject(fn (object $order) => $order->order_status === 'cancelled');

        return view('ready-to-eat-meal-sessions.show', [
            'kind' => ReadyToEatMealSession::KINDS[static::TYPE],
            'session' => $session,
            'statusBadge' => $this->sessionBadge($session->status),
            'canEnd' => $this->canEnd($session),
            // Orders the "Announce ready" button would tell right now (ready_url is only set for
            // someone who may announce, so this is 0 for everyone else and the button is not drawn).
            'waitingCount' => $orders->filter(fn (object $order) => $order->ready_url !== null)->count(),
            // A snack cart order is ready from the start, so only meal sessions are announced.
            'canAnnounce' => static::TYPE === ReadyToEatMealSession::READY_TO_EAT && auth()->user()->can('complete orders'),
            'ordersCount' => $orders->count(),
            'itemsSold' => (int) $sold->sum('items_count'),
            'salesTotal' => (float) $sold->sum('total_amount'),
        ]);
    }

    // Tell every customer whose order of this session is waiting that it is ready for pick up.
    // Works on any session, ended ones too (orders are still being handed over after the
    // window closes). Orders that cannot be announced yet (payment not verified, rejected,
    // already announced, completed, cancelled) are skipped, not an error.
    public function announceReady($id)
    {
        if (! $this->findSession((int) $id)) {
            return $this->errorResponse($this->kind('label') . ' not found.', 404);
        }

        $announced = Order::announceReady(array_column(Order::ofSession((int) $id), 'order_id'));

        if ($announced === []) {
            return $this->errorResponse('No order is waiting to be announced. Orders need a verified payment (or cash on pick up) and are announced once.', 422);
        }

        OrderNotifier::ready($announced);

        return $this->successResponse(count($announced) === 1
            ? '1 customer was told their order is ready for pick up.'
            : count($announced) . ' customers were told their orders are ready for pick up.');
    }

    // Get one session with its dishes, for the edit drawer.
    public function edit($id)
    {
        $session = $this->findSession((int) $id);

        if (! $session) {
            return $this->errorResponse($this->kind('label') . ' not found.', 404);
        }

        return response()->json($session);
    }

    // Create a session with the dishes it offers and their stock.
    public function store(Request $request)
    {
        $validated = $this->validateSession($request);

        $this->refuseOverlap($validated);

        $sessionId = ReadyToEatMealSession::createSession(
            $validated + ['created_by' => auth()->id(), 'session_type' => static::TYPE],
            $this->postedStocks($request, $validated['dish_ids'])
        );

        OrderNotifier::sessionOpened($sessionId);

        return $this->successResponse($this->kind('label') . ' created successfully.');
    }

    // The Excel template: blank, or (`?current=1`) filled with this kind's upcoming sessions.
    public function importTemplate(Request $request)
    {
        $current = $request->boolean('current');

        abort_if($current && ! $request->user()->can('view ' . $this->kind('resource')), 403);

        $book = SessionImport::template(static::TYPE, $current);

        return response()->streamDownload(function () use ($book) {
            (new Xlsx($book))->save('php://output');
        }, $this->kind('resource') . ($current ? '' : '-template') . '.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    // Import sessions from an Excel file, all or nothing (422 with one line per row to fix).
    // `mode` = add (default) or update, which also needs the edit permission; `preview` = only check.
    public function import(Request $request)
    {
        $request->validate([
            'file' => ['required', 'file', 'extensions:xlsx', 'max:2048'],
            'mode' => ['nullable', 'in:' . SessionImport::MODE_ADD . ',' . SessionImport::MODE_UPDATE],
            'preview' => ['nullable', 'boolean'],
        ], [
            'file.required' => 'Choose the Excel file to import.',
            'file.extensions' => 'The file must be an Excel workbook (.xlsx). Download the template to start.',
            'file.max' => 'The file may not be larger than 2 MB.',
        ]);

        $mode = $request->input('mode') ?: SessionImport::MODE_ADD;

        abort_if($mode === SessionImport::MODE_UPDATE && ! $request->user()->can('edit ' . $this->kind('resource')), 403);

        $result = SessionImport::read($request->file('file')->getRealPath(), static::TYPE, $mode);

        if ($result['errors']) {
            throw ValidationException::withMessages(['file' => $result['errors']]);
        }

        if ($request->boolean('preview')) {
            $response = $this->successResponse(SessionImport::summary($result, false));

            // The review step also lists each session of the file.
            return $response->setData($response->getData(true) + ['details' => $result['details']]);
        }

        SessionImport::store($result, static::TYPE, (int) auth()->id());

        return $this->successResponse(SessionImport::summary($result, true));
    }

    // Update a session and replace the dishes it offers.
    public function update(Request $request, $id)
    {
        $session = $this->findSession((int) $id);

        if (! $session) {
            return $this->errorResponse($this->kind('label') . ' not found.', 404);
        }

        $validated = $this->validateSession($request);

        // Only a window that is moved can start a clash, and only an open session can clash:
        // an ended one is history, and a session that already overlapped another before this
        // check existed must still accept a stock or dish edit that leaves its window alone.
        if ($session->status !== 'ended' && $this->windowMoved($session, $validated)) {
            $this->refuseOverlap($validated, (int) $id);
        }

        ReadyToEatMealSession::updateSession(
            (int) $id,
            $validated,
            $this->postedStocks($request, $validated['dish_ids']),
            $this->postedLoadedStocks($request, $validated['dish_ids'])
        );

        return $this->successResponse($this->kind('label') . ' updated successfully.');
    }

    // End a session by hand. Only the user who created it may do this.
    public function end($id)
    {
        $session = $this->findSession((int) $id);

        if (! $session) {
            return $this->errorResponse($this->kind('label') . ' not found.', 404);
        }

        if ($session->status === 'ended') {
            return $this->errorResponse('This ' . $this->kind('label') . ' has already ended.', 422);
        }

        if (! $this->canEnd($session)) {
            return $this->errorResponse('Only the user who created this ' . $this->kind('label') . ' can end it.', 403);
        }

        ReadyToEatMealSession::endSession((int) $id);

        return $this->successResponse($this->kind('label') . ' ended successfully.');
    }

    // Soft delete a session. Refused while it holds orders: they are the record
    // of what was sold, and they point at the session's dishes.
    public function destroy($id)
    {
        if (! $this->findSession((int) $id)) {
            return $this->errorResponse($this->kind('label') . ' not found.', 404);
        }

        if (Order::existsForSession((int) $id)) {
            return $this->errorResponse('Cannot delete this ' . $this->kind('label') . ' because it has orders.', 422);
        }

        ReadyToEatMealSession::deleteSession((int) $id);

        return $this->successResponse($this->kind('label') . ' deleted successfully.');
    }

    // Rules and normalisation shared by create and update.
    protected function validateSession(Request $request): array
    {
        $request->merge([
            'dish_ids' => array_map('intval', (array) $request->input('dish_ids', [])),
        ]);

        return $request->validate([
            'order_date' => ['required', 'date'],
            'start_time' => ['required', 'date_format:H:i'],
            'end_time' => ['required', 'date_format:H:i', 'after:start_time'],
            'dish_ids' => ['required', 'array', 'min:1'],
            'dish_ids.*' => ['integer', $this->dishExistsRule($request)],
            'stocks' => ['required', 'array'],
            'stocks.*' => ['nullable', 'integer', 'min:0'],
            // What each stock box showed when the edit form was opened.
            'loaded_stocks' => ['nullable', 'array'],
            'loaded_stocks.*' => ['nullable', 'integer', 'min:0'],
        ], [
            'dish_ids.required' => 'Pick at least one dish.',
            'dish_ids.min' => 'Pick at least one dish.',
            'end_time.after' => 'The end time must be after the start time.',
        ]);
    }

    // The menu offers ONE live session, so a window may not overlap another one that is still
    // open. A validation error, so the drawer prints it like any other field error (422).
    protected function refuseOverlap(array $validated, ?int $ignoreId = null): void
    {
        if (ReadyToEatMealSession::overlaps($validated['order_date'], $validated['start_time'], $validated['end_time'], $ignoreId, static::TYPE)) {
            throw ValidationException::withMessages([
                'start_time' => 'Another ' . $this->kind('label') . ' is already open in this time window.',
            ]);
        }
    }

    // Did the edit change the date or the times? (The stored time is H:i:s, the form's H:i.)
    protected function windowMoved(object $session, array $validated): bool
    {
        return Carbon::parse($session->order_date)->toDateString() !== Carbon::parse($validated['order_date'])->toDateString()
            || substr((string) $session->start_time, 0, 5) !== $validated['start_time']
            || substr((string) $session->end_time, 0, 5) !== $validated['end_time'];
    }

    // The stock picked for each dish of the session: [dish_id => available_stock].
    protected function postedStocks(Request $request, array $dishIds): array
    {
        $stocks = [];

        foreach ($dishIds as $dishId) {
            $stocks[(int) $dishId] = max(0, (int) $request->input('stocks.' . (int) $dishId, 0));
        }

        return $stocks;
    }

    // The stock each box showed when the edit form was opened: [dish_id => stock].
    // A dish with no loaded value (just added, or a create form) is left out, and
    // its typed stock is then taken as it is.
    protected function postedLoadedStocks(Request $request, array $dishIds): array
    {
        $loaded = [];

        foreach ($dishIds as $dishId) {
            $value = $request->input('loaded_stocks.' . (int) $dishId);

            if ($value !== null && $value !== '') {
                $loaded[(int) $dishId] = max(0, (int) $value);
            }
        }

        return $loaded;
    }

    // Only the user who created the session may end it, and only while it is
    // still open (scheduled or live).
    protected function canEnd(object $session): bool
    {
        return $session->status !== 'ended'
            && (int) $session->created_by === (int) auth()->id()
            && auth()->user()->can('end ' . $this->kind('resource'));
    }

    // A session of THIS controller's kind only: the other kind's id answers "not found", so one
    // kind's permissions never reach the other's sessions.
    protected function findSession(int $sessionId): ?object
    {
        $session = ReadyToEatMealSession::findById($sessionId);

        return $session && $session->session_type === static::TYPE ? $session : null;
    }

    protected function kind(string $key): string
    {
        return ReadyToEatMealSession::KINDS[static::TYPE][$key];
    }
}
