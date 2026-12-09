<?php

namespace App\Http\Controllers;

use App\Exceptions\DishGoneException;
use App\Models\Dish;
use App\Models\DishType;
use App\Support\DishImport;
use App\Support\GoogleChat;
use App\Support\ItemSync;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Yajra\DataTables\Facades\DataTables;

class DishController extends Controller implements HasMiddleware
{
    // Each method only runs with the matching permission.
    public static function middleware(): array
    {
        return [
            new Middleware('permission:view dishes', only: ['index']),
            new Middleware('permission:edit dishes', only: ['edit', 'update', 'importTemplate', 'import', 'bulkEdit', 'bulkUpdate', 'image']),
            new Middleware('permission:sync dishes', only: ['sync']),
            new Middleware('throttle:10,1', only: ['sync']),
            // Reading a spreadsheet is the heaviest thing this page does: a few files a minute are plenty.
            new Middleware('throttle:20,1', only: ['import']), // a check and a confirm are two requests
        ];
    }

    // Display the page, and the table feed for its AJAX request.
    public function index(Request $request)
    {
        if ($request->ajax()) {
            return DataTables::collection(Dish::getAll())
                ->skipPaging()
                ->addColumn('is_active', fn (object $dish) => $this->statusBadge((bool) $dish->is_active)
                    . (Dish::needsDetails($dish) ? ' ' . $this->needsDetailsBadge() : ''))
                ->addColumn('action', function (object $dish) {
                    $view = 'mx-0.5 rounded-full border border-gray-200 px-3 py-1.5 font-medium text-slate-600 dark:border-gray-600 transition hover:bg-slate-100 hover:text-slate-900 focus:outline-none focus:ring-2 focus:ring-slate-300 dark:text-slate-400 dark:hover:bg-slate-700/40 dark:hover:text-slate-200';
                    $edit = 'mx-0.5 rounded-full border border-gray-300 px-3 py-1.5 font-medium text-indigo-600 dark:border-gray-500 transition hover:bg-indigo-50 hover:text-indigo-900 focus:outline-none focus:ring-2 focus:ring-indigo-300 dark:text-indigo-400 dark:hover:bg-indigo-900/30 dark:hover:text-indigo-200';

                    $buttons = '';

                    // A button only shows when the matching permission lets the click through.
                    if (auth()->user()->can('view dishes')) {
                        // Read only: it loads the same record the edit drawer does.
                        $buttons .= '<button type="button" data-row-action="view"'
                            . ' data-id="' . $dish->dish_id . '"'
                            . ' data-loading-label="' . e(__('Loading...')) . '"'
                            . ' data-load-error="' . e(__('Unable to load this dish.')) . '"'
                            . ' data-view-url="' . e(route('dishes.edit', $dish->dish_id)) . '"'
                            . ' class="' . $view . '">' . e(__('View')) . '</button>';
                    }

                    if (auth()->user()->can('edit dishes')) {
                        $buttons .= '<button type="button" data-row-action="edit"'
                            . ' data-id="' . $dish->dish_id . '"'
                            . ' data-loading-label="' . e(__('Loading...')) . '"'
                            . ' data-edit-url="' . e(route('dishes.edit', $dish->dish_id)) . '"'
                            . ' data-update-url="' . e(route('dishes.update', $dish->dish_id)) . '"'
                            . ' class="' . $edit . '">' . e(__('Edit')) . '</button>';
                    }

                    return $buttons;
                })
                ->rawColumns(['is_active', 'action'])
                ->toJson();
        }

        return view('dishes.index', [
            // The "dishes need details" prompt: every visit until none is left, never on top of the Google Chat one.
            'needsDetails' => $request->user()->can('edit dishes') && ! GoogleChat::shouldPrompt($request->user())
                ? Dish::getAll()->filter(fn (object $dish) => Dish::needsDetails($dish))->count()
                : 0,
            // The drawer's picker offers the available types only.
            'dishTypes' => DishType::activeOptions(),
            // The filter lists every live type, so a dish tagged with a type
            // that was turned off can still be found.
            'dishTypeFilters' => DishType::getAll(),
        ]);
    }

    // Get one dish, for the edit drawer.
    public function edit($id)
    {
        $dish = Dish::findById((int) $id);

        if (! $dish) {
            return $this->errorResponse('Dish not found.', 404);
        }

        // Return the stored image as a public URL so the edit drawer can preview
        // it. Rows that already hold an absolute URL (fixtures, factories) are
        // left alone, exactly like the table feed does it.
        if ($dish->image && ! str_starts_with($dish->image, 'http')) {
            $dish->image = Storage::disk('public')->url($dish->image);
        }

        $dish->dish_name = Dish::label($dish->dish_name);

        // Types travel with the record: the edit drawer ticks the boxes and the
        // view drawer prints the chips.
        $dish->dish_types = Dish::typesOfDish((int) $id);

        $dish->price_history = Dish::priceHistory((int) $id);

        // The view drawer shows the same badge the table renders, so its markup
        // is not written a second time in JavaScript.
        $dish->status = $this->statusBadge((bool) $dish->is_active);

        return response()->json($dish);
    }

