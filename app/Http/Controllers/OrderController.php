<?php

namespace App\Http\Controllers;

use App\Exceptions\AlaCarteRefusedException;
use App\Exceptions\DiscountRefusedException;
use App\Exceptions\StockRanOutException;
use App\Models\Discount;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\ReadyToEatMealSession;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\ReadyToEatMealSessionDish;
use App\Models\Setting;
use App\Support\AlaCarte;
use App\Support\OrderDiscount;
use App\Support\OrderNotifier;
use App\Support\ServerTable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Throwable;
use Yajra\DataTables\Facades\DataTables;

// The ordering side: the menu of the session that is running, and the orders
// placed from it. The Ready-To-Eat Meal Session module owns the sessions themselves.
class OrderController extends Controller implements HasMiddleware
{
    // The field each kind of session arrives in: a cart may hold dishes of both.
    protected const SESSION_FIELDS = [
        'ready_to_eat_meal_session_id' => ReadyToEatMealSession::READY_TO_EAT,
        'snack_cart_session_id' => ReadyToEatMealSession::SNACK_CART,
    ];

    // Why completing / announcing an order is refused while staff have not decided its discount.
    protected const DISCOUNT_PENDING_REFUSAL = 'Approve or reject the discount of this order first.';

    // Each method only runs with the matching permission.
    public static function middleware(): array
    {
        return [
            new Middleware('permission:view menu', only: ['index', 'stock']),
            // Fixing the payment of your own order is part of ordering, so it
            // needs no permission of its own (and the Customer role already has it).
            new Middleware('permission:create orders', only: ['store', 'resubmitProof', 'switchToCash', 'cancelMine', 'resubmitDiscountProof']),
            new Middleware('permission:view my orders|view my pre-orders', only: ['mine']),
            new Middleware('permission:view orders', only: ['all']),
            // Announcing "ready for pick up" is part of handing an order over: same permission.
            new Middleware('permission:complete orders', only: ['complete', 'ready']),
            new Middleware('permission:cancel orders', only: ['cancel']),
        ];
    }

    // Every order of every session, for whoever runs the kitchen: the page, and its table
    // feed on the AJAX request. Each row is decorated like the session page's (orderRow),
    // so the order popup offers the same Complete / Cancel / Verify / Reject here.
    public function all(Request $request)
    {
        if (! $request->ajax()) {
            return view('orders.index');
        }

        // The table asks for ONE page (DataTables serverSide: it sends `draw`): the search, sort and
        // filters are done by the database and only that page is decorated and sent. Without `draw`
        // (a script, an old client) the whole list is answered, as before.
        if ($request->has('draw')) {
            $page = Order::staffPage(ServerTable::params($request), ServerTable::filters($request));

            return DataTables::collection(collect($page['rows'])->map(fn (object $order) => $this->orderRow($order)))
                ->skipPaging()
                ->setTotalRecords($page['total'])
                ->setFilteredRecords($page['filtered'])
                // The database already searched and sorted: the package must not do it again on this page.
                ->filter(fn () => null)
                ->order(fn () => null)
                ->with('filters', Order::staffFilterOptions())
                ->rawColumns(['status_badge', 'payment_badge'])
                ->toJson();
        }

        return DataTables::collection(collect(Order::getAll())->map(fn (object $order) => $this->orderRow($order)))
            ->skipPaging()
            ->rawColumns(['status_badge', 'payment_badge'])
            ->toJson();
    }

