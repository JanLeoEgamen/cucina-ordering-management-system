@php
    $date = $session ? \Illuminate\Support\Carbon::parse($session->order_date)->format('M j, Y') : '';
    $typeChip = 'inline-flex items-center rounded-md border border-gray-200 px-2 py-0.5 text-xs font-medium text-gray-600 dark:border-gray-600 dark:text-gray-300';

    // The +/- buttons on a card. There is no Add to Cart button: the card's
    // quantity starts at 0 and IS the dish's quantity in the cart.
    $stepButtonClass = 'flex h-11 w-11 items-center justify-center rounded-full border border-gray-200 bg-white text-gray-700 transition hover:bg-gray-100 dark:border-gray-600 dark:bg-gray-800 disabled:cursor-not-allowed disabled:opacity-40 dark:text-gray-200 dark:hover:bg-gray-700';
    // The + is the one solid button on a card (ink; light gray in dark mode): the eye goes straight to it.
    $plusButtonClass = 'flex h-11 w-11 items-center justify-center rounded-full border border-accent bg-accent text-accent-on shadow-sm transition hover:bg-accent-hover focus:outline-none focus:ring-4 focus:ring-gray-300 disabled:cursor-not-allowed disabled:opacity-40 dark:focus:ring-gray-600';

    // The two ways to pay, as the checkout offers them. Cash on pickup is paid
    // when the order is collected; a bank or e-wallet pays is sent first and
    // proved with a reference number and a screenshot.
    $payTile = 'flex w-full items-start gap-3 rounded-2xl border p-4 text-left transition focus:outline-none focus:ring-4 focus:ring-indigo-200 dark:focus:ring-indigo-900';
    $payTileIdle = 'border-gray-200 bg-white hover:border-indigo-300 hover:bg-indigo-50/40 dark:border-gray-600 dark:bg-gray-700/40 dark:hover:border-indigo-500 dark:hover:bg-indigo-900/20';
@endphp

