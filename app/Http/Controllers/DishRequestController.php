<?php

namespace App\Http\Controllers;

use App\Models\Dish;
use App\Models\DishRequest;
use App\Models\DishType;
use App\Support\DishImport;
use App\Support\OrderNotifier;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Validation\ValidationException;

// The Dish Requests page: ask for a dish that is not in the item list yet.
class DishRequestController extends Controller implements HasMiddleware
{
    public static function middleware(): array
    {
        return [
            new Middleware('permission:request dishes'),
            new Middleware('throttle:20,1', only: ['store']),
        ];
    }

    // The page, or its list when asked for JSON.
    public function index(Request $request)
    {
        if (! $request->expectsJson()) {
            return view('dish-requests.index', ['dishTypes' => DishType::activeOptions()]);
        }

        // Whoever runs the sync may clear any request; the others only their own.
        $all = $request->user()->can('sync dishes');

        return response()->json(DishRequest::recent()->map(fn (object $row) => [
            'dish_name' => $row->dish_name,
            'notes' => $row->notes,
            'status' => $row->status,
            'requested_by' => trim((string) $row->requested_by_name),
            'date' => substr((string) $row->created_at, 0, 10),
            'cancel_url' => $row->status === DishRequest::PENDING && ($all || (int) $row->requested_by === $request->user()->id)
                ? route('dish-requests.destroy', $row->dish_request_id, false)
                : null,
        ]));
    }

    public function store(Request $request)
    {
        $request->merge(['includes_rice' => $request->boolean('includes_rice')]);

        $validated = $request->validate([
            'dish_name' => ['required', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:500'],
        ] + DishController::detailRules(), DishController::detailMessages());

        $name = trim($validated['dish_name']);

        if (Dish::getAll()->contains(fn (object $dish) => DishImport::fold($dish->dish_name) === DishImport::fold($name))) {
            throw ValidationException::withMessages(['dish_name' => 'This dish is already on the masterlist.']);
        }

        if (DishRequest::pendingExists($name)) {
            throw ValidationException::withMessages(['dish_name' => 'This dish was already requested.']);
        }

        // Stored only once everything passed.
        $validated['image'] = $request->file('image')?->store('dishes', 'public');

        $id = DishRequest::create($name, $validated['notes'] ?? null, $request->user()->id, $validated);

        // After the save; the people picked in System Configuration (Dish requests) are told.
        OrderNotifier::dishRequested($id);

        return $this->successResponse('Dish requested.');
    }

    public function destroy(Request $request, $id)
    {
        $row = DishRequest::findById((int) $id);

        if (! $row || $row->status !== DishRequest::PENDING) {
            return $this->errorResponse('Request not found.', 404);
        }

        abort_if((int) $row->requested_by !== $request->user()->id && ! $request->user()->can('sync dishes'), 403);

        DishRequest::delete((int) $id);

        return $this->successResponse('Request cancelled.');
    }
}