    // The orders and pre-orders the signed-in customer placed, in one list, newest first.
    public function mine(Request $request)
    {
        $userId = (int) auth()->id();
        // Each kind only for who may see it.
        $types = array_keys(array_filter([
            'order' => auth()->user()->can('view my orders'),
            'pre-order' => auth()->user()->can('view my pre-orders'),
        ]));

        // A notification links to "?order=ID" ("?pre_order=ID"): go to the page that holds that
        // order, at its card (an anchor alone cannot reach a card on another page). An id that
        // is not the customer's is ignored, so the list simply opens at its first page.
        foreach (['order' => 'order-', 'pre_order' => 'pre-order-'] as $param => $anchor) {
            if (! $request->filled($param)) {
                continue;
            }

            $orderId = (int) $request->query($param);
            $page = Order::pageNumberOf($userId, $orderId, Order::USER_PAGE_SIZE, $types, $param === 'pre_order');

            if ($page !== null) {
                return redirect(route('my-orders.index', $page > 1 ? ['page' => $page] : []) . '#' . $anchor . $orderId);
            }
        }

        // The filter bar (a plain GET form): what was typed, as the model understands it.
        // Bad values are not errors, they just filter nothing (see Order::applyUserFilters()).
        $filters = [
            'q' => mb_substr(trim((string) $request->query('q', '')), 0, 100),
            'type' => in_array($request->query('type'), $types, true) ? $request->query('type') : '',
            'status' => (string) $request->query('status', ''),
            'payment' => (string) $request->query('payment', ''),
            'from' => (string) $request->query('from', ''),
            'to' => (string) $request->query('to', ''),
        ];

        $orders = Order::pageOfUser($userId, $filters, Order::USER_PAGE_SIZE, $types)->withQueryString();

        // A page past the end (an old link, orders deleted): the last one.
        if ($orders->currentPage() > $orders->lastPage() && $orders->lastPage() > 0) {
            return redirect($orders->url($orders->lastPage()));
        }

        // The badges are rendered here, so the view prints markup instead of
        // building it, and the proof travels as a URL the card can link to.
        $canPay = auth()->user()->can('create orders');
        $cash = PaymentMethod::cashOption();
        // One read for the whole page; the cancel itself reads it again.
        $canCancel = $canPay && Setting::customerCancel();
        // Same: one read for the page (a re-sent ID reads it again).
        $discountsOn = Setting::discountsFor('orders');

        foreach ($orders as $order) {
            // A pre-order carries its payment itself and is never announced ready.
            if ($order->is_pre) {
                $order->ready_at = null;
                $order->payment_state = $order->payment_status;
            }

            $order->status_badge = $this->orderStatusBadge($order->order_status, $order->ready_at !== null);
            $order->payment_badge = $this->paymentStatusBadge($order->payment_status);
            $order->proof_url = Payment::proofUrl($order->proof_of_payment);

            // What a click on the card opens (the order popup).
            $order->popup = $this->customerOrderPopup($order, ($order->is_pre ? ($order->session_title ?: __('Pre-order session')) . ' · ' : '')
                . Carbon::parse($order->session_date)->format('M j, Y')
                . ' · ' . substr((string) $order->start_time, 0, 5) . ' – ' . substr((string) $order->end_time, 0, 5)
                . ReadyToEatMealSession::suffix($order->session_type ?? null, true));

            // A pre-order has no customer actions yet.
            if ($order->is_pre) {
                $order->reupload_url = $order->cash_url = $order->discount_reupload_url = $order->cancel_url = null;

                continue;
            }

            // A rejected payment on an order still waiting can be fixed by its
            // customer: a new proof (bank / e-wallet), or cash on pickup. Each
            // URL is set only while it applies and the user may use it.
            $fixable = $canPay && $order->order_status === 'pending' && $order->payment_state === 'rejected';
            $isCash = $order->method_name === PaymentMethod::CASH_ON_PICKUP;

            $order->reupload_url = $fixable && ! $isCash ? route('my-orders.payment.proof', $order->order_id) : null;
            $order->cash_url = $fixable && $cash && ! $isCash ? route('my-orders.payment.cash', $order->order_id) : null;

            // A rejected discount can be tried again with a new ID: only on an order still waiting, while
            // discounts are offered on orders, and not once the (full price) payment was verified.
            $order->discount_reupload_url = $canPay && $discountsOn
                && $order->order_status === 'pending' && ($order->discount_status ?? 'none') === 'rejected'
                && $order->payment_state !== 'verified'
                ? route('my-orders.discount.proof', $order->order_id) : null;

            // Cancel: only while the order waits and its payment is not verified (then staff decide).
            $order->cancel_url = $canCancel && $order->order_status === 'pending' && $order->payment_state !== 'verified'
                ? route('my-orders.cancel', $order->order_id) : null;
        }

        return view('my-orders.index', [
            'orders' => $orders,
            'filters' => $filters,
            'types' => $types,
            // Any filter on: an empty list then means "nothing matches", not "no orders yet".
            'filtered' => collect($filters)->contains(fn ($value) => $value !== ''),
        ]);
    }

    // Complete an order: it was handed over. How the payment settles depends on
    // the method:
    //  - Cash on Pick up is paid at the counter, so completing the order is what
    //    verifies the payment (and stamps whoever completed it).
    //  - Anything else (bank, e-wallet) was paid first and must already be
    //    verified: the payment can be checked as soon as the order exists.
    public function complete($id)
    {
        $orderId = (int) $id;
        $status = Order::statusOf($orderId);

        if ($status === null) {
            return $this->errorResponse('Order not found.', 404);
        }

        if ($status !== 'pending') {
            return $this->errorResponse('Only a pending order can be completed.', 422);
        }

        $payment = Payment::ofOrder($orderId);

        if (! $payment) {
            return $this->errorResponse('This order has no payment to settle.', 422);
        }

        // The price is not final while its discount waits for staff.
        if (Order::discountStatusOf($orderId) === 'pending') {
            return $this->errorResponse(self::DISCOUNT_PENDING_REFUSAL, 422);
        }

        $cash = PaymentMethod::isCashOnPickup($payment);

        if ($payment->payment_status === 'rejected') {
            return $this->errorResponse('The payment of this order was rejected.', 422);
        }

        if (! $cash && $payment->payment_status !== 'verified') {
            return $this->errorResponse('Verify the payment before completing this order.', 422);
        }

        $refused = DB::transaction(function () use ($orderId) {
            // The checks above ran without a lock. Take the order's row lock and
            // judge again, so a Cancel (or a second Complete) that got in first
            // is seen instead of overwritten.
            if (Order::lockedStatus($orderId) !== 'pending') {
                return 'Only a pending order can be completed.';
            }

            if (Order::discountStatusOf($orderId) === 'pending') {
                return self::DISCOUNT_PENDING_REFUSAL;
            }

            $payment = Payment::ofOrder($orderId);

            if (! $payment || $payment->payment_status === 'rejected') {
                return 'The payment of this order was rejected.';
            }

            $cash = PaymentMethod::isCashOnPickup($payment);

            if (! $cash && $payment->payment_status !== 'verified') {
                return 'Verify the payment before completing this order.';
            }

            // Cash is verified by the completion itself.
            if ($cash && $payment->payment_status === 'pending') {
                Payment::setStatus($orderId, 'verified', auth()->id());
                Order::updatePaymentStatus($orderId, 'verified');
            }

            Order::updateStatus($orderId, 'completed');

            return null;
        });

        if ($refused) {
            return $this->errorResponse($refused, 422);
        }

        OrderNotifier::completed($orderId);

        return $this->successResponse('Order completed successfully.');
    }