<x-app-layout>
    <x-slot name="header">
        {{-- Title and the one action share a row; what is open sits under them. --}}
        <div class="flex items-center justify-between gap-3">
            <div class="min-w-0">
                <div class="flex items-center gap-2">
                    <h2 class="text-xl font-semibold text-gray-900 dark:text-white">{{ __('Menu') }}</h2>
                    <x-module-guide />
                </div>

                @if ($session)
                    <p class="mt-0.5 flex flex-wrap items-center gap-x-2 text-sm text-gray-500 dark:text-gray-400">
                        <span>{{ $date }}</span>
                        <span aria-hidden="true">·</span>
                        {{-- menu.js keeps the dot in step with the stock refresh: pulsing = connected, gray = the last refresh failed. --}}
                        <span id="stock-live" role="status" data-state="live" class="group inline-flex items-center gap-1.5" title="{{ __('Stock updates by itself every few seconds') }}">
                            <span class="h-2 w-2 rounded-full bg-green-500 motion-safe:animate-pulse group-data-[state=offline]:bg-gray-400 group-data-[state=offline]:animate-none" aria-hidden="true"></span>
                            <span data-live-label>{{ __('Live stock') }}</span>
                        </span>
                    </p>
                @else
                    <p class="mt-0.5 text-sm text-gray-500 dark:text-gray-400">{{ __('No Ready-To-Eat Meal Session is running right now.') }}</p>
                @endif
            </div>

            {{-- Behind the same permission the page checks. --}}
            @can('view my orders')
                <a href="{{ route('my-orders.index') }}"
                   class="header-pill header-pill-quiet">
                    <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M9 5H7a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V7a2 2 0 0 0-2-2h-2M9 5a2 2 0 0 0 2 2h2a2 2 0 0 0 2-2M9 5a2 2 0 0 1 2-2h2a2 2 0 0 1 2 2" />
                    </svg>
                    {{ __('My Orders') }}
                </a>
            @endcan
        </div>

        @if ($session)
            {{-- One quiet line per running session, no boxes: the dishes are what the page is about. The icons match the cards' tags. --}}
            <ul class="mt-2 flex flex-col gap-1 text-sm text-gray-500 sm:flex-row sm:flex-wrap sm:gap-x-6 dark:text-gray-400">
                @foreach (array_filter([
                    $meal ? [$meal, __('Ready-To-Eat'), '', 'M3 18h18M5 18a7 7 0 0 1 14 0M12 11V8m-1.5 0h3'] : null,
                    $snack ? [$snack, __('Snack Cart'), $snackCartLocation !== '' ? __('Collect any time at :location', ['location' => $snackCartLocation]) : __('Collect any time at the cart'), 'M3 3h2l2.4 11.2a2 2 0 0 0 2 1.6h7.7a2 2 0 0 0 2-1.5L21 7H6M10 20h.01M17 20h.01'] : null,
                ]) as [$open, $kind, $note, $icon])
                    <li class="flex items-start gap-2">
                        <svg class="mt-0.5 h-4 w-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="{{ $icon }}" /></svg>
                        <span>
                            <span class="font-medium text-gray-900 dark:text-white">{{ $kind }}</span>
                            <span class="tabular-nums">{{ substr($open->start_time, 0, 5) }} – {{ substr($open->end_time, 0, 5) }}</span>
                            @if ($note !== '')
                                · {{ $note }}
                            @endif
                        </span>
                    </li>
                @endforeach
            </ul>
        @endif
    </x-slot>

    {{--
        The page wiring: resources/js/pages/menu.js reads these `data-*`
        attributes, so no URL, copy or choice is hard coded in the script.
        `data-session-id` is empty when nothing is running, `data-methods` is the
        bank / e-wallet list and `data-cash` the pay-on-pickup method.
    --}}
    <div id="menu-root"
         class="container mx-auto max-w-7xl px-4 py-6 sm:px-6 lg:px-8"
         data-session-id="{{ $meal->ready_to_eat_meal_session_id ?? '' }}"
         data-snack-session-id="{{ $snack->ready_to_eat_meal_session_id ?? '' }}"
         data-order-url="{{ route('orders.store') }}"
         data-snack-pickup="{{ $snackCartLocation !== '' ? __('Collect your Snack Cart items any time at :location.', ['location' => $snackCartLocation]) : __('Collect your Snack Cart items any time at the cart.') }}"
         data-stock-url="{{ route('menu.stock') }}"
         data-live-label="{{ __('Live stock') }}"
         data-offline-label="{{ __('Reconnecting…') }}"
         data-stock-reduced="{{ __(':dish: only :left left, so your cart was adjusted.') }}"
         data-stock-gone="{{ __(':dish just sold out and was taken out of your cart.') }}"
         data-session-ended="{{ __('This Ready-To-Eat Meal Session has ended, so orders can no longer be placed.') }}"
         data-price-changed="{{ __(':dish is now :price (was :old). Check your cart.') }}"
         data-methods='@json($methods)'
         data-cash='@json($cash)'
         data-discounts="{{ json_encode($discounts) }}"
         data-discount-label="{{ __('Discount') }}"
         data-subtotal-label="{{ __('Subtotal') }}"
         data-discount-proof-required="{{ __('Upload your ID to use this discount.') }}"
         data-discount-gone="{{ __('That discount is not available any more, so it was taken off your order.') }}"
         data-discount-changed="{{ __(':discount is now :percent% off. Check your total.') }}"
         data-discount-check-note="{{ __('Staff will check your ID before the discount is final. Your payment can only be verified after that. If it is not approved, you pay the full price.') }}"
         data-discount-now-note="{{ __('This discount is applied right away.') }}"
         data-discount-waiting-label="{{ __('Your discount is waiting for staff to check your ID.') }}"
         data-discount-none-title="{{ __('No discount') }}"
         data-discount-none-note="{{ __('Pay the full price.') }}"
         data-discount-off-label="{{ __('off') }}"
         data-discount-needs-id="{{ __('ID needed') }}"
         data-discount-no-id="{{ __('No ID needed') }}"
         data-discount-saving-label="{{ __('You save') }}"
         data-discount-new-total-label="{{ __('New total') }}"
         data-discount-id-attached="{{ __('ID attached') }}"
         data-dishes='@json($dishes)'
         data-ala-carte='@json($alaCarte)'
         data-rice-label="{{ __('Without rice') }}"
         data-rice-none-label="{{ __('no rice') }}"
         data-rice-less-label="{{ __('One less without rice') }}"
         data-rice-more-label="{{ __('One more without rice') }}"
         data-rice-gone="{{ __(':dish can no longer be ordered without rice. It was put back with rice.') }}"
         data-rice-changed="{{ __('The rice price changed: a plate without rice now takes :price off. Check your total.') }}"
         data-step-progress="{{ __('Step :current of :total') }}"
         data-empty-cart="{{ __('Your cart is empty. Pick a dish from the menu.') }}"
         data-stock-left="{{ __('left') }}"
         data-stock-none="{{ __('Sold out') }}"
         data-kcal-label="{{ __('kcal') }}"
         data-add-label="{{ __('Add to Cart') }}"
         data-in-cart-label="{{ __('Added to cart') }}"
         data-cart-label="{{ __('Cart') }}"
         data-each-label="{{ __('each') }}"
         data-items-label="{{ __('items') }}"
         data-item-label="{{ __('item') }}"
         data-dishes-label="{{ __('dishes') }}"
         data-dish-label="{{ __('dish') }}"
         data-choose-payment="{{ __('Choose a payment method.') }}"
         data-proof-required="{{ __('Upload the proof of payment to continue.') }}"
         data-choose-method="{{ __('Choose a payment method.') }}"
         data-no-options="{{ __('No payment option has been set up yet.') }}"
         data-no-methods="{{ __('There is no payment method to choose from yet.') }}"
         data-send-failed="{{ __('The order could not be sent. Please try again.') }}"
         data-remove-label="{{ __('Remove') }}"
         data-qty-label="{{ __('Quantity') }}"
         data-less-label="{{ __('One less') }}"
         data-more-label="{{ __('One more') }}"
         data-method-label="{{ __('Payment Method') }}"
         data-account-name-label="{{ __('Account Name') }}"
         data-account-number-label="{{ __('Account Number') }}"
         data-reference-label="{{ __('Reference Number') }}"
         data-proof-label="{{ __('Proof of Payment') }}"
         data-lines-label="{{ __('Your Order') }}"
         data-placed-label="{{ __('Order Placed') }}"
         data-verifying-label="{{ __('Your payment is waiting to be verified. Keep your reference number.') }}"
         data-zoom-hint="{{ __('Click to enlarge') }}"
         data-change-label="{{ __('Change') }}"
         data-save-qr-label="{{ __('Save QR') }}"
         data-scan-label="{{ __('Scan the QR code, or send the payment to the account below.') }}"
         data-next-review="{{ __('Proceed to Payment') }}"
         data-next-payment="{{ __('Continue') }}"
         data-next-confirm="{{ __('Place Order') }}"
         data-next-placed="{{ __('Done') }}"
         data-back-menu="{{ __('Back to Menu') }}"
         data-back-step="{{ __('Back') }}"
         data-my-orders-url="{{ auth()->user()->can('view my orders') ? route('my-orders.index') : '' }}"
         data-my-orders-label="{{ __('See my orders') }}"
         data-order-label="{{ __('Order Number') }}">

        @if (! $session)
            {{-- Nothing is running: say so instead of showing an empty menu. --}}
            <div class="rounded-xl border border-gray-200 bg-white p-10 text-center dark:border-gray-700 dark:bg-gray-800">
                <svg class="mx-auto h-10 w-10 text-gray-400 dark:text-gray-500" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.5" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M12 6v6h4.5m4.5 0a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z" />
                </svg>
                <h3 class="mt-3 text-base font-semibold text-gray-900 dark:text-white">{{ __('No Ready-To-Eat Meal Session is running') }}</h3>
                <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ __('The menu opens when a Ready-To-Eat Meal Session starts.') }}</p>
            </div>
        @elseif ($dishes->isEmpty())
            <div class="rounded-xl border border-gray-200 bg-white p-10 text-center dark:border-gray-700 dark:bg-gray-800">
                <h3 class="text-base font-semibold text-gray-900 dark:text-white">{{ __('Nothing on the menu yet') }}</h3>
                <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ __('This Ready-To-Eat Meal Session does not offer any dish.') }}</p>
            </div>
        @else
            @php
                // The dish types this session offers, with how many dishes carry
                // each: that is the kiosk's category rail, and the first filter.
                // Grouped by name, so two type rows that share a name read as one
                // category instead of two identical chips.
                $types = [];
                foreach ($dishes as $dish) {
                    foreach ($dish->dish_types ?? [] as $type) {
                        $types[$type['type_name']] = ($types[$type['type_name']] ?? 0) + 1;
                    }
                }
                ksort($types);

                // What the price and calorie boxes can be narrowed to.
                $prices = array_map(static fn ($dish) => (float) $dish->price, $dishes->all());
                $calories = array_filter(array_map(static fn ($dish) => (int) ($dish->calories ?? 0), $dishes->all()));

                $chip = 'inline-flex shrink-0 items-center gap-2 rounded-full border px-5 py-2.5 text-sm font-medium transition focus:outline-none focus:ring-4 focus:ring-indigo-200 dark:focus:ring-indigo-900';
                $chipOff = $chip . ' border-gray-200 bg-white text-gray-700 hover:border-indigo-400 hover:text-indigo-700 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-200 dark:hover:border-indigo-500';
                $chipOn = $chip . ' border-indigo-600 bg-indigo-600 text-white shadow-sm';
                $field = 'h-12 w-full rounded-xl border border-gray-300 bg-white px-4 text-base text-gray-900 placeholder:text-gray-400 focus:border-indigo-500 focus:outline-none focus:ring-4 focus:ring-indigo-200 dark:border-gray-600 dark:bg-gray-800 dark:text-white dark:placeholder:text-gray-500 dark:focus:ring-indigo-900';
                // The search box is a pill, like the chips under it; the filter boxes keep the squarer field.
                $search = 'h-12 w-full rounded-full border border-gray-200 bg-gray-50 px-4 text-base text-gray-900 placeholder:text-gray-400 focus:border-gray-900 focus:bg-white focus:outline-none focus:ring-4 focus:ring-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white dark:placeholder:text-gray-400 dark:focus:border-gray-300 dark:focus:bg-gray-700 dark:focus:ring-gray-600';
                // Small boxes for the filter popover.
                $mini = 'h-10 w-full rounded-xl border border-gray-200 bg-gray-50 px-3 text-sm text-gray-900 placeholder:text-gray-400 focus:border-gray-900 focus:bg-white focus:outline-none focus:ring-4 focus:ring-gray-200 dark:border-gray-600 dark:bg-gray-700 dark:text-white dark:placeholder:text-gray-400 dark:focus:border-gray-300 dark:focus:ring-gray-600';
                // The buttons inside the bar (Sort, Filter).
                $barButton = 'inline-flex h-10 items-center justify-center gap-1.5 rounded-full px-2.5 text-sm font-medium text-gray-700 transition hover:bg-gray-100 focus:outline-none focus:ring-4 focus:ring-gray-200 aria-expanded:bg-gray-100 sm:h-11 sm:gap-2 sm:px-4 dark:text-gray-200 dark:hover:bg-gray-700 dark:focus:ring-gray-700 dark:aria-expanded:bg-gray-700';
                // A panel that opens under a bar button.
                $panel = 'absolute inset-x-0 top-full z-30 mt-2 hidden animate-pop rounded-2xl border border-gray-200 bg-white p-3 shadow-card-lift sm:inset-x-auto sm:right-0 sm:w-80 dark:border-gray-700 dark:bg-gray-800';
                // The cell around a bar button: a hairline before it, and (from `sm`) the anchor of its panel.
                $cell = 'border-l border-gray-200 pl-0.5 sm:relative sm:pl-1 dark:border-gray-700';
            @endphp

            {{--
                The kiosk bar: search on the left, the price and calorie boxes
                behind the Filters button, and the dish types as categories along
                the bottom. All of it works on the dishes already on the page, so
                narrowing the menu never asks the server for anything — see
                resources/js/pages/menu.js.
            --}}
            <section class="mb-6 animate-fade-up">
                {{-- One rounded bar: search, then Sort and Filter as dropdowns. Everything works
                     on the dishes already on the page (resources/js/pages/menu.js), so nothing
                     here asks the server for anything. --}}
                <div class="relative z-20 flex items-center rounded-full border border-gray-200 bg-white p-1 shadow-card sm:p-1.5 dark:border-gray-700 dark:bg-gray-800">
                    <label class="relative flex min-w-0 flex-1 items-center">
                        <span class="sr-only">{{ __('Search the menu') }}</span>
                        <svg class="pointer-events-none absolute left-3.5 h-5 w-5 text-gray-400 sm:left-4 dark:text-gray-500" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" d="m21 21-5.197-5.197m0 0A7.5 7.5 0 1 0 5.196 5.196a7.5 7.5 0 0 0 10.607 10.607Z" />
                        </svg>
                        <input type="search" id="menu-search" autocomplete="off"
                               class="h-10 w-full min-w-0 rounded-full border-0 bg-transparent pl-11 pr-2 text-base text-gray-900 placeholder:text-gray-400 focus:outline-none focus:ring-0 sm:h-11 sm:pl-12 sm:pr-4 dark:text-white dark:placeholder:text-gray-400"
                               placeholder="{{ __('Search a dish') }}">
                    </label>

                    <div class="flex flex-shrink-0 items-center">
                        {{-- Sort --}}
                        <div class="{{ $cell }}">
                            <button type="button" id="sort-toggle" aria-haspopup="true" aria-expanded="false" aria-controls="sort-panel" class="{{ $barButton }}">
                                <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 7.5 7.5 3m0 0L12 7.5M7.5 3v13.5m13.5 0L16.5 21m0 0L12 16.5m4.5 4.5V7.5" /></svg>
                                <span id="sort-label" class="hidden max-w-[6.5rem] truncate min-[400px]:inline sm:max-w-none">{{ __('Default') }}</span>
                            </button>

                            <div id="sort-panel" data-popover role="menu" aria-label="{{ __('Sort by') }}" class="{{ $panel }}">
                                <p class="px-2 pb-1 text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('Sort by') }}</p>

                                @foreach ([
                                    ['default', __('Default')],
                                    ['price-asc', __('Price: low to high')],
                                    ['price-desc', __('Price: high to low')],
                                    ['name', __('Name: A to Z')],
                                    ['calories', __('Calories: low to high')],
                                    ['stock', __('Most available')],
                                ] as [$sortKey, $sortName])
                                    <button type="button" role="menuitemradio" data-sort="{{ $sortKey }}" aria-checked="{{ $loop->first ? 'true' : 'false' }}"
                                            class="group flex w-full items-center justify-between gap-3 rounded-xl px-3 py-2.5 text-left text-sm text-gray-700 transition hover:bg-gray-50 aria-checked:bg-gray-100 aria-checked:font-semibold aria-checked:text-gray-900 dark:text-gray-200 dark:hover:bg-gray-700 dark:aria-checked:bg-gray-700 dark:aria-checked:text-white">
                                        {{ $sortName }}
                                        <svg class="hidden h-4 w-4 group-aria-checked:block" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m5 13 4 4L19 7" /></svg>
                                    </button>
                                @endforeach
                            </div>
                        </div>

                        {{-- Filter --}}
                        <div class="{{ $cell }}">
                            <button type="button" id="filter-toggle" aria-haspopup="true" aria-expanded="false" aria-controls="filter-panel" class="{{ $barButton }}">
                                <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 6h18M6 12h12M10 18h4" /></svg>
                                {{ __('Filter') }}
                                <span id="filter-count" class="hidden min-w-[1.25rem] rounded-full bg-indigo-600 px-1.5 py-0.5 text-center text-xs font-semibold tabular-nums text-white">0</span>
                            </button>

                            <div id="filter-panel" data-popover aria-label="{{ __('Filter') }}" class="{{ $panel }}">
                                <p class="px-1 pb-1 text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('Show') }}</p>

                                <label class="flex cursor-pointer items-center gap-3 rounded-xl px-2 py-2 transition hover:bg-gray-50 dark:hover:bg-gray-700">
                                    <input type="checkbox" id="filter-in-stock" class="h-5 w-5 rounded-md border-gray-300 text-indigo-600 focus:ring-gray-300 dark:border-gray-500 dark:bg-gray-700">
                                    <span class="text-sm text-gray-800 dark:text-gray-100">{{ __('In stock only') }}</span>
                                </label>

                                <label class="flex cursor-pointer items-center gap-3 rounded-xl px-2 py-2 transition hover:bg-gray-50 dark:hover:bg-gray-700">
                                    <input type="checkbox" id="filter-in-cart" class="h-5 w-5 rounded-md border-gray-300 text-indigo-600 focus:ring-gray-300 dark:border-gray-500 dark:bg-gray-700">
                                    <span class="text-sm text-gray-800 dark:text-gray-100">{{ __('In my cart') }}</span>
                                </label>

                                <p class="mt-3 px-1 pb-1 text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('Price') }}</p>
                                <div class="grid grid-cols-2 gap-2">
                                    <input type="number" id="filter-min-price" min="0" step="0.01" inputmode="decimal" class="{{ $mini }}"
                                           aria-label="{{ __('Price from') }}" placeholder="{{ __('From') }} {{ number_format($prices ? min($prices) : 0, 2) }}">
                                    <input type="number" id="filter-max-price" min="0" step="0.01" inputmode="decimal" class="{{ $mini }}"
                                           aria-label="{{ __('Price to') }}" placeholder="{{ __('To') }} {{ number_format($prices ? max($prices) : 0, 2) }}">
                                </div>

                                <p class="mt-3 px-1 pb-1 text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('Calories') }}</p>
                                <div class="grid grid-cols-2 gap-2">
                                    <input type="number" id="filter-min-calories" min="0" step="1" inputmode="numeric" class="{{ $mini }}"
                                           aria-label="{{ __('Calories from') }}" placeholder="{{ __('From') }} {{ $calories ? min($calories) : 0 }}">
                                    <input type="number" id="filter-max-calories" min="0" step="1" inputmode="numeric" class="{{ $mini }}"
                                           aria-label="{{ __('Calories to') }}" placeholder="{{ __('To') }} {{ $calories ? max($calories) : 0 }}">
                                </div>

                                <div class="mt-3 flex items-center justify-between gap-2 border-t border-gray-100 pt-3 dark:border-gray-700">
                                    <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('Leave a box empty to ignore it.') }}</p>
                                    <button type="button" id="filter-clear"
                                            class="rounded-full border border-gray-200 px-3.5 py-1.5 text-sm font-medium text-indigo-600 transition hover:bg-indigo-50 focus:outline-none focus:ring-4 focus:ring-gray-200 dark:border-gray-600 dark:text-indigo-400 dark:hover:bg-indigo-900/30">
                                        {{ __('Clear filters') }}
                                    </button>
                                </div>
                            </div>
                        </div>

                        {{-- How many dishes are on screen right now. --}}
                        <p id="menu-count" class="hidden shrink-0 px-3 text-xs tabular-nums text-gray-500 lg:block dark:text-gray-400">{{ $dishes->count() }} {{ __('dishes') }}</p>
                    </div>
                </div>
                <div class="mt-4 flex flex-col items-start gap-3 lg:flex-row lg:items-center">
                {{-- Both kinds running: tabs narrow the cards to one. The cart is shared by both. --}}
                @if ($meal && $snack)
                    <div class="inline-flex shrink-0 gap-1 rounded-full border border-gray-200 bg-white p-1 dark:border-gray-700 dark:bg-gray-800" role="group" aria-label="{{ __('Where it is sold') }}">
                        @foreach (['' => __('Everything'), 'ready_to_eat' => __('Ready-To-Eat'), 'snack_cart' => __('Snack Cart')] as $value => $name)
                            <button type="button" data-filter-session="{{ $value }}" aria-pressed="{{ $value === '' ? 'true' : 'false' }}"
                                    class="rounded-full px-4 py-2 text-sm font-medium text-gray-600 transition hover:bg-gray-100 focus:outline-none focus:ring-4 focus:ring-gray-200 aria-pressed:bg-indigo-600 aria-pressed:text-white dark:text-gray-300 dark:hover:bg-gray-700">{{ $name }}</button>
                        @endforeach
                    </div>
                @endif

                {{-- Categories: tick one or several dish types to narrow the menu; All clears them. --}}
                <div id="menu-types" class="-mx-4 flex gap-2 self-stretch overflow-x-auto px-4 py-1 sm:mx-0 sm:px-1 lg:min-w-0 lg:flex-1 {{ $meal && $snack ? 'lg:border-l lg:border-gray-200 lg:pl-3 dark:lg:border-gray-700' : '' }}"
                     data-chip-on="{{ $chipOn }}" data-chip-off="{{ $chipOff }}">
                    <button type="button" data-filter-type="" aria-pressed="true" class="{{ $chipOn }}">
                        {{ __('All') }} <span class="tabular-nums opacity-70">{{ $dishes->count() }}</span>
                    </button>

                    @foreach ($types as $typeName => $typeCount)
                        <button type="button" data-filter-type="{{ $typeName }}" aria-pressed="false" class="{{ $chipOff }}">
                            {{ $typeName }} <span class="tabular-nums opacity-70">{{ $typeCount }}</span>
                        </button>
                    @endforeach
                </div>
                </div>
            </section>

            <div class="grid grid-cols-1 gap-4 pb-28 min-[520px]:grid-cols-2 sm:gap-5 lg:grid-cols-3 xl:grid-cols-4">
                @foreach ($dishes as $dish)
                    @php
                        $stock = (int) $dish->available_stock;
                        $soldOut = $stock < 1;
                    @endphp

                    {{-- One card per dish. The picture and the details open the
                         dish modal; the + below puts one in the cart. --}}
                    @php
                        // How full the shelf is, for the dot in front of the stock line.
                        $level = $soldOut ? 'out' : ($stock <= 3 ? 'low' : 'ok');
                        $dishTypes = array_values($dish->dish_types ?? []);
                    @endphp

                    {{--
                        One card per dish, and the PHOTO is the card: it fills the top edge to
                        edge, zooms slowly on hover, and carries everything a diner reads first
                        (what it is, what it costs, how many are left) on top of a dark gradient
                        so white text is always readable, whatever the photo. The stepper sits in
                        a strip underneath. A sold-out dish turns grey with a label over it
                        (data-sold-out, kept in step by menu.js).
                    --}}
                    <article class="group relative flex animate-fade-up flex-col overflow-hidden rounded-3xl bg-white shadow-card transition duration-300 hover:-translate-y-1 hover:shadow-card-lift dark:bg-gray-800 dark:ring-1 dark:ring-white/5"
                             style="animation-delay: {{ min($loop->index, 11) * 45 }}ms"
                             data-sold-out="{{ $soldOut ? 'true' : 'false' }}"
                             data-dish-card="{{ $dish->ready_to_eat_meal_session_dish_id }}">
                        <div role="button" tabindex="0"
                             data-dish-view="{{ $dish->ready_to_eat_meal_session_dish_id }}"
                             aria-label="{{ __('View details of :dish', ['dish' => $dish->dish_name]) }}{{ isset($dish->session_tag) ? ', ' . $dish->session_tag : '' }}"
                             class="relative block aspect-[5/4] w-full cursor-pointer overflow-hidden bg-gradient-to-br from-gray-200 to-gray-300 focus:outline-none focus-visible:ring-4 focus-visible:ring-inset focus-visible:ring-gray-900 min-[520px]:aspect-square dark:from-gray-700 dark:to-gray-800">
                            {{-- Shows when the dish has no photo, or it did not load. --}}
                            <svg class="absolute left-1/2 top-[42%] h-10 w-10 -translate-x-1/2 -translate-y-1/2 text-gray-400 dark:text-gray-500" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.5" aria-hidden="true">
                                <path stroke-linecap="round" stroke-linejoin="round" d="m2.25 15.75 5.159-5.159a2.25 2.25 0 0 1 3.182 0l5.159 5.159m-1.5-1.5 1.409-1.409a2.25 2.25 0 0 1 3.182 0l2.909 2.909M3.75 19.5h16.5a1.5 1.5 0 0 0 1.5-1.5V6a1.5 1.5 0 0 0-1.5-1.5H3.75A1.5 1.5 0 0 0 2.25 6v12a1.5 1.5 0 0 0 1.5 1.5Z" />
                            </svg>

                            @if ($dish->image)
                                <img src="{{ $dish->image }}" alt="" loading="lazy"
                                     class="absolute inset-0 h-full w-full object-cover transition duration-700 ease-out group-hover:scale-110 group-data-[sold-out=true]:grayscale" onerror="this.remove()">
                            @endif

                            {{-- The gradient the text sits on. --}}
                            <div class="pointer-events-none absolute inset-x-0 bottom-0 h-3/5 bg-gradient-to-t from-black/80 via-black/35 to-transparent"></div>

                            {{-- Categories: glass chips, top left. --}}
                            @if ($dishTypes !== [])
                                <div class="absolute left-3 top-3 flex max-w-[62%] flex-wrap gap-1.5">
                                    @foreach (array_slice($dishTypes, 0, 2) as $type)
                                        <span class="rounded-full border border-white/30 bg-white/15 px-2.5 py-0.5 text-[11px] font-medium text-white backdrop-blur-md">{{ $type['type_name'] }}</span>
                                    @endforeach

                                    @if (count($dishTypes) > 2)
                                        <span class="rounded-full border border-white/30 bg-white/15 px-2 py-0.5 text-[11px] font-medium text-white backdrop-blur-md">+{{ count($dishTypes) - 2 }}</span>
                                    @endif
                                </div>
                            @endif

                            {{-- Price: a frosted pill, top right. --}}
                            <p data-price-label="{{ $dish->ready_to_eat_meal_session_dish_id }}" class="absolute right-3 top-3 rounded-full bg-white/90 px-3 py-1 text-sm font-bold tabular-nums text-ink shadow-sm backdrop-blur">₱{{ number_format((float) $dish->price, 2) }}</p>

                            {{-- Name and stock, over the gradient. --}}
                            <div class="absolute inset-x-0 bottom-0 p-4">
                                @isset($dish->session_tag)
                                    @php($isCart = $dish->session_type === \App\Models\ReadyToEatMealSession::SNACK_CART)
                                    <span class="mb-1.5 inline-flex items-center gap-1 rounded-full px-2.5 py-0.5 text-[11px] font-semibold shadow-sm {{ $isCart ? 'bg-amber-300 text-amber-950' : 'bg-white text-gray-900' }}">
                                        {{-- A cart, or a cloche for a meal. --}}
                                        <svg class="h-3 w-3" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="{{ $isCart ? 'M3 3h2l2.4 11.2a2 2 0 0 0 2 1.6h7.7a2 2 0 0 0 2-1.5L21 7H6M10 20h.01M17 20h.01' : 'M3 18h18M5 18a7 7 0 0 1 14 0M12 11V8m-1.5 0h3' }}" /></svg>
                                        {{ $dish->session_tag }}
                                    </span>
                                @endisset
                                <h3 class="line-clamp-2 text-lg font-bold leading-snug text-white drop-shadow-sm">{{ $dish->dish_name }}</h3>

                                <p class="mt-1 inline-flex items-center text-xs font-medium tabular-nums text-white/85 before:mr-1.5 before:inline-block before:h-1.5 before:w-1.5 before:rounded-full before:bg-emerald-400 data-[level=low]:before:bg-amber-400 data-[level=out]:before:bg-red-400"
                                   data-level="{{ $level }}"
                                   data-stock-label="{{ $dish->ready_to_eat_meal_session_dish_id }}">{{ $soldOut ? __('Sold out') : $stock . ' ' . __('left') }}</p>
                            </div>

                            {{-- Sold out: a label over the grey photo. --}}
                            <div class="pointer-events-none absolute inset-0 hidden items-center justify-center bg-black/40 group-data-[sold-out=true]:flex">
                                <span class="rounded-full border border-white/40 bg-black/50 px-4 py-1.5 text-sm font-semibold tracking-wide text-white backdrop-blur">{{ __('Sold out') }}</span>
                            </div>
                        </div>
                        <div class="flex items-center justify-between gap-2 px-3 py-3">
                            {{-- Shown while this dish is in the cart (menu.js). --}}
                            <span data-in-cart class="hidden items-center gap-1.5 rounded-full bg-accent px-2.5 py-1 text-xs font-semibold text-accent-on">
                                <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <path d="m5 13 4 4L19 7" />
                                </svg>
                                {{ __('Added to cart') }}
                            </span>

                            {{-- How many of this dish are in the cart: 0 until the first +. --}}
                            <div class="ml-auto flex shrink-0 items-center gap-1 rounded-full bg-gray-50 p-1 dark:bg-gray-900/60">
                                <button type="button"
                                        data-card-step="-1"
                                        aria-label="{{ __('One less') }}"
                                        disabled
                                        class="{{ $stepButtonClass }}">
                                    <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true">
                                        <path d="M5 12h14" />
                                    </svg>
                                </button>

                                <span data-card-qty
                                      class="w-8 text-center text-base font-semibold tabular-nums text-gray-900 dark:text-white">0</span>

                                <button type="button"
                                        data-card-step="1"
                                        aria-label="{{ __('One more') }}"
                                        @disabled($soldOut)
                                        class="{{ $plusButtonClass }}">
                                    <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true">
                                        <path d="M12 5v14M5 12h14" />
                                    </svg>
                                </button>
                            </div>
                        </div>
                    </article>
                @endforeach
            </div>

            {{-- What a narrowed-down menu looks like when nothing is left. --}}
            <div id="menu-empty" class="hidden rounded-2xl border border-gray-200 bg-white p-10 text-center dark:border-gray-700 dark:bg-gray-800">
                <h3 class="text-base font-semibold text-gray-900 dark:text-white">{{ __('No dish matches') }}</h3>
                <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ __('Try another dish type, or widen the price and calorie boxes.') }}</p>
            </div>

            {{-- The cart: round, lower right, visible at all times (empty or not). --}}
            <div id="cart-bar" class="fixed bottom-[calc(1.25rem+env(safe-area-inset-bottom))] right-5 z-40 sm:bottom-6 sm:right-6">
                <button type="button" data-open-cart id="cart-fab"
                        class="relative flex h-16 w-16 items-center justify-center rounded-full bg-indigo-600 text-white shadow-2xl transition hover:bg-indigo-700 focus:outline-none focus:ring-4 focus:ring-indigo-300 dark:focus:ring-indigo-800">
                    <svg class="h-7 w-7" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M2.25 3h1.386c.51 0 .955.343 1.087.835l.383 1.437M7.5 14.25a3 3 0 0 0-3 3h15.75m-12.75-3h11.218c1.121-2.3 2.1-4.684 2.924-7.138a60.114 60.114 0 0 0-16.536-1.84M7.5 14.25 5.106 5.272M6 20.25a.75.75 0 1 1-1.5 0 .75.75 0 0 1 1.5 0Zm12.75 0a.75.75 0 1 1-1.5 0 .75.75 0 0 1 1.5 0Z" />
                    </svg>

                    {{-- How many dishes are waiting in the cart. --}}
                    <span id="cart-bar-count"
                          class="absolute -right-1 -top-1 flex h-7 min-w-[1.75rem] items-center justify-center rounded-full bg-white px-1.5 text-sm font-bold tabular-nums text-indigo-700 ring-2 ring-indigo-600 transition-transform duration-200 dark:bg-gray-900 dark:text-white dark:ring-indigo-500">0</span>
                </button>
            </div>
        @endif
    </div>

    {{--
        Dish details: opened by clicking (or pressing Enter on) a dish card. It
        is filled by resources/js/pages/menu.js from the dish data already on the
        page, so opening it costs no request.
    --}}
    <x-ui.modal name="dish-modal" size="lg">
        <div class="flex max-h-[85vh] flex-col">
            <div class="relative flex h-56 w-full shrink-0 items-center justify-center overflow-hidden bg-gray-100 sm:h-72 dark:bg-gray-700">
                <svg id="dish-modal-placeholder" class="h-10 w-10 text-gray-400 dark:text-gray-500" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.5" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" d="m2.25 15.75 5.159-5.159a2.25 2.25 0 0 1 3.182 0l5.159 5.159m-1.5-1.5 1.409-1.409a2.25 2.25 0 0 1 3.182 0l2.909 2.909M3.75 19.5h16.5a1.5 1.5 0 0 0 1.5-1.5V6a1.5 1.5 0 0 0-1.5-1.5H3.75A1.5 1.5 0 0 0 2.25 6v12a1.5 1.5 0 0 0 1.5 1.5Z" />
                </svg>

                <x-ui.zoomable-image id="dish-modal-image" src="" alt="" class="absolute inset-0 hidden h-full w-full object-cover" />

                <button type="button"
                        class="absolute right-3 top-3 flex h-9 w-9 items-center justify-center rounded-full bg-gray-900/60 text-white transition hover:bg-gray-900/80 focus:outline-none focus:ring-2 focus:ring-white/70"
                        x-on:click="show = false">
                    <span class="sr-only">{{ __('Close') }}</span>
                    <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true">
                        <path d="M6 6l12 12M18 6L6 18" />
                    </svg>
                </button>
            </div>

            <div class="min-h-0 flex-1 overflow-y-auto p-4 sm:p-6">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div class="min-w-0">
                        <h3 id="dish-modal-name" class="text-lg font-semibold text-gray-900 dark:text-white"></h3>
                        <p id="dish-modal-types" class="mt-1 flex flex-wrap items-center gap-1"></p>
                    </div>

                    <p id="dish-modal-price" class="text-xl font-semibold tabular-nums text-indigo-600 dark:text-indigo-400"></p>
                </div>

                <div class="mt-3 flex flex-wrap items-center gap-x-4 gap-y-1 text-sm tabular-nums text-gray-500 dark:text-gray-400">
                    <span id="dish-modal-stock"></span>
                    <span id="dish-modal-calories"></span>
                </div>

                <dl class="mt-4 space-y-3.5">
                    <div>
                        <dt class="text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('Description') }}</dt>
                        <dd id="dish-modal-description" class="mt-1 whitespace-pre-line text-sm text-gray-700 dark:text-gray-300"></dd>
                    </div>

                    <div>
                        <dt class="text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('Main Ingredients') }}</dt>
                        <dd id="dish-modal-ingredients" class="mt-1 text-sm text-gray-700 dark:text-gray-300"></dd>
                    </div>
                </dl>
            </div>

            <div class="flex items-center justify-end gap-3 border-t border-gray-100 px-6 py-4 dark:border-gray-700">
                <button type="button" id="dish-modal-close"
                        class="rounded-lg border border-gray-300 bg-white px-4 py-2 text-sm font-medium text-gray-700 transition hover:bg-gray-100 focus:outline-none focus:ring-4 focus:ring-gray-200 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-200 dark:hover:bg-gray-600">
                    {{ __('Close') }}
                </button>

                <button type="button" id="dish-modal-add"
                        class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white transition hover:bg-indigo-700 focus:outline-none focus:ring-4 focus:ring-indigo-300 disabled:cursor-not-allowed disabled:opacity-50 dark:focus:ring-indigo-800">
                    {{ __('Add to Cart') }}
                </button>
            </div>
        </div>
    </x-ui.modal>

    {{--
        Checkout: one modal, three steps. Review the order, choose how to pay,
        then confirm. The progress bar and the step dots are driven by
        resources/js/pages/menu.js; every panel is in the DOM, so moving between
        the steps never refetches anything.
    --}}
    <x-ui.modal name="checkout-modal" size="2xl">
        <div class="flex max-h-[85vh] flex-col">

            {{-- Header: what this is, and where we are ("Step 1 of 3"; the names are in the steps below) --}}
            <div class="flex items-start justify-between gap-3 px-4 pb-2 pt-4 sm:px-6 sm:pt-5">
                <div>
                    <h3 class="text-xl font-bold tracking-tight text-gray-900 dark:text-white">{{ __('Checkout') }}</h3>
                    <p id="checkout-step-progress" class="mt-0.5 text-xs text-gray-500 dark:text-gray-400"></p>
                </div>
                <button type="button"
                        class="rounded-full border border-gray-200 p-2 text-gray-500 transition hover:bg-gray-100 dark:border-gray-600 hover:text-gray-900 focus:outline-none focus:ring-4 focus:ring-gray-200 dark:text-gray-400 dark:hover:bg-gray-700 dark:hover:text-white dark:focus:ring-gray-700"
                        x-on:click="show = false">
                    <span class="sr-only">{{ __('Close') }}</span>
                    <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M18 6L6 18M6 6l12 12" />
                    </svg>
                </button>
            </div>

            {{-- Progress: a slim bar, with the steps by name under it --}}
            <div class="border-b border-gray-100 px-4 pb-3 sm:px-6 dark:border-gray-700">
                <div id="checkout-progress-bar"
                     class="h-1 w-full overflow-hidden rounded-full bg-gray-200 dark:bg-gray-700"
                     role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0">
                    <div id="checkout-progress" class="h-full w-0 rounded-full bg-indigo-600 transition-all duration-300 ease-out"></div>
                </div>

                {{-- The Discount step is only counted while a discount is on offer; menu.js hides its
                     item and sets the number of columns (3 or 4) whenever the list changes. --}}
                <ol id="checkout-steps" class="mt-3 grid gap-2" style="grid-template-columns: repeat({{ empty($discounts) ? 3 : 4 }}, minmax(0, 1fr))">
                    @foreach ([
                        ['key' => 'review', 'name' => __('Review Order')],
                        ['key' => 'discount', 'name' => __('Discount')],
                        ['key' => 'payment', 'name' => __('Payment')],
                        ['key' => 'confirm', 'name' => __('Confirm Order')],
                    ] as $index => $progressStep)
                        <li class="{{ $progressStep['key'] === 'discount' && empty($discounts) ? 'hidden' : 'flex' }} items-center gap-2">
                            <span data-step-dot="{{ $progressStep['key'] }}" data-step-name="{{ $progressStep['name'] }}" data-step-number="{{ $index + 1 }}"
                                  class="flex h-6 w-6 flex-shrink-0 items-center justify-center rounded-full border border-gray-300 bg-white text-xs font-semibold text-gray-400 dark:border-gray-600 dark:bg-gray-700">
                                {{ $index + 1 }}
                            </span>
                            <span data-step-caption="{{ $progressStep['key'] }}" class="{{ $progressStep['key'] === 'review' ? '' : 'hidden sm:block ' }}truncate text-xs font-medium text-gray-400 dark:text-gray-500">{{ $progressStep['name'] }}</span>
                        </li>
                    @endforeach
                </ol>
            </div>

            {{-- Body: one panel per step --}}
            <div class="min-h-0 flex-1 overflow-y-auto p-6">
                {{-- Sticky: it stays in view however far the body is scrolled. It is the only place the
                     message shows (menu.js showErrors), and the round X dismisses it: it floats over
                     the fields, so the customer may want it out of the way while fixing them. --}}
                <div id="checkout-errors" role="alert" aria-live="assertive" class="sticky top-0 z-10 mb-4 hidden rounded-xl border border-red-200 bg-red-50 py-2.5 pl-3 pr-2.5 text-sm font-medium text-red-700 shadow-card dark:border-red-900 dark:bg-red-950 dark:text-red-300">
                    <div class="flex items-start gap-3">
                        <div id="checkout-errors-list" class="min-w-0 flex-1 space-y-1 pt-1"></div>
                        <button type="button" id="checkout-errors-close" aria-label="{{ __('Dismiss') }}" title="{{ __('Dismiss') }}"
                                class="shrink-0 rounded-full border border-red-200 p-1.5 text-red-500 transition hover:bg-red-100 hover:text-red-700 focus:outline-none focus:ring-2 focus:ring-red-300 dark:border-red-800 dark:text-red-300 dark:hover:bg-red-900/50 dark:hover:text-red-100 dark:focus:ring-red-700">
                            <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" aria-hidden="true"><path d="M7 7l10 10M17 7 7 17"/></svg>
                        </button>
                    </div>
                </div>

                {{-- Step 1: review the order --}}
                <div data-step-panel="review">
                    <h4 class="text-sm font-semibold text-gray-900 dark:text-white">{{ __('Your Order') }}</h4>

                    <div id="cart-lines" class="mt-3 space-y-3"></div>

                    <div id="cart-empty" class="hidden rounded-xl border border-dashed border-gray-300 p-8 text-center dark:border-gray-600">
                        <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Your cart is empty. Pick a dish from the menu.') }}</p>
                    </div>
                </div>

                {{-- Step 2: the discount (only a step while System Configuration offers one and one is open).
                     menu.js draws the choices from data-discounts, shows the ID box for a discount that needs
                     one and sends discount_id / discount_proof with the order (the server does the math). --}}
                @if (! empty($discounts))
                    <div data-step-panel="discount" class="hidden">
                        <h4 class="text-sm font-semibold text-gray-900 dark:text-white">{{ __('Do you have a discount?') }}</h4>
                        <p class="mt-0.5 text-xs text-gray-500 dark:text-gray-400">{{ __('Pick the one that applies to you. Only one discount can be used on an order.') }}</p>

                        <div id="discount-options" role="radiogroup" aria-label="{{ __('Discount') }}" class="mt-3 grid grid-cols-1 gap-3"></div>

                        <div id="discount-proof-wrap" class="mt-4 hidden rounded-xl">
                            <span class="block text-sm font-medium text-gray-700 dark:text-gray-300">
                                {{ __('ID for the discount') }}
                                <span class="font-semibold text-red-600 dark:text-red-400" aria-hidden="true">*</span>
                                <span class="sr-only">({{ __('required') }})</span>
                            </span>

                            {{-- Same look as the proof of payment's drop zone: the real file input covers it. --}}
                            <div id="discount-proof-zone"
                                 class="relative mt-1 cursor-pointer rounded-xl border-2 border-dashed border-gray-400 bg-white p-3 text-center transition-colors duration-200 hover:border-indigo-400 hover:bg-indigo-50/60 focus-within:border-indigo-500 focus-within:ring-2 focus-within:ring-indigo-200 dark:border-gray-500 dark:bg-gray-800/60 dark:hover:border-indigo-500 dark:hover:bg-indigo-900/20">
                                <div id="discount-proof-content" class="flex flex-col items-center justify-center gap-2 px-4 py-4">
                                    <span class="flex h-10 w-10 items-center justify-center rounded-full bg-indigo-100 text-indigo-600 dark:bg-indigo-900/40 dark:text-indigo-300">
                                        <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                            <path d="M15 9h3.75M15 12h3.75M15 15h3.75M4.5 19.5h15a2.25 2.25 0 0 0 2.25-2.25V6.75A2.25 2.25 0 0 0 19.5 4.5h-15a2.25 2.25 0 0 0-2.25 2.25v10.5A2.25 2.25 0 0 0 4.5 19.5Zm6-10.125a1.875 1.875 0 1 1-3.75 0 1.875 1.875 0 0 1 3.75 0Zm1.294 6.336a6.721 6.721 0 0 1-3.17.789 6.721 6.721 0 0 1-3.168-.789 3.376 3.376 0 0 1 6.338 0Z" />
                                        </svg>
                                    </span>
                                    <p class="text-sm text-gray-600 dark:text-gray-300">
                                        {{ __('Drop a picture of your ID here, or') }}
                                        <span class="font-semibold text-indigo-600 dark:text-indigo-400">{{ __('click to browse') }}</span>
                                    </p>
                                    <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('A clear picture (PNG, JPG or WebP, up to 2 MB)') }}</p>
                                </div>

                                <div id="discount-proof-wrapper" class="hidden">
                                    <div class="relative">
                                        <img id="discount-proof-preview" src="" alt=""
                                             class="mx-auto max-h-40 rounded-lg bg-gray-50 object-contain ring-1 ring-gray-200 dark:bg-gray-900/40 dark:ring-gray-700">
                                        <button type="button" id="discount-proof-remove"
                                                class="absolute right-2 top-2 z-20 flex h-7 w-7 items-center justify-center rounded-full bg-gray-900/60 text-white transition hover:bg-red-600 focus:outline-none focus:ring-2 focus:ring-white/70"
                                                aria-label="{{ __('Remove') }}">
                                            <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true">
                                                <path d="M6 6l12 12M18 6L6 18" />
                                            </svg>
                                        </button>
                                    </div>
                                    <p id="discount-proof-info" class="mt-2 truncate text-xs text-gray-500 dark:text-gray-400">{{ __('Click the picture to replace it') }}</p>
                                </div>

                                <input type="file" id="discount-proof" accept="image/png,image/jpeg,image/webp"
                                       class="absolute inset-0 z-10 h-full w-full cursor-pointer opacity-0">
                            </div>
                        </div>

                        <p id="discount-note" class="mt-3 hidden rounded-xl bg-amber-50 p-3 text-xs text-amber-800 dark:bg-amber-900/30 dark:text-amber-200"></p>

                        {{-- What the picked discount does to the total, drawn by menu.js. --}}
                        <div id="discount-summary" class="mt-4 hidden overflow-hidden rounded-2xl bg-gray-50 dark:bg-gray-700/40"></div>
                    </div>
                @endif
                {{-- Step 3: how the customer pays --}}
                <div data-step-panel="payment" class="hidden">
                    {{-- One flat list of payment methods: cash on pickup first, then the
                         bank / e-wallet methods (filled in by menu.js into #bank-methods). --}}
                    <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        @if ($cash)
                            <button type="button" data-pay-choice="cash" class="{{ $payTile }} {{ $payTileIdle }}">
                                <span class="flex h-9 w-9 flex-shrink-0 items-center justify-center rounded-lg bg-emerald-100 text-emerald-600 dark:bg-emerald-900/40 dark:text-emerald-300">
                                    <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.7" aria-hidden="true">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M2.25 8.25h19.5M2.25 9h19.5m-16.5 5.25h6m-6 2.25h3m-3.75 3h15a2.25 2.25 0 0 0 2.25-2.25V6.75A2.25 2.25 0 0 0 19.5 4.5h-15a2.25 2.25 0 0 0-2.25 2.25v10.5A2.25 2.25 0 0 0 4.5 19.5Z" />
                                    </svg>
                                </span>
                                <span class="min-w-0 flex-1">
                                    <span class="block text-sm font-semibold text-gray-900 dark:text-white">{{ $cash->method_name }}</span>
                                    <span class="mt-0.5 block text-xs text-gray-500 dark:text-gray-400">{{ __('Pay at the counter when you pick your order up.') }}</span>
                                </span>
                                {{-- An arrow, not a radio dot: picking cash moves on to the confirmation. --}}
                                <svg class="h-4 w-4 flex-shrink-0 self-center text-gray-400" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m9 6 6 6-6 6" /></svg>
                            </button>
                        @endif

                        {{-- `contents`: the method rows join the list above, and menu.js
                             opens the picked method's panel right under its row. --}}
                        <div id="bank-methods" class="contents"></div>
                    </div>

                    @if (! $cash && $methods->isEmpty())
                        <p class="mt-4 rounded-lg bg-amber-50 p-3 text-sm text-amber-800 dark:bg-amber-900/30 dark:text-amber-300">{{ __('No payment option has been set up yet.') }}</p>
                    @endif

                    {{-- Cash on pickup: nothing else to fill in --}}
                    <div data-pay-panel="cash" class="mt-4 hidden rounded-xl border border-emerald-200 bg-emerald-50/60 p-4 dark:border-emerald-800 dark:bg-emerald-900/20">
                        <p class="text-sm text-emerald-900 dark:text-emerald-200">{{ __('Nothing to send now. The counter takes the payment when you collect your order.') }}</p>
                    </div>

                    {{-- A bank / e-wallet method is picked: where to send the money, then the reference and the proof --}}
                    <div data-pay-panel="bank" class="hidden space-y-4 sm:col-span-2 rounded-xl border border-indigo-200 bg-indigo-50/30 p-4 dark:border-indigo-900 dark:bg-indigo-900/10">
                        <div id="method-details" class="hidden rounded-xl border border-gray-200 bg-gray-50/70 p-4 dark:border-gray-700 dark:bg-gray-700/30"></div>

                        <div id="payment-fields" class="hidden space-y-4">
                            <div>
                                <label for="checkout-reference" class="block text-sm font-medium text-gray-700 dark:text-gray-300">
                                    {{ __('Reference Number') }}
                                    <span class="font-normal text-gray-500 dark:text-gray-400">({{ __('optional') }})</span>
                                </label>
                                <input type="text" id="checkout-reference" maxlength="255"
                                       placeholder="{{ __('e.g. the last digits of the transfer') }}"
                                       class="mt-1 block w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm leading-5 text-gray-900 placeholder-gray-400 focus:border-indigo-500 focus:outline-none focus:ring-2 focus:ring-indigo-500 dark:border-gray-600 dark:bg-gray-700 dark:text-white dark:placeholder-gray-400">
                            </div>

                            <div>
                                <span class="block text-sm font-medium text-gray-700 dark:text-gray-300">
                                    {{ __('Proof of Payment') }}
                                    <span class="font-semibold text-red-600 dark:text-red-400" aria-hidden="true">*</span>
                                    <span class="sr-only">({{ __('required') }})</span>
                                </span>

                                <!-- Drag & drop upload zone for the receipt screenshot -->
                                <div id="proof-drop-zone"
                                     class="relative mt-1 cursor-pointer rounded-xl border-2 border-dashed border-gray-400 bg-white p-3 text-center transition-colors duration-200 hover:border-indigo-400 hover:bg-indigo-50/60 focus-within:border-indigo-500 focus-within:ring-2 focus-within:ring-indigo-200 dark:border-gray-500 dark:bg-gray-800/60 dark:hover:border-indigo-500 dark:hover:bg-indigo-900/20">
                                    <div id="proof-upload-content" class="flex flex-col items-center justify-center gap-2 px-4 py-5">
                                        <span class="flex h-10 w-10 items-center justify-center rounded-full bg-indigo-100 text-indigo-600 dark:bg-indigo-900/40 dark:text-indigo-300">
                                            <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                                <path d="M12 15.5V4.25m0 0L8 8.25m4-4 4 4" />
                                                <path d="M4.5 14.5v3A2.5 2.5 0 0 0 7 20h10a2.5 2.5 0 0 0 2.5-2.5v-3" />
                                            </svg>
                                        </span>
                                        <p class="text-sm text-gray-600 dark:text-gray-300">
                                            {{ __('Drop the screenshot here, or') }}
                                            <span class="font-semibold text-indigo-600 dark:text-indigo-400">{{ __('click to browse') }}</span>
                                        </p>
                                        <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('PNG, JPG or WebP, up to 2 MB') }}</p>
                                    </div>

                                    <div id="proof-image-wrapper" class="hidden">
                                        <div class="relative">
                                            <img id="proof-image-preview" src="" alt=""
                                                 class="mx-auto max-h-44 rounded-lg bg-gray-50 object-contain ring-1 ring-gray-200 dark:bg-gray-900/40 dark:ring-gray-700">
                                            <button type="button" id="proof-remove-image"
                                                    class="absolute right-2 top-2 z-20 flex h-7 w-7 items-center justify-center rounded-full bg-gray-900/60 text-white transition hover:bg-red-600 focus:outline-none focus:ring-2 focus:ring-white/70"
                                                    aria-label="{{ __('Remove') }}">
                                                <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true">
                                                    <path d="M6 6l12 12M18 6L6 18" />
                                                </svg>
                                                <span class="sr-only">{{ __('Remove') }}</span>
                                            </button>
                                        </div>
                                        <p id="proof-file-info" data-default="{{ __('Click the image to replace it') }}"
                                           class="mt-2 text-xs text-gray-500 dark:text-gray-400">{{ __('Click the image to replace it') }}</p>
                                    </div>

                                    <!-- Hidden file input covering the zone so any click opens the picker -->
                                    <input type="file" name="proof_of_payment" id="proof-image" accept="image/*"
                                           class="absolute inset-0 h-full w-full cursor-pointer opacity-0 z-10">
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                {{-- Step 4: one last look before it is sent --}}
                <div data-step-panel="confirm" class="hidden">
                    <h4 class="text-sm font-semibold text-gray-900 dark:text-white">{{ __('Confirm your order') }}</h4>
                    <p class="mt-0.5 text-xs text-gray-500 dark:text-gray-400">{{ __('Check the dishes and how you are paying, then place the order.') }}</p>

                    {{-- Shown by menu.js when the cart holds dishes of both kinds. --}}
                    <p id="checkout-split-note" class="mt-3 hidden rounded-xl bg-amber-50 p-3 text-xs text-amber-800 dark:bg-amber-900/30 dark:text-amber-200">
                        {{ __('This is placed as two orders: your meal, and your Snack Cart items. You pay the total once. The cart items can be collected any time.') }}
                    </p>

                    <div id="confirm-summary" class="mt-3 space-y-3"></div>
                </div>

                {{-- Placed: the receipt --}}
                <div data-step-panel="placed" class="hidden">
                    <div id="placed-summary"></div>
                </div>
            </div>

            {{-- Footer: the running total, and where to go next. On a phone the total is one line
                 (label left, amount right) and the buttons share the row below it, so neither wraps. --}}
            <div class="flex flex-col gap-3 border-t border-gray-100 px-4 py-4 sm:flex-row sm:items-center sm:justify-between sm:px-6 dark:border-gray-700">
                <div class="flex items-baseline justify-between gap-3 sm:block">
                    <p class="text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('Total') }}</p>
                    <div class="text-right sm:text-left">
                        <p id="checkout-total" class="text-2xl font-bold tabular-nums text-gray-900 dark:text-white">₱0.00</p>
                        {{-- "Senior Citizen −₱40.00", shown while a discount is picked. --}}
                        <p id="checkout-discount-line" class="hidden text-xs tabular-nums text-gray-600 dark:text-gray-300"></p>
                    </div>
                </div>

                <div class="flex items-center gap-2 sm:gap-3">
                    <button type="button" id="checkout-back"
                            class="shrink-0 whitespace-nowrap rounded-full border border-gray-200 bg-white px-4 py-2.5 text-sm font-medium text-gray-700 transition hover:bg-gray-100 focus:outline-none focus:ring-4 focus:ring-gray-200 sm:px-5 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-200 dark:hover:bg-gray-600">
                        {{ __('Back') }}
                    </button>
                    <button type="button" id="checkout-next"
                            data-loading-label="{{ __('Placing...') }}"
                            class="flex-1 whitespace-nowrap rounded-full bg-indigo-600 px-5 py-2.5 text-sm font-semibold text-white transition hover:bg-indigo-700 focus:outline-none focus:ring-4 focus:ring-indigo-300 disabled:cursor-not-allowed disabled:opacity-50 sm:flex-none sm:px-6 dark:focus:ring-indigo-800">
                        {{ __('Proceed to Payment') }}
                    </button>
                </div>
            </div>
        </div>
    </x-ui.modal>

    @push('scripts')
        {{-- Page behaviour lives in resources/js/pages/menu.js; started by resources/js/ui/soft-nav.js. --}}
        <x-page-module name="menu" />
    @endpush
</x-app-layout>