    // Bring the masterlist in line with the company item list. `preview` = only say what it would do.
    public function sync(Request $request)
    {
        if (! config('database.connections.items.database')) {
            return $this->errorResponse('The item database is not set up yet (ITEMS_DB_* in .env).', 422);
        }

        try {
            $items = ItemSync::items();
        } catch (\Throwable $exception) {
            // The driver's message holds the host and the SQL: it goes to the log, not the screen.
            Log::warning('Dish sync: the item database could not be read.', ['error' => $exception->getMessage()]);

            return $this->errorResponse('The item database could not be read. Check the connection and try again.', 422);
        }

        // Dishes with no item are removed, so an empty answer would empty the masterlist.
        if ($items === []) {
            return $this->errorResponse('The item list came back empty, so nothing was changed.', 422);
        }

        $preview = $request->boolean('preview');

        return $this->successResponse(ItemSync::summary(ItemSync::run($items, ! $preview), ! $preview));
    }

    // The Excel template of the import: the instructions, the Dish Types table (the available types are
    // already in it; new ones are typed below) and the Dishes table filled with the masterlist as it is
    // now. It reads the whole menu, so it also needs `view dishes`.
    public function importTemplate(Request $request)
    {
        abort_unless($request->user()->can('view dishes'), 403);

        $book = DishImport::template(DishType::activeOptions(), Dish::forImport());

        return response()->streamDownload(function () use ($book) {
            (new Xlsx($book))->save('php://output');
        }, 'dish-masterlist.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    // Fill in the details of dishes (and add dish types) from an Excel file. It never adds or deletes
    // a dish. All or nothing: any problem in any row stores nothing and answers 422 with one message
    // per row, so the file can be fixed and sent again. `preview` = only say what it WOULD do.
    public function import(Request $request)
    {
        // The extension is checked here; whether it really is a workbook is what reading it tells.
        $request->validate([
            'file' => ['required', 'file', 'extensions:xlsx', 'max:2048'],
            'preview' => ['nullable', 'boolean'],
        ], [
            'file.required' => 'Choose the Excel file to import.',
            'file.extensions' => 'The file must be an Excel workbook (.xlsx). Download the template to start.',
            'file.max' => 'The file may not be larger than 2 MB.',
        ]);

        // Adding dish types is its own permission: without it the file may only use the existing types.
        $result = DishImport::read($request->file('file')->getRealPath(), (bool) $request->user()->can('create dish-types'));

        if ($result['errors']) {
            throw ValidationException::withMessages(['file' => $result['errors']]);
        }

        if ($request->boolean('preview')) {
            return $this->successResponse(DishImport::summary($result, false));
        }

        try {
            DishImport::store($result);
        } catch (DishGoneException) {
            throw ValidationException::withMessages(['file' => ['A dish in the file was deleted while it was being imported. Nothing was imported: download the template again.']]);
        }

        return $this->successResponse(DishImport::summary($result, true));
    }

    // The Bulk edit page: every dish's details in one table. It shows the whole menu, so it also needs `view dishes`.
    public function bulkEdit(Request $request)
    {
        abort_unless($request->user()->can('view dishes'), 403);

        $dishes = Dish::getAll();

        return view('dishes.bulk-edit', [
            'dishes' => $dishes,
            // What the table feed does not carry: description, calories, rice.
            'details' => Dish::forImport(),
            'dishTypes' => DishType::activeOptions(),
            // Indexed by is_active: the same badge as the table, shown read only.
            'badges' => [$this->statusBadge(false), $this->statusBadge(true)],
            'needsDetails' => $dishes->filter(fn (object $dish) => Dish::needsDetails($dish))->count(),
        ]);
    }

    // Save the rows changed on the Bulk edit page, with the import's rules: all or nothing, `preview` = only
    // check. The rows arrive as JSON: a form post of a few hundred dishes would pass PHP's max_input_vars.
    public function bulkUpdate(Request $request)
    {
        $input = $request->validate([
            'preview' => ['required', 'boolean'],
            'rows' => ['required', 'array', 'max:' . DishImport::MAX_ROWS],
            'rows.*.id' => ['required', 'integer', 'distinct'],
            'rows.*.types' => ['present', 'array'],
            'rows.*.types.*' => ['integer'],
            'rows.*.price' => ['nullable', 'string'],
            'rows.*.calories' => ['nullable', 'string'],
            'rows.*.description' => ['nullable', 'string'],
            'rows.*.includes_rice' => ['required', 'boolean'],
        ]);

        $result = DishImport::fromRows($input['rows']);

        if ($result['errors']) {
            throw ValidationException::withMessages($result['errors']);
        }

        $count = count($result['updates']);

        if ($input['preview']) {
            return $this->successResponse(trans_choice(':count dish will be updated.|:count dishes will be updated.', $count));
        }

        try {
            DishImport::store($result);
        } catch (DishGoneException) {
            throw ValidationException::withMessages(['rows' => ['A dish was removed while saving. Nothing was saved: reload the page.']]);
        }

        return $this->successResponse(trans_choice(':count dish updated.|:count dishes updated.', $count));
    }

    // Replace one dish's picture (the Bulk edit page sends them one at a time: PHP takes 20 files a request).
    public function image(Request $request, $id)
    {
        $dish = Dish::findById((int) $id);

        if (! $dish) {
            return $this->errorResponse('Dish not found.', 404);
        }

        $request->validate(['image' => ['required', ...array_diff(self::detailRules()['image'], ['nullable'])]]);

        if (Dish::updateDish((int) $id, ['image' => $this->storeUploadedImage($request->file('image'))]) > 0) {
            $this->deleteImage($dish->image);
        }

        return $this->successResponse('Picture saved.');
    }

    // Update a dish.
    public function update(Request $request, $id)
    {
        $dish = Dish::findById((int) $id);

        if (! $dish) {
            return $this->errorResponse('Dish not found.', 404);
        }

        // A synced dish's name and status belong to the item list, whatever was posted.
        if ($dish->item_code !== null) {
            $request->merge(['dish_name' => $dish->dish_name, 'is_active' => (bool) $dish->is_active]);
        }

        $validated = $this->validateDish($request);

        $previousImage = $dish->image;

        // A new file replaces the old one; the X on the drawer asks removal.
        if ($request->hasFile('image')) {
            $validated['image'] = $this->storeUploadedImage($request->file('image'));
        } elseif ($request->boolean('remove_image')) {
            $validated['image'] = null;
        }

        $updated = Dish::updateDish((int) $id, $validated);

        // Drop the old file only once the row no longer points at it.
        if ($updated > 0 && array_key_exists('image', $validated)) {
            $this->deleteImage($previousImage);
        }

        return $this->successResponse('Dish updated successfully.');
    }

    // Validation and normalisation of the edit form.
    protected function validateDish(Request $request): array
    {
        $request->merge([
            'is_active' => $request->boolean('is_active'),
            // Does the plate normally come with rice? (Ala carte can only take rice off such a dish.)
            'includes_rice' => $request->boolean('includes_rice'),
            'remove_image' => $request->boolean('remove_image'),
        ]);

        return $request->validate([
            'dish_name' => ['required', 'string', 'max:255'],
            'remove_image' => ['boolean'],
            'is_active' => ['required', 'boolean'],
        ] + self::detailRules(), self::detailMessages());
    }

    // The rules of a dish's details, shared with the Request Dish form (the sync copies them over).
    public static function detailRules(): array
    {
        return [
            'dish_types' => ['required', 'array', 'min:1'],
            'dish_types.*' => ['integer', 'exists:dish_types,dish_type_id'],
            'description' => ['nullable', 'string', 'max:255'],
            'image' => ['nullable', 'file', 'image', 'mimes:jpeg,png,jpg,gif,webp', 'max:2048'],
            // Never free: an order at 0.00 could ask for a proof of payment of nothing (a 100%
            // discount is the way to give food away).
            'price' => ['required', 'numeric', 'min:0.01'],
            'calories' => ['nullable', 'integer', 'min:0'],
            'includes_rice' => ['required', 'boolean'],
        ];
    }

    public static function detailMessages(): array
    {
        return [
            'dish_types.required' => 'Pick at least one dish type.',
            'dish_types.min' => 'Pick at least one dish type.',
        ];
    }

    // A synced dish still waiting for its price and types.
    protected function needsDetailsBadge(): string
    {
        return '<span data-status="needs-details" class="inline-flex items-center whitespace-nowrap rounded-full bg-amber-100 px-2.5 py-0.5 text-xs font-medium text-amber-800 dark:bg-amber-900/40 dark:text-amber-200">'
            . e(__('Needs details')) . '</span>';
    }

    // Store an uploaded image on the public disk and return its relative path.
    protected function storeUploadedImage(?UploadedFile $file): ?string
    {
        if (! $file) {
            return null;
        }

        return $file->store('dishes', 'public');
    }

    // Delete an image from the public disk when it is no longer referenced.
    protected function deleteImage(?string $path): void
    {
        if (! $path) {
            return;
        }

        Storage::disk('public')->delete($path);
    }
}