    // Announce that one order is ready for pick up: its customer (and the watchers) are
    // notified and its badge says so. The order stays pending until it is handed over
    // (complete). The same rule as completing for the payment: cash is paid at the counter,
    // anything else must be verified first. Announcing twice is refused.
    public function ready($id)
    {
        $orderId = (int) $id;
        $status = Order::statusOf($orderId);

        if ($status === null) {
            return $this->errorResponse('Order not found.', 404);
        }

        if ($status !== 'pending') {
            return $this->errorResponse('Only a pending order can be announced as ready.', 422);
        }

        if (Order::readyAtOf($orderId) !== null) {
            return $this->errorResponse('This order was already announced as ready.', 422);
        }

        // announceReady() judges again under a row lock and says nothing when the order no
        // longer qualifies (cancelled, announced or its payment changed since the reads above).
        $announced = Order::announceReady([$orderId]);

        if ($announced === []) {
            // Someone pressed it at the same moment and got in first.
            if (Order::readyAtOf($orderId) !== null) {
                return $this->errorResponse('This order was already announced as ready.', 422);
            }

            if (Order::discountStatusOf($orderId) === 'pending') {
                return $this->errorResponse(self::DISCOUNT_PENDING_REFUSAL, 422);
            }

            $payment = Payment::ofOrder($orderId);

            return $this->errorResponse($payment && $payment->payment_status === 'rejected'
                ? 'The payment of this order was rejected.'
                : 'Verify the payment before announcing this order as ready.', 422);
        }

        OrderNotifier::ready($announced);

        return $this->successResponse('The customer was told the order is ready for pick up.');
    }

    // Cancel a pending order. What it reserved goes back on the menu, and a
    // payment that was still waiting is rejected with the reason, so it can no
    // longer be verified. A payment that was already verified means money was
    // received: that decision has to be undone first, on purpose.
    public function cancel(Request $request, $id)
    {
        // Why it was called off: optional, kept on the order for the reports. The customer is
        // not shown it.
        $validated = $request->validate(['reason' => ['nullable', 'string', 'max:500']]);

        return $this->cancelOrder((int) $id, false, $validated['reason'] ?? null);
    }

    // A customer cancels their OWN pending order, when System Configuration allows it. The same
    // rules and the same stock release as staff's Cancel (one code path, below); the differences
    // are who may ask and that a verified payment is a matter for staff.
    public function cancelMine($id)
    {
        $orderId = (int) $id;

        // Someone else's order answers "not found", like the other my-orders routes.
        if (! $this->isMyOrder($orderId)) {
            return $this->errorResponse('Order not found.', 404);
        }

        // Read on every request: switching it off stops the very next cancel.
        if (! Setting::customerCancel()) {
            return $this->errorResponse('Cancelling your own order is not allowed. Please ask the staff.', 403);
        }

        return $this->cancelOrder($orderId, true);
    }

    // The one cancel: staff's ($byCustomer false) and the customer's own. Either way the order
    // records who cancelled it; $reason is only ever what staff typed.
    protected function cancelOrder(int $orderId, bool $byCustomer, ?string $reason = null)
    {
        $status = Order::statusOf($orderId);

        if ($status === null) {
            return $this->errorResponse('Order not found.', 404);
        }

        if ($status !== 'pending') {
            return $this->errorResponse('Only a pending order can be cancelled.', 422);
        }

        $payment = Payment::ofOrder($orderId);

        if ($payment && $payment->payment_status === 'verified') {
            return $this->errorResponse($this->verifiedRefusal($byCustomer), 422);
        }

        $refused = DB::transaction(function () use ($orderId, $byCustomer, $reason) {
            // Lock the order and judge again: two people pressing Cancel at the
            // same moment must not both give the stock back (that would put
            // plates on the menu that were never cooked).
            if (Order::lockedStatus($orderId) !== 'pending') {
                return 'Only a pending order can be cancelled.';
            }

            $payment = Payment::ofOrder($orderId);

            if ($payment && $payment->payment_status === 'verified') {
                return $this->verifiedRefusal($byCustomer);
            }

            // The stock goes back through the one place that moves it.
            foreach (OrderItem::ofOrder($orderId) as $line) {
                ReadyToEatMealSessionDish::release($line['ready_to_eat_meal_session_dish_id'], $line['quantity']);
            }

            if ($payment && $payment->payment_status === 'pending') {
                // A customer's own cancel is not a reviewer's decision: nobody is stamped as reviewer.
                Payment::setStatus($orderId, 'rejected', $byCustomer ? null : auth()->id(),
                    $byCustomer ? 'The customer cancelled the order.' : 'The order was cancelled.');
                Order::updatePaymentStatus($orderId, 'rejected');
            }

            Order::updateStatus($orderId, 'cancelled', (int) auth()->id(), $reason);

            return null;
        });

        if ($refused) {
            return $this->errorResponse($refused, 422);
        }

        OrderNotifier::cancelled($orderId, $byCustomer);

        return $this->successResponse($byCustomer ? 'Your order was cancelled.' : 'Order cancelled successfully.');
    }

    // Why a verified payment stops a cancel, in the words of whoever pressed it.
    protected function verifiedRefusal(bool $byCustomer): string
    {
        return $byCustomer
            ? 'Your payment was already verified, so only the staff can cancel this order.'
            : 'Undo the payment verification before cancelling this order.';
    }

    // A customer fixes a payment staff rejected, by sending a new proof (and
    // optionally a new reference number) for the same method. The order keeps its
    // place and its reserved plates; the payment goes back to pending so staff
    // check it again.
    public function resubmitProof(Request $request, $id)
    {
        $orderId = (int) $id;

        if (! $this->isMyOrder($orderId)) {
            return $this->errorResponse('Order not found.', 404);
        }

        $validated = $request->validate([
            'proof_of_payment' => ['required', 'file', 'image', 'mimes:jpeg,png,jpg,gif,webp', 'max:2048'],
            'reference_number' => ['nullable', 'string', 'max:255'],
        ], [
            'proof_of_payment.required' => 'Upload the new proof of payment.',
            'proof_of_payment.image' => 'The proof of payment has to be an image.',
            'proof_of_payment.max' => 'The proof of payment may not be larger than 2 MB.',
        ]);

        $payment = Payment::ofOrder($orderId);

        if ($payment && PaymentMethod::isCashOnPickup($payment)) {
            return $this->errorResponse('Cash on Pick up is paid at the counter, so there is no proof to send.', 422);
        }

        $proof = $request->file('proof_of_payment')->store('payments', 'public');

        // Leaving the reference box out keeps the old one.
        $reference = $request->has('reference_number') ? ($validated['reference_number'] ?? null) : ($payment->reference_number ?? null);

        $old = null;
        $refused = $this->reopenPayment($orderId, (int) ($payment->payment_method_id ?? 0), $reference, $proof, $old);

        if ($refused) {
            $this->discardProof($proof);

            return $this->errorResponse($refused, 422);
        }

        // The replaced picture belongs to no payment any more.
        $this->discardProof($old);

        OrderNotifier::paymentResent($orderId, cash: false);

        return $this->successResponse('Your new proof was sent. Staff will check your payment again.');
    }

    // A customer whose discount staff REJECTED sends a new ID for the same order. The discount (the
    // percent the order was placed with, kept on the order) is applied again and waits for staff like a
    // new one; the old ID is deleted. Rules:
    //  - only the order's own customer (anyone else's order answers 404), on a still pending order whose
    //    discount is `rejected`, and while System Configuration still offers discounts on orders;
    //  - refused once the payment was verified (it was verified at the full price: ask staff);
    //  - the total goes back to the discounted amount and the payment's amount follows. A bank / e-wallet
    //    payment still waiting was for the full price, so it is sent back like a rejected one (a new
    //    proof for the new amount, or cash); cash just owes the smaller amount.
    // The order row is locked and everything judged again inside, so a double tap, a Cancel or a staff
    // Verify that lands at the same moment is seen.
    public function resubmitDiscountProof(Request $request, $id)
    {
        $orderId = (int) $id;

        if (! $this->isMyOrder($orderId)) {
            return $this->errorResponse('Order not found.', 404);
        }

        // Read on every request: switching discounts off stops the very next try.
        if (! Setting::discountsFor('orders')) {
            return $this->errorResponse('Discounts are not offered right now.', 422);
        }

        $request->validate([
            'discount_proof' => ['required', 'file', 'image', 'mimes:jpeg,png,jpg,webp', 'max:2048'],
        ], [
            'discount_proof.required' => 'Upload the new ID for the discount.',
        ] + OrderDiscount::messages());

        $newProof = $request->file('discount_proof')->store('discount-proofs', 'local');

        $outcome = DB::transaction(function () use ($orderId, $newProof) {
            if (Order::lockedStatus($orderId) !== 'pending') {
                return 'Only an order that is still pending can have its discount sent again.';
            }

            $locked = Order::lockedDiscount($orderId);

            if (! $locked || $locked->discount_status !== 'rejected') {
                return 'Only a rejected discount can be sent again.';
            }

            $payment = Payment::ofOrder($orderId);

            if ($payment && $payment->payment_status === 'verified') {
                return 'Your payment was already verified at the full price, so the discount cannot be applied any more. Please ask the staff.';
            }

            [$amount, $total] = Discount::amounts((float) ($locked->subtotal_amount ?? $locked->total_amount), (float) $locked->discount_percent);

            Order::reopenDiscount($orderId, $newProof, $amount, $total);
            Payment::setAmount($orderId, $total);

            $sentBack = false;

            if ($payment && ! PaymentMethod::isCashOnPickup($payment) && $payment->payment_status === 'pending') {
                Payment::setStatus($orderId, 'rejected', null,
                    'You sent your ID again, so the total is now ' . '₱' . number_format($total, 2) . '. Send a new proof for that amount, or pay with cash on pick up.');
                Order::updatePaymentStatus($orderId, 'rejected');
                $sentBack = true;
            }

            return ['old_proof' => $locked->discount_proof, 'payment_sent_back' => $sentBack];
        });

        if (is_string($outcome)) {
            OrderDiscount::discardProof($newProof);

            return $this->errorResponse($outcome, 422);
        }

        // The replaced picture belongs to no discount any more.
        OrderDiscount::discardProof($outcome['old_proof']);

        OrderNotifier::discountResent($orderId);

        return $this->successResponse($outcome['payment_sent_back']
            ? 'Your new ID was sent. Staff will check it. Your payment was for the full price, so send a new proof for the new total.'
            : 'Your new ID was sent. Staff will check it.');
    }

    // The other way out of a rejected payment: pay with cash when picking the
    // order up. Cash on Pick up has no proof; it is verified when the order is
    // completed.
    public function switchToCash($id)
    {
        $orderId = (int) $id;

        if (! $this->isMyOrder($orderId)) {
            return $this->errorResponse('Order not found.', 404);
        }

        $cash = PaymentMethod::cashOption();

        if (! $cash) {
            return $this->errorResponse('Cash on Pick up is not available right now.', 422);
        }

        $payment = Payment::ofOrder($orderId);

        if ($payment && PaymentMethod::isCashOnPickup($payment)) {
            return $this->errorResponse('This order is already paid with Cash on Pick up.', 422);
        }

        $old = null;
        $refused = $this->reopenPayment($orderId, (int) $cash->method_id, null, null, $old);

        if ($refused) {
            return $this->errorResponse($refused, 422);
        }

        // The rejected screenshot is not needed for a cash order.
        $this->discardProof($old);

        OrderNotifier::paymentResent($orderId, cash: true);

        return $this->successResponse('Your order will be paid with cash on pickup.');
    }

    // Is this order the signed-in customer's own? Anyone else's order answers
    // "not found", so ids cannot be probed.
    protected function isMyOrder(int $orderId): bool
    {
        $order = Order::findById($orderId);

        return $order !== null && (int) $order->user_id === (int) auth()->id();
    }

    // Put a rejected payment back to pending with the new method / reference /
    // proof, or return why it cannot be. The order row is locked and everything
    // is judged again inside, so a Cancel or a staff Undo that lands at the same
    // moment is seen, and a double tap changes things once. $oldProof receives the
    // picture that was replaced.
    protected function reopenPayment(int $orderId, int $methodId, ?string $reference, ?string $proof, ?string &$oldProof): ?string
    {
        return DB::transaction(function () use ($orderId, $methodId, $reference, $proof, &$oldProof) {
            if (Order::lockedStatus($orderId) !== 'pending') {
                return 'Only an order that is still pending can have its payment sent again.';
            }

            $payment = Payment::ofOrder($orderId);

            if (! $payment || $payment->payment_status !== 'rejected') {
                return 'Only a rejected payment can be sent again.';
            }

            $oldProof = $payment->proof_of_payment;

            Payment::resubmit($orderId, $methodId, $reference, $proof);
            Order::updatePaymentStatus($orderId, 'pending');

            return null;
        });
    }

    // The menu: the dishes of the running sessions (meal and snack cart, one of each at most)
    // and what is left of each.
    public function index()
    {
        $meal = ReadyToEatMealSession::live();
        $snack = ReadyToEatMealSession::live(ReadyToEatMealSession::SNACK_CART);
        $dishes = $this->offeredBy(array_filter([$meal, $snack]));

        // With both open the same dish can be on twice: the snack one carries a badge wherever it shows.
        if ($meal && $snack) {
            foreach ($dishes->where('session_type', ReadyToEatMealSession::SNACK_CART) as $dish) {
                $dish->session_tag = ReadyToEatMealSession::KINDS[$dish->session_type]['name'];
            }
        }

        return view('menu.index', [
            // Whichever is running, the meal session first.
            'session' => $meal ?? $snack,
            'meal' => $meal,
            'snack' => $snack,
            'snackCartLocation' => $snack ? Setting::snackCartLocation() : '',
            // A dish that is turned off, or left the session, is not offered.
            // One with no stock left stays, so the menu shows it as sold out.
            'dishes' => $dishes,
            // Whether a plate can be ordered without rice, the deduction, and which dishes (see AlaCarte).
            'alaCarte' => AlaCarte::state('orders', $dishes, 'ready_to_eat_meal_session_dish_id'),
            // Checkout offers two ways to pay: cash on pickup (one method, paid
            // when the order is collected) and bank / e-wallet (the list below).
            'cash' => PaymentMethod::cashOption(),
            'methods' => PaymentMethod::bankOptions(),
            // Empty while discounts are off for regular orders: the checkout then draws no picker.
            'discounts' => $this->offeredDiscounts(),
        ]);
    }

    // What these sessions sell, each dish tagged with its session. A snack cart plate never comes
    // without rice (ala carte is for meals).
    protected function offeredBy(iterable $sessions): Collection
    {
        return collect($sessions)->flatMap(fn (object $session) => ReadyToEatMealSessionDish::offeredForSession((int) $session->ready_to_eat_meal_session_id)
            ->each(function (object $dish) use ($session) {
                $dish->ready_to_eat_meal_session_id = (int) $session->ready_to_eat_meal_session_id;
                $dish->session_type = $session->session_type;

                if ($session->session_type === ReadyToEatMealSession::SNACK_CART) {
                    $dish->includes_rice = false;
                }
            }))->values();
    }

    // Stock or prices of several sessions, keyed by ready_to_eat_meal_session_dish_id (unique across them).
    protected function perSession(Collection $sessions, callable $read): array
    {
        return $sessions->reduce(fn (array $all, object $session) => $all + $read((int) $session->ready_to_eat_meal_session_id), []);
    }

    // The live stock of the running sessions, polled by the menu every few
    // seconds so the cards follow what other customers order (and what staff
    // cancel). Only numbers travel; `live` turns false once every session closes.
    public function stock(Request $request)
    {
        $live = collect(array_keys(self::SESSION_FIELDS))
            ->map(fn (string $field) => (int) $request->query($field))
            ->filter(fn (int $id) => $id > 0)
            ->map(fn (int $id) => ReadyToEatMealSession::findById($id))
            ->filter(fn (?object $session) => $session !== null && $session->status === 'live')
            ->values();

        return response()
            ->json([
                'status' => 'success',
                'live' => $live->isNotEmpty(),
                'stock' => $this->perSession($live, [ReadyToEatMealSessionDish::class, 'stockOfSession']),
                // Prices too: an admin may change one while customers browse.
                'prices' => $this->perSession($live, [ReadyToEatMealSessionDish::class, 'pricesOfSession']),
                // The rice deduction and the switch too (cached settings: no query). Which dishes
                // can go without rice only comes with a refused order, to keep this poll cheap.
                'ala_carte' => AlaCarte::settings('orders'),
            ])
            // A cached answer would show yesterday's plates.
            ->header('Cache-Control', 'no-store');
    }

    // Place an order on the running session. The lines arrive as
    // items[ready_to_eat_meal_session_dish_id] = quantity, and the payment method is picked at
    // checkout. Stock is taken in the same request, so the menu cannot oversell.
    //
    // Many customers press Place Order at the same moment, so this method only
    // guards the door; placeOrder() does the work:
    //  - one order at a time per customer (a lock), so a double tap or a second
    //    tab cannot create two orders;
    //  - the idempotency key the menu sends: if the answer got lost on a bad
    //    connection and the customer taps again, they get the same receipt back
    //    instead of a second order and a second charge.
    public function store(Request $request)
    {
        $validated = $this->validateOrder($request);
        $userId = (int) auth()->id();

        $lock = Cache::lock('place-order:' . $userId, 30);

        if (! $lock->get()) {
            return $this->errorResponse('Your order is already being placed. Please wait a moment.', 409);
        }

        try {
            $key = $validated['idempotency_key'] ?? null;
            $cacheKey = 'order-receipt:' . $userId . ':' . $key;

            if ($key && ($receipt = Cache::get($cacheKey))) {
                return response()->json($receipt);
            }

            $response = $this->placeOrder($request, $validated);

            if ($key && $response->getStatusCode() === 200) {
                Cache::put($cacheKey, $response->getData(true), now()->addMinutes(10));
            }

            return $response;
        } finally {
            $lock->release();
        }
    }

    // The work of store(): check the menu, then reserve stock and write the
    // order(s) in one transaction.
    protected function placeOrder(Request $request, array $validated)
    {
        $posted = collect();

        foreach (self::SESSION_FIELDS as $field => $type) {
            if (empty($validated[$field])) {
                continue;
            }

            $session = ReadyToEatMealSession::findById($validated[$field]);

            if (! $session) {
                return $this->errorResponse(ReadyToEatMealSession::KINDS[$type]['label'] . ' not found.', 404);
            }

            $posted->push($session);
        }

        // A session that closed meanwhile drops out; its dishes are then "no longer on the menu".
        $live = $posted->where('status', 'live')->values();

        if ($live->isEmpty()) {
            return $this->errorResponse('This ' . ReadyToEatMealSession::KINDS[$posted->first()->session_type]['label'] . ' is not running.', 422);
        }

        // What the menu offered when the page was loaded. The stock is only a
        // heads up here: the reservation below is what actually holds it.
        $offered = $this->offeredBy($live)->keyBy('ready_to_eat_meal_session_dish_id');

        // The prices the customer saw (and, for a bank or e-wallet order, paid).
        // The order is charged at the price of NOW, so when an admin changed a
        // price in between, refuse and show the new one instead of saving an
        // order whose total differs from the payment. Checked before the stock so
        // the customer reviews the cart once. A client that sends no prices is not
        // checked.
        $changed = [];

        foreach ($validated['items'] as $sessionDishId => $quantity) {
            $dish = $offered->get((int) $sessionDishId);
            $expected = $validated['expected_prices'][$sessionDishId] ?? null;

            if ($dish && $expected !== null && round((float) $expected, 2) !== round((float) $dish->price, 2)) {
                $changed[] = $dish->dish_name . ' is now ₱' . number_format((float) $dish->price, 2)
                    . ' (was ₱' . number_format((float) $expected, 2) . ')';
            }
        }

        if ($changed) {
            return $this->stockShortResponse($live, 'The price changed: ' . implode(', ', $changed) . '.');
        }

        // How many plates of each dish the customer wants WITHOUT rice (ala carte). The server judges
        // it from the settings and the dish flags found now, and prices it itself: the rice price the
        // cart showed must still be the one in System Configuration, like a dish price.
        try {
            $withoutRice = AlaCarte::judge('orders', $validated, $offered);
        } catch (AlaCarteRefusedException $refused) {
            return $this->stockShortResponse($live, $refused->getMessage());
        }

        $rice = Setting::ricePrice();

        $lines = [];
        $total = 0.0;

        foreach ($validated['items'] as $sessionDishId => $quantity) {
            $dish = $offered->get((int) $sessionDishId);

            if (! $dish) {
                return $this->errorResponse('One of the dishes is no longer on the menu.', 422);
            }

            // Saved before a price was required.
            if ((float) $dish->price <= 0) {
                return $this->stockShortResponse($live, $dish->dish_name . ' has no price yet, so it cannot be ordered. Please remove it from your cart.');
            }

            if ($dish->available_stock < 1) {
                return $this->stockShortResponse($live, $dish->dish_name . ' is sold out.');
            }

            if ($quantity > $dish->available_stock) {
                return $this->stockShortResponse($live, 'Only ' . $dish->available_stock . ' left of ' . $dish->dish_name . '.');
            }

            // One line per kind of plate: with rice at the dish's price, without at the price less the
            // rice. Cents, not floats: 3 x 0.10 must be 0.30 and not 0.30000000000000004.
            foreach (AlaCarte::lines((float) $dish->price, (int) $quantity, $withoutRice[(int) $sessionDishId] ?? 0, $rice) as $split) {
                $lines[] = [
                    'ready_to_eat_meal_session_dish_id' => (int) $dish->ready_to_eat_meal_session_dish_id,
                    'ready_to_eat_meal_session_id' => $dish->ready_to_eat_meal_session_id,
                    'name' => $dish->dish_name,
                ] + $split;

                $total = round($total + $split['sub_total'], 2);
            }
        }

        // The discount the customer picked (System Configuration decides whether any is offered).
        // The server does the math from the percent it finds NOW: the client's numbers are never
        // trusted, and a percent that moved since the cart was drawn is refused like a price is.
        $subtotal = $total;

        try {
            $resolved = OrderDiscount::resolve('orders', $validated, $request, $subtotal);
        } catch (DiscountRefusedException $refused) {
            return $this->stockShortResponse($live, $refused->getMessage());
        }

        $discount = $resolved['discount'];
        $discountFields = $resolved['fields'];
        $total = $resolved['total'];

        // The proof of payment a bank or e-wallet customer uploaded. Cash on
        // pickup sends none, and nothing is stored for it.
        $proof = $request->file('proof_of_payment')?->store('payments', 'public');

        // The ID for the discount goes to the PRIVATE disk (never the public one): it is only
        // served back through the guarded route of OrderDiscountController.
        $discountProof = OrderDiscount::storeProof($request, $discount);

        $parts = $this->splitBySession($live, $lines, $discountFields);

        // Each order owns its own copy of the pictures: replacing or deleting one order's proof
        // must not take the other order's with it.
        foreach ($parts as $i => &$part) {
            $part['proof'] = $i === 0 ? $proof : $this->copyOf($proof, 'public');

            if ($discountProof) {
                $part['discount']['discount_proof'] = $i === 0 ? $discountProof : $this->copyOf($discountProof, 'local');
            }
        }
        unset($part);

        $discard = function () use (&$parts) {
            foreach ($parts as $part) {
                $this->discardProof($part['proof']);
                OrderDiscount::discardProof($part['discount']['discount_proof'] ?? null);
            }
        };

        try {
            $this->writeOrders($validated, $parts);
        } catch (StockRanOutException $exception) {
            $discard();

            return $this->stockShortResponse($live, $exception->getMessage());
        } catch (Throwable $exception) {
            // Nothing was written, so the uploaded pictures would stay forever.
            $discard();

            throw $exception;
        }

        foreach ($parts as $part) {
            // Tell the customer (and the watchers). A queued job does the work and it can
            // never fail the order: see OrderNotifier.
            OrderNotifier::placed($part['order_id']);
            // A dish ordered both with and without rice has two lines: tell about it once.
            OrderNotifier::soldOut(array_values(array_unique(array_column($part['lines'], 'ready_to_eat_meal_session_dish_id'))), $part['session_id']);
        }

        $numbers = array_column($parts, 'number');

        return response()->json([
            'status' => 'success',
            'message' => (count($numbers) > 1 ? 'Orders ' : 'Order ') . implode(' and ', $numbers) . ' placed successfully.',
            'order_number' => implode(' & ', $numbers),
            'total_amount' => $total,
            // What the receipt shows when a discount was used.
            'subtotal_amount' => $subtotal,
            'discount_name' => $discountFields['discount_name'] ?? null,
            'discount_amount' => $discountFields['discount_amount'] ?? 0,
            'discount_status' => $discountFields['discount_status'] ?? 'none',
            // The menu moves its stock numbers on with this, so the cards show
            // what is left after the order.
            'stock' => $this->perSession($live, [ReadyToEatMealSessionDish::class, 'stockOfSession']),
        ]);
    }

    // One order per session the cart touches. A discount was worked out on the whole cart; each
    // order gets its share and the last takes the rest, so the totals add up to what was shown.
    protected function splitBySession(Collection $sessions, array $lines, array $discountFields): array
    {
        $parts = [];

        foreach ($sessions as $session) {
            $mine = array_values(array_filter($lines, fn (array $line) => $line['ready_to_eat_meal_session_id'] === (int) $session->ready_to_eat_meal_session_id));

            if ($mine) {
                $parts[] = [
                    'session_id' => (int) $session->ready_to_eat_meal_session_id,
                    'type' => $session->session_type,
                    'lines' => $mine,
                ];
            }
        }

        $left = (float) ($discountFields['discount_amount'] ?? 0);

        foreach ($parts as $i => &$part) {
            $subtotal = round(array_sum(array_column($part['lines'], 'sub_total')), 2);
            $part['discount'] = $discountFields;
            $part['total'] = $subtotal;

            if ($discountFields) {
                $amount = $i === count($parts) - 1 ? $left : min($left, Discount::amounts($subtotal, (float) $discountFields['discount_percent'])[0]);
                $left = round($left - $amount, 2);
                $part['discount'] = ['subtotal_amount' => $subtotal, 'discount_amount' => $amount] + $discountFields;
                $part['total'] = round($subtotal - $amount, 2);
            }
        }
        unset($part);

        return $parts;
    }

    // A second copy of an uploaded picture (null when there is none).
    protected function copyOf(?string $path, string $disk): ?string
    {
        if (! $path) {
            return null;
        }

        $copy = dirname($path) . '/' . Str::random(40) . '.' . pathinfo($path, PATHINFO_EXTENSION);
        Storage::disk($disk)->copy($path, $copy);

        return $copy;
    }

    // Reserve the stock and write every order, its lines and its payment in one
    // transaction: all or nothing, across both sessions. Each part receives its order_id and number.
    protected function writeOrders(array $validated, array &$parts): void
    {
        // Always reserve in the same order (lowest id first). Two customers who
        // order the same dishes in a different order would otherwise lock the
        // rows crosswise and MySQL kills one of them with a deadlock.
        $reserve = array_merge(...array_column($parts, 'lines'));
        usort($reserve, fn (array $a, array $b) => $a['ready_to_eat_meal_session_dish_id'] <=> $b['ready_to_eat_meal_session_dish_id']);

        $group = count($parts) > 1 ? (string) Str::uuid() : null;

        // Order numbers are "last one + 1", so two orders placed in the same
        // instant can pick the same number and the unique index refuses the
        // second. That is not an error for the customer: try again with the next
        // number (the whole transaction restarts, so the stock is taken once).
        for ($attempt = 1; ; $attempt++) {
            try {
                // The second argument retries the transaction when MySQL picks it
                // as the victim of a deadlock.
                DB::transaction(function () use ($validated, &$parts, $reserve, $group) {
                    foreach ($reserve as $line) {
                        // The stock is re-checked inside the statement, so two orders
                        // cannot take the last plate at the same time.
                        if (! ReadyToEatMealSessionDish::reserve($line['ready_to_eat_meal_session_dish_id'], $line['quantity'])) {
                            throw new StockRanOutException($line['name'] . ' ran out while you were checking out.');
                        }
                    }

                    foreach ($parts as &$part) {
                        // Read inside the transaction, as close to the insert as possible.
                        $part['number'] = Order::nextOrderNumber();

                        $part['order_id'] = Order::createOrder($part['discount'] + [
                            'ready_to_eat_meal_session_id' => $part['session_id'],
                            'user_id' => auth()->id(),
                            'order_number' => $part['number'],
                            'order_date' => now(),
                            'total_amount' => $part['total'],
                            'order_status' => 'pending',
                            'payment_status' => 'pending',
                            'is_active' => true,
                            // A snack cart order is ready from the start: the customer collects it any time.
                            'ready_at' => $part['type'] === ReadyToEatMealSession::SNACK_CART ? now() : null,
                            'checkout_group' => $group,
                        ]);

                        OrderItem::createItems($part['order_id'], $part['lines']);

                        // The payment row is written with the order, so it is always
                        // there to be verified. Cash on pickup sends nothing else; a
                        // bank or e-wallet pays carries the reference and the proof the
                        // customer uploaded.
                        Payment::createForOrder(
                            $part['order_id'],
                            (int) $validated['payment_method_id'],
                            $part['total'],
                            $validated['reference_number'] ?? null,
                            $part['proof']
                        );
                    }
                    unset($part);
                }, 3);

                return;
            } catch (UniqueConstraintViolationException $exception) {
                if ($attempt >= 5) {
                    throw $exception;
                }
            }
        }
    }

    // A 422 for "not enough of a dish" (or "the price changed") that also carries
    // the stock and the prices as they are right now. The menu applies them on
    // the spot, so the customer sees the real numbers and fixes the cart instead
    // of retrying into the same refusal.
    protected function stockShortResponse(Collection $sessions, string $message)
    {
        return response()->json([
            'status' => 'error',
            'message' => $message . ' Please review your cart.',
            'stock' => $this->perSession($sessions, [ReadyToEatMealSessionDish::class, 'stockOfSession']),
            'prices' => $this->perSession($sessions, [ReadyToEatMealSessionDish::class, 'pricesOfSession']),
            // The discounts on offer now: the menu drops the one that went away and takes the new percent.
            'discounts' => $this->offeredDiscounts(),
            // Ala carte as it is now: the menu takes the new rice price and drops "no rice" from a dish
            // that can no longer go without it.
            'ala_carte' => $this->alaCarteState($sessions),
        ], 422);
    }

    // AlaCarte::state() for the sessions' menu; the menu is only read while the choice is on.
    protected function alaCarteState(Collection $sessions): array
    {
        $settings = AlaCarte::settings('orders');

        if (! $settings['enabled']) {
            return $settings + ['dishes' => []];
        }

        return AlaCarte::state('orders', $this->offeredBy($sessions), 'ready_to_eat_meal_session_dish_id');
    }

    // The discounts a customer can pick on the menu right now (none while System Configuration has them off).
    protected function offeredDiscounts(): array
    {
        return OrderDiscount::offered('orders');
    }

    // Remove an uploaded proof when its order was not written.
    protected function discardProof(?string $path): void
    {
        // Fixture / absolute URLs are not files of ours.
        if ($path && ! str_starts_with($path, 'http')) {
            Storage::disk('public')->delete($path);
        }
    }

    // Rules and normalisation for placing an order.
    protected function validateOrder(Request $request): array
    {
        $items = [];

        foreach ((array) $request->input('items', []) as $sessionDishId => $quantity) {
            if (is_numeric($sessionDishId) && (int) $quantity > 0) {
                $items[(int) $sessionDishId] = (int) $quantity;
            }
        }

        $request->merge([
            'ready_to_eat_meal_session_id' => (int) $request->input('ready_to_eat_meal_session_id') ?: null,
            'snack_cart_session_id' => (int) $request->input('snack_cart_session_id') ?: null,
            'items' => $items,
            'ala_carte' => AlaCarte::clean($request->input('ala_carte')),
        ]);

        // Cash on pickup is paid at the counter, so it sends no proof. Any other
        // method (bank, e-wallet, ...) is paid first and must prove it.
        $method = PaymentMethod::activeOptions()
            ->firstWhere('method_id', (int) $request->input('payment_method_id'));
        $proofRule = $method && PaymentMethod::isCashOnPickup($method) ? 'nullable' : 'required';

        return $request->validate([
            // At least one of the two sessions; a mixed cart sends both.
            'ready_to_eat_meal_session_id' => ['required_without:snack_cart_session_id', 'nullable', 'integer'],
            'snack_cart_session_id' => ['nullable', 'integer'],
            // Only a method that is active and not deleted right now: the old
            // `exists` rule also accepted a method an admin had just turned off.
            'payment_method_id' => ['required', 'integer', Rule::in(PaymentMethod::activeOptions()->pluck('method_id')->map(fn ($id) => (int) $id)->all())],
            // Sent by the menu once per checkout; see store().
            'idempotency_key' => ['nullable', 'string', 'max:64'],
            // expected_prices[ready_to_eat_meal_session_dish_id]: the unit price the cart showed.
            'expected_prices' => ['nullable', 'array'],
            'expected_prices.*' => ['numeric', 'min:0'],
            // The discount the customer picked, the percent the cart showed, and the ID. Whether the
            // discount may be used (on, in its dates, needs proof) is judged in placeOrder().
            ...OrderDiscount::rules(),
            // How many plates are WITHOUT rice, and the rice price the cart showed (judged in placeOrder()).
            ...AlaCarte::rules(),
            'reference_number' => ['nullable', 'string', 'max:255'],
            // The screenshot a bank or e-wallet customer sends as proof. It is
            // required for every method but cash on pickup; the payment stays
            // pending until someone verifies it.
            'proof_of_payment' => [$proofRule, 'file', 'image', 'mimes:jpeg,png,jpg,gif,webp', 'max:2048'],
            'items' => ['required', 'array', 'min:1'],
            'items.*' => ['integer', 'min:1'],
        ], [
            'items.required' => 'Add at least one dish to the cart.',
            'items.min' => 'Add at least one dish to the cart.',
            'payment_method_id.required' => 'Choose a payment method.',
            'payment_method_id.in' => 'That payment method is not available any more. Choose another one.',
            'proof_of_payment.required' => 'Upload the proof of payment for this payment method.',
            'proof_of_payment.image' => 'The proof of payment has to be an image.',
            'proof_of_payment.max' => 'The proof of payment may not be larger than 2 MB.',
        ] + OrderDiscount::messages());
    }
}
