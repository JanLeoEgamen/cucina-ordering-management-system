{{--
    Application navigation.

    Desktop (lg+): a fixed sidebar that collapses between 16rem and a 5rem icon
    rail. The collapsed look is driven by `html.cucina-sidebar-collapsed` (set
    from localStorage before paint, see layouts/app.blade.php), NOT by Alpine
    bindings, so a stored collapsed state never flashes a wide sidebar. The
    label hiding / centring rules live in resources/css/app.css.

    Mobile: an off-canvas drawer toggled by the top bar hamburger.

    The collapse toggle is a handle on the sidebar's right edge, halfway down, half of
    it outside, so the <aside> itself must NOT clip (`overflow-hidden` on it would cut
    the handle). Everything else sits inside one clipping wrapper instead, so labels
    cannot spill during the width animation.

    This partial uses the Alpine root declared in layouts/app.blade.php (it
    defines `open` and `collapsed`). Alpine's initial walk only enters elements
    matching `[x-data]`/`[x-init]`, so `x-on:*` handlers declared without an
    `x-data` ancestor would never be registered.
--}}
@php
    // Someone whose only role is Customer has little else: the ordering links sit straight in the
    // sidebar (no group), and a phone gets them in a bar at the bottom.
    $flatOrdering = auth()->user()?->getRoleNames()->all() === [\App\Models\Role::CUSTOMER];

    // [permission, route, active pattern, label, icon path]
    $orderingLinks = [
        ['view menu', 'menu.index', 'menu.*', __('Menu'), 'M12 6.253v13m0-13C10.832 5.477 9.246 5 7.5 5S4.168 5.477 3 6.253v13C4.168 18.477 5.754 18 7.5 18s3.332.477 4.5 1.253m0-13C13.168 5.477 14.754 5 16.5 5c1.747 0 3.332.477 4.5 1.253v13C19.832 18.477 18.247 18 16.5 18c-1.746 0-3.332.477-4.5 1.253'],
        [['view my orders', 'view my pre-orders'], 'my-orders.index', 'my-orders.*', __('My Orders'), 'M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-3 7h3m-3 4h3m-6-4h.01M9 16h.01'],
        ['view pre-order-menu', 'pre-order-menu.index', 'pre-order-menu.*', __('Pre-Orders'), 'M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4'],
    ];
@endphp
<header class="fixed inset-x-0 top-0 z-30 flex h-16 items-center gap-3 border-b border-gray-200 bg-white/90 px-4 backdrop-blur dark:border-gray-700 dark:bg-gray-900/90 lg:hidden">
    <button type="button"
            id="nav-hamburger"
            @click="open = ! open"
            :aria-expanded="open ? 'true' : 'false'"
            aria-controls="app-sidebar"
            class="inline-flex h-10 w-10 items-center justify-center rounded-full border border-gray-200 text-gray-500 transition hover:bg-gray-100 dark:border-gray-600 hover:text-gray-900 focus:outline-none focus:ring-2 focus:ring-indigo-500 dark:text-gray-400 dark:hover:bg-gray-700 dark:hover:text-white">
        <span class="sr-only">{{ __('Toggle navigation') }}</span>
        <svg x-show="! open" class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 12h16M4 18h16" />
        </svg>
        <svg x-show="open" x-cloak class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
        </svg>
    </button>

    <a href="{{ route('dashboard') }}" data-soft-nav class="flex items-center gap-2">
        <x-application-logo class="block h-8 w-auto fill-current text-gray-800 dark:text-white" />
        <span class="font-semibold tracking-tight text-gray-900 dark:text-white">{{ \App\Models\Setting::appName() }}</span>
    </a>
    {{-- Theme switch, notification bell and account menu: one component, also used by the
         desktop bar in layouts/app.blade.php (only one of the two is visible). --}}
    <div class="ml-auto">
        <x-ui.account-bar id="phone" />
    </div>
</header>

{{-- Mobile backdrop --}}
<div x-show="open"
     x-cloak
     x-transition.opacity.duration.200ms
     @click="open = false"
     aria-hidden="true"
     class="fixed inset-0 z-40 bg-gray-900/60 lg:hidden"></div>

{{--
    Below lg the sidebar is an off-canvas drawer: the resting state is
    `-translate-x-full` and `lg:translate-x-0` pins it open on desktop, so it is
    already correct before Alpine boots (no flash). `!translate-x-0` beats the
    resting class while the mobile drawer is open.
--}}
<aside id="app-sidebar"
       aria-label="{{ __('Main navigation') }}"
       class="fixed inset-y-0 left-0 z-50 h-screen w-64 -translate-x-full bg-gray-50 p-3 transition-[width,transform] duration-300 ease-[cubic-bezier(0.32,0.72,0,1)] dark:bg-gray-900 lg:translate-x-0"
       :class="{ '!translate-x-0': open }">

    {{--
        Collapse / expand handle: on the sidebar's right edge, halfway down, half of
        it outside, expanded or in the icon rail. Centred with
        a negative margin, not a transform: the press effect in app.css sets
        `transform` on pressed buttons and would otherwise make it jump. Desktop only
        (a phone has the top bar button and the close button).
    --}}
    <button type="button"
            id="sidebar-toggle"
            @click="toggleSidebar()"
            :aria-expanded="(! collapsed) ? 'true' : 'false'"
            :title="collapsed ? '{{ __('Expand sidebar') }}' : '{{ __('Collapse sidebar') }}'"
            class="absolute -right-[calc(0.875rem+0.5px)] top-1/2 z-20 -mt-[1.125rem] hidden h-9 w-9 items-center justify-center rounded-full border border-gray-200 bg-white text-gray-500 shadow-card transition-colors hover:border-gray-600 hover:bg-gray-700 hover:text-white focus:outline-none ring-4 ring-gray-200 dark:border-gray-500 dark:bg-gray-700 dark:text-gray-100 dark:hover:border-mist dark:hover:bg-mist dark:hover:text-ink dark:ring-gray-900 lg:flex">
        <span class="sr-only">{{ __('Toggle sidebar') }}</span>
        <svg class="sidebar-toggle-icon h-5 w-5 transition-transform duration-300" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7" />
        </svg>
    </button>

    {{-- Clipping wrapper: keeps labels from spilling during the width animation. --}}
    <div class="flex h-full min-h-0 flex-col overflow-hidden">
        {{-- Brand --}}
        <div class="sidebar-brand flex h-14 flex-shrink-0 items-center gap-2 px-3">
            <a href="{{ route('dashboard') }}" data-soft-nav @click="open = false" class="flex items-center gap-2">
                <x-application-logo class="block h-8 w-auto flex-shrink-0 fill-current text-gray-800 dark:text-white" />
                <span class="sidebar-label font-semibold tracking-tight text-gray-900 dark:text-white">{{ \App\Models\Setting::appName() }}</span>
            </a>
            <button type="button"
                    @click="open = false"
                    class="ml-auto rounded-full border border-gray-200 p-2.5 text-gray-500 transition hover:bg-gray-100 dark:border-gray-600 hover:text-gray-900 focus:outline-none focus:ring-4 focus:ring-gray-200 dark:text-gray-400 dark:hover:bg-gray-700 dark:hover:text-white lg:hidden">
                <span class="sr-only">{{ __('Close navigation') }}</span>
                <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                </svg>
            </button>
        </div>

        {{-- Who is signed in is NOT shown here: the account menu in the top right corner
             (components/ui/account-bar) carries the name, email and role, once. --}}

        {{-- Links, in one white rounded panel --}}
        <div class="mt-1 flex min-h-0 flex-1 flex-col rounded-2xl bg-white shadow-card dark:bg-gray-800">
        {{-- Phones: the top bar has no room for it (layouts/app draws it from lg up). --}}
        @can('view quick-links')
            <x-ui.quick-links id="drawer" class="px-3 pt-3 lg:hidden" />
        @endcan
        <nav data-soft-nav class="sidebar-scroll flex-1 space-y-1 overflow-y-auto overflow-x-hidden px-3 py-4" aria-label="{{ __('Main navigation') }}">
            <a href="{{ route('dashboard') }}"
               @click="open = false"
               title="{{ __('Dashboard') }}"
               @if (request()->routeIs('dashboard')) aria-current="page" @endif
               class="sidebar-link flex items-center gap-3 rounded-lg px-3 py-2.5 text-sm font-medium transition {{ request()->routeIs('dashboard') ? 'bg-accent text-accent-on shadow-sm' : 'text-gray-600 hover:bg-gray-100 hover:text-gray-900 dark:text-gray-300 dark:hover:bg-gray-700 dark:hover:text-white' }}">
                <svg class="h-5 w-5 flex-shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 12l2-2m0 0l7-7 7 7M5 10v10a1 1 0 001 1h3m10-11l2 2m-2-2v10a1 1 0 01-1 1h-3m-6 0a1 1 0 001-1v-4a1 1 0 011-1h2a1 1 0 011 1v4a1 1 0 011 1m-6 0h6" /></svg>
                <span class="sidebar-label">{{ __('Dashboard') }}</span>
            </a>

            {{-- Analytics: any `view analytics-…` permission that leaves at least one widget to show --}}
            @canany(\App\Support\Analytics::permissions())
                @if (\App\Support\Analytics::tabsFor(auth()->user()) !== [])
                    <a href="{{ route('analytics.index') }}"
                       @click="open = false"
                       title="{{ __('Analytics') }}"
                       @if (request()->routeIs('analytics.*')) aria-current="page" @endif
                       class="sidebar-link flex items-center gap-3 rounded-lg px-3 py-2.5 text-sm font-medium transition {{ request()->routeIs('analytics.*') ? 'bg-accent text-accent-on shadow-sm' : 'text-gray-600 hover:bg-gray-100 hover:text-gray-900 dark:text-gray-300 dark:hover:bg-gray-700 dark:hover:text-white' }}">
                        <svg class="h-5 w-5 flex-shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 20V10m6 10V4m6 16v-7m4 7H2" /></svg>
                        <span class="sidebar-label">{{ __('Analytics') }}</span>
                    </a>
                @endif
            @endcanany

            {{-- Ordering. Someone whose only role is Customer has little else, so their links sit
                 straight in the list, without the group around them. --}}
            @canany(['view menu', 'view my orders', 'view pre-order-menu', 'view my pre-orders'])
                @unless ($flatOrdering)
                <div class="pt-3" data-nav-group="ordering" @if (request()->routeIs('menu.*', 'my-orders.*', 'pre-order-menu.*')) data-has-active @endif>
                    <div class="nav-group-panel space-y-1">
                    {{-- The title is a button: it folds the group (state: html[data-nav-closed], kept in
                         localStorage, see layouts/app.blade.php). The icon rail has no room for it, so a
                         thin rule marks the group there and its links always show. --}}
                    <button type="button" @click="toggleGroup('ordering')" aria-expanded="true" aria-controls="nav-group-ordering" aria-label="{{ __('Ordering') }}"
                            class="nav-group-title group flex w-full items-center justify-between rounded-lg px-3 py-2.5 text-left text-sm font-medium text-gray-800 transition hover:bg-gray-100 focus:outline-none focus-visible:ring-2 focus-visible:ring-gray-300 dark:text-gray-100 dark:hover:bg-gray-700">
                        <span class="flex min-w-0 items-center gap-3">
                            <svg class="h-5 w-5 flex-shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 3h2l.4 2M7 13h10l4-8H5.4M7 13L5.4 5M7 13l-2.293 2.293c-.63.63-.184 1.707.707 1.707H17m0 0a2 2 0 100 4 2 2 0 000-4zm-8 2a2 2 0 11-4 0 2 2 0 014 0z" /></svg>
                            <span class="truncate">{{ __('Ordering') }}</span>
                        </span>
                        <svg class="nav-chevron h-4 w-4 flex-shrink-0 text-gray-400 dark:text-gray-500" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m19 9-7 7-7-7" /></svg>
                    </button>
                    <hr class="sidebar-rule mx-3 hidden border-gray-100 dark:border-gray-700">
                    <div id="nav-group-ordering" class="nav-group-items">
                    <div class="nav-group-inner nav-tree space-y-1" data-title="{{ __('Ordering') }}">
                @endunless
                @foreach ($orderingLinks as [$permission, $route, $pattern, $label, $icon])
                    @canany((array) $permission)
                        <a href="{{ route($route) }}"
                           @click="open = false"
                           title="{{ $label }}"
                           @if (request()->routeIs($pattern)) aria-current="page" @endif
                           class="sidebar-link flex items-center gap-3 rounded-lg px-3 py-2.5 text-sm font-medium transition {{ request()->routeIs($pattern) ? 'bg-accent text-accent-on shadow-sm' : 'text-gray-600 hover:bg-gray-100 hover:text-gray-900 dark:text-gray-300 dark:hover:bg-gray-700 dark:hover:text-white' }}">
                            <svg class="h-5 w-5 flex-shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="{{ $icon }}" /></svg>
                            <span class="sidebar-label">{{ $label }}</span>
                        </a>
                    @endcanany
                @endforeach
                @unless ($flatOrdering)
                    </div>
                    </div>
                    </div>
                </div>
                @endunless
            @endcanany

            {{-- Service --}}
            @canany(['view ready-to-eat-meal-sessions', 'view snack-cart-sessions', 'view pre-order-sessions', 'view orders', 'view payments'])
                <div class="pt-3" data-nav-group="service" @if (request()->routeIs('ready-to-eat-meal-sessions.*', 'snack-cart-sessions.*', 'pre-order-sessions.*', 'orders.index', 'payments.*')) data-has-active @endif>
                    <div class="nav-group-panel space-y-1">
                    {{-- The title is a button: it folds the group (state: html[data-nav-closed], kept in
                         localStorage, see layouts/app.blade.php). The icon rail has no room for it, so a
                         thin rule marks the group there and its links always show. --}}
                    <button type="button" @click="toggleGroup('service')" aria-expanded="true" aria-controls="nav-group-service" aria-label="{{ __('Service') }}"
                            class="nav-group-title group flex w-full items-center justify-between rounded-lg px-3 py-2.5 text-left text-sm font-medium text-gray-800 transition hover:bg-gray-100 focus:outline-none focus-visible:ring-2 focus-visible:ring-gray-300 dark:text-gray-100 dark:hover:bg-gray-700">
                        <span class="flex min-w-0 items-center gap-3">
                            <svg class="h-5 w-5 flex-shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z" /></svg>
                            <span class="truncate">{{ __('Service') }}</span>
                        </span>
                        <svg class="nav-chevron h-4 w-4 flex-shrink-0 text-gray-400 dark:text-gray-500" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m19 9-7 7-7-7" /></svg>
                    </button>
                    <hr class="sidebar-rule mx-3 hidden border-gray-100 dark:border-gray-700">
                    <div id="nav-group-service" class="nav-group-items">
                    <div class="nav-group-inner nav-tree space-y-1" data-title="{{ __('Service') }}">
                @can('view ready-to-eat-meal-sessions')
                    <a href="{{ route('ready-to-eat-meal-sessions.index') }}"
                       @click="open = false"
                       title="{{ __('Ready-To-Eat Meal Sessions') }}"
                       @if (request()->routeIs('ready-to-eat-meal-sessions.*')) aria-current="page" @endif
                       class="sidebar-link flex items-center gap-3 rounded-lg px-3 py-2.5 text-sm font-medium transition {{ request()->routeIs('ready-to-eat-meal-sessions.*') ? 'bg-accent text-accent-on shadow-sm' : 'text-gray-600 hover:bg-gray-100 hover:text-gray-900 dark:text-gray-300 dark:hover:bg-gray-700 dark:hover:text-white' }}">
                        <svg class="h-5 w-5 flex-shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z" /></svg>
                        <span class="sidebar-label sidebar-label-wrap">{{ __('Ready-To-Eat Meal Sessions') }}</span>
                    </a>
                @endcan

                @can('view snack-cart-sessions')
                    <a href="{{ route('snack-cart-sessions.index') }}"
                       @click="open = false"
                       title="{{ __('Snack Cart Sessions') }}"
                       @if (request()->routeIs('snack-cart-sessions.*')) aria-current="page" @endif
                       class="sidebar-link flex items-center gap-3 rounded-lg px-3 py-2.5 text-sm font-medium transition {{ request()->routeIs('snack-cart-sessions.*') ? 'bg-accent text-accent-on shadow-sm' : 'text-gray-600 hover:bg-gray-100 hover:text-gray-900 dark:text-gray-300 dark:hover:bg-gray-700 dark:hover:text-white' }}">
                        <svg class="h-5 w-5 flex-shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 3h2l.4 2M7 13h10l4-8H5.4M7 13 5.4 5M7 13l-2.3 2.3c-.6.6-.2 1.7.7 1.7H17m0 0a2 2 0 100 4 2 2 0 000-4zm-8 2a2 2 0 11-4 0 2 2 0 014 0z" /></svg>
                        <span class="sidebar-label">{{ __('Snack Cart Sessions') }}</span>
                    </a>
                @endcan

                @can('view pre-order-sessions')
                    <a href="{{ route('pre-order-sessions.index') }}"
                       @click="open = false"
                       title="{{ __('Pre-Order Sessions') }}"
                       @if (request()->routeIs('pre-order-sessions.*')) aria-current="page" @endif
                       class="sidebar-link flex items-center gap-3 rounded-lg px-3 py-2.5 text-sm font-medium transition {{ request()->routeIs('pre-order-sessions.*') ? 'bg-accent text-accent-on shadow-sm' : 'text-gray-600 hover:bg-gray-100 hover:text-gray-900 dark:text-gray-300 dark:hover:bg-gray-700 dark:hover:text-white' }}">
                        <svg class="h-5 w-5 flex-shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 11H5m14 0a2 2 0 012 2v6a2 2 0 01-2 2H5a2 2 0 01-2-2v-6a2 2 0 012-2m14 0V9a2 2 0 00-2-2M5 11V9a2 2 0 012-2m0 0V5a2 2 0 012-2h6a2 2 0 012 2v2M7 7h10" /></svg>
                        <span class="sidebar-label">{{ __('Pre-Order Sessions') }}</span>
                    </a>
                @endcan

                @can('view orders')
                    <a href="{{ route('orders.index') }}"
                       @click="open = false"
                       title="{{ __('Orders') }}"
                       @if (request()->routeIs('orders.index')) aria-current="page" @endif
                       class="sidebar-link flex items-center gap-3 rounded-lg px-3 py-2.5 text-sm font-medium transition {{ request()->routeIs('orders.index') ? 'bg-accent text-accent-on shadow-sm' : 'text-gray-600 hover:bg-gray-100 hover:text-gray-900 dark:text-gray-300 dark:hover:bg-gray-700 dark:hover:text-white' }}">
                        <svg class="h-5 w-5 flex-shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16 11V7a4 4 0 00-8 0v4M5 9h14l1 12H4L5 9z" /></svg>
                        <span class="sidebar-label">{{ __('Orders') }}</span>
                    </a>
                @endcan

                @can('view payments')
                    <a href="{{ route('payments.index') }}"
                       @click="open = false"
                       title="{{ __('Payments') }}"
                       @if (request()->routeIs('payments.*')) aria-current="page" @endif
                       class="sidebar-link flex items-center gap-3 rounded-lg px-3 py-2.5 text-sm font-medium transition {{ request()->routeIs('payments.*') ? 'bg-accent text-accent-on shadow-sm' : 'text-gray-600 hover:bg-gray-100 hover:text-gray-900 dark:text-gray-300 dark:hover:bg-gray-700 dark:hover:text-white' }}">
                        <svg class="h-5 w-5 flex-shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 9V7a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2m2 4h10a2 2 0 002-2v-6a2 2 0 00-2-2H9a2 2 0 00-2 2v6a2 2 0 002 2zm7-5a2 2 0 11-4 0 2 2 0 014 0z" /></svg>
                        <span class="sidebar-label">{{ __('Payments') }}</span>
                    </a>
                @endcan
                    </div>
                    </div>
                    </div>
                </div>
            @endcanany

            {{-- Catalog --}}
            @canany(['view dishes', 'request dishes', 'view payment-methods', 'view discounts'])
                <div class="pt-3" data-nav-group="catalog" @if (request()->routeIs('dishes.*', 'dish-requests.*', 'payment-methods.*', 'discounts.*')) data-has-active @endif>
                    <div class="nav-group-panel space-y-1">
                    {{-- The title is a button: it folds the group (state: html[data-nav-closed], kept in
                         localStorage, see layouts/app.blade.php). The icon rail has no room for it, so a
                         thin rule marks the group there and its links always show. --}}
                    <button type="button" @click="toggleGroup('catalog')" aria-expanded="true" aria-controls="nav-group-catalog" aria-label="{{ __('Catalog') }}"
                            class="nav-group-title group flex w-full items-center justify-between rounded-lg px-3 py-2.5 text-left text-sm font-medium text-gray-800 transition hover:bg-gray-100 focus:outline-none focus-visible:ring-2 focus-visible:ring-gray-300 dark:text-gray-100 dark:hover:bg-gray-700">
                        <span class="flex min-w-0 items-center gap-3">
                            <svg class="h-5 w-5 flex-shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2H6a2 2 0 01-2-2V6zM14 6a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2h-2a2 2 0 01-2-2V6zM4 16a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2H6a2 2 0 01-2-2v-2zM14 16a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2h-2a2 2 0 01-2-2v-2z" /></svg>
                            <span class="truncate">{{ __('Catalog') }}</span>
                        </span>
                        <svg class="nav-chevron h-4 w-4 flex-shrink-0 text-gray-400 dark:text-gray-500" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m19 9-7 7-7-7" /></svg>
                    </button>
                    <hr class="sidebar-rule mx-3 hidden border-gray-100 dark:border-gray-700">
                    <div id="nav-group-catalog" class="nav-group-items">
                    <div class="nav-group-inner nav-tree space-y-1" data-title="{{ __('Catalog') }}">
                @can('view dishes')
                    <a href="{{ route('dishes.index') }}"
                       @click="open = false"
                       title="{{ __('Dish Masterlist') }}"
                       @if (request()->routeIs('dishes.*')) aria-current="page" @endif
                       class="sidebar-link flex items-center gap-3 rounded-lg px-3 py-2.5 text-sm font-medium transition {{ request()->routeIs('dishes.*') ? 'bg-accent text-accent-on shadow-sm' : 'text-gray-600 hover:bg-gray-100 hover:text-gray-900 dark:text-gray-300 dark:hover:bg-gray-700 dark:hover:text-white' }}">
                        <svg class="h-5 w-5 flex-shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-8l-4-4m0 0L8 8m4-4v12" /></svg>
                        <span class="sidebar-label">{{ __('Dish Masterlist') }}</span>
                    </a>
                @endcan

                @can('request dishes')
                    <a href="{{ route('dish-requests.index') }}"
                       @click="open = false"
                       title="{{ __('Dish Requests') }}"
                       @if (request()->routeIs('dish-requests.*')) aria-current="page" @endif
                       class="sidebar-link flex items-center gap-3 rounded-lg px-3 py-2.5 text-sm font-medium transition {{ request()->routeIs('dish-requests.*') ? 'bg-accent text-accent-on shadow-sm' : 'text-gray-600 hover:bg-gray-100 hover:text-gray-900 dark:text-gray-300 dark:hover:bg-gray-700 dark:hover:text-white' }}">
                        <svg class="h-5 w-5 flex-shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v6m3-3H9m12 0a9 9 0 11-18 0 9 9 0 0118 0z" /></svg>
                        <span class="sidebar-label">{{ __('Dish Requests') }}</span>
                    </a>
                @endcan

                @can('view payment-methods')
                    <a href="{{ route('payment-methods.index') }}"
                       @click="open = false"
                       title="{{ __('Payment Methods') }}"
                       @if (request()->routeIs('payment-methods.*')) aria-current="page" @endif
                       class="sidebar-link flex items-center gap-3 rounded-lg px-3 py-2.5 text-sm font-medium transition {{ request()->routeIs('payment-methods.*') ? 'bg-accent text-accent-on shadow-sm' : 'text-gray-600 hover:bg-gray-100 hover:text-gray-900 dark:text-gray-300 dark:hover:bg-gray-700 dark:hover:text-white' }}">
                        <svg class="h-5 w-5 flex-shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 10h18M7 15h1m4 0h1m-7 4h12a3 3 0 003-3V8a3 3 0 00-3-3H6a3 3 0 00-3 3v8a3 3 0 003 3z" /></svg>
                        <span class="sidebar-label">{{ __('Payment Methods') }}</span>
                    </a>
                @endcan

                @can('view discounts')
                    <a href="{{ route('discounts.index') }}"
                       @click="open = false"
                       title="{{ __('Discounts') }}"
                       @if (request()->routeIs('discounts.*')) aria-current="page" @endif
                       class="sidebar-link flex items-center gap-3 rounded-lg px-3 py-2.5 text-sm font-medium transition {{ request()->routeIs('discounts.*') ? 'bg-accent text-accent-on shadow-sm' : 'text-gray-600 hover:bg-gray-100 hover:text-gray-900 dark:text-gray-300 dark:hover:bg-gray-700 dark:hover:text-white' }}">
                        <svg class="h-5 w-5 flex-shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 14.25l6-6m4.5-3.493V21.75l-3.75-1.5-3.75 1.5-3.75-1.5-3.75 1.5V4.757c0-1.108.806-2.057 1.907-2.185a48.507 48.507 0 0111.186 0c1.1.128 1.907 1.077 1.907 2.185zM9.75 9h.008v.008H9.75V9zm.375 0a.375.375 0 11-.75 0 .375.375 0 01.75 0zm4.125 4.5h.008v.008h-.008V13.5zm.375 0a.375.375 0 11-.75 0 .375.375 0 01.75 0z" /></svg>
                        <span class="sidebar-label">{{ __('Discounts') }}</span>
                    </a>
                @endcan
                    </div>
                    </div>
                    </div>
                </div>
            @endcanany

            {{-- Access --}}
            @canany(['view roles', 'view users', 'view companies', 'view settings', 'view audit-logs', 'send announcements'])
                <div class="pt-3" data-nav-group="access" @if (request()->routeIs('roles.*', 'users.*', 'companies.*', 'settings.*', 'audit-logs.*', 'announcements.*')) data-has-active @endif>
                    <div class="nav-group-panel space-y-1">
                    {{-- The title is a button: it folds the group (state: html[data-nav-closed], kept in
                         localStorage, see layouts/app.blade.php). The icon rail has no room for it, so a
                         thin rule marks the group there and its links always show. --}}
                    <button type="button" @click="toggleGroup('access')" aria-expanded="true" aria-controls="nav-group-access" aria-label="{{ __('Access') }}"
                            class="nav-group-title group flex w-full items-center justify-between rounded-lg px-3 py-2.5 text-left text-sm font-medium text-gray-800 transition hover:bg-gray-100 focus:outline-none focus-visible:ring-2 focus-visible:ring-gray-300 dark:text-gray-100 dark:hover:bg-gray-700">
                        <span class="flex min-w-0 items-center gap-3">
                            <svg class="h-5 w-5 flex-shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z" /></svg>
                            <span class="truncate">{{ __('Access') }}</span>
                        </span>
                        <svg class="nav-chevron h-4 w-4 flex-shrink-0 text-gray-400 dark:text-gray-500" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m19 9-7 7-7-7" /></svg>
                    </button>
                    <hr class="sidebar-rule mx-3 hidden border-gray-100 dark:border-gray-700">
                    <div id="nav-group-access" class="nav-group-items">
                    <div class="nav-group-inner nav-tree space-y-1" data-title="{{ __('Access') }}">
                @can('view roles')
                    <a href="{{ route('roles.index') }}"
                       @click="open = false"
                       title="{{ __('Roles') }}"
                       @if (request()->routeIs('roles.*')) aria-current="page" @endif
                       class="sidebar-link flex items-center gap-3 rounded-lg px-3 py-2.5 text-sm font-medium transition {{ request()->routeIs('roles.*') ? 'bg-accent text-accent-on shadow-sm' : 'text-gray-600 hover:bg-gray-100 hover:text-gray-900 dark:text-gray-300 dark:hover:bg-gray-700 dark:hover:text-white' }}">
                        <svg class="h-5 w-5 flex-shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12.75 11.25 15 15 9.75m-3-7.036A11.959 11.959 0 0 1 3.598 6 11.99 11.99 0 0 0 3 9.749c0 5.592 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.31-.21-2.571-.598-3.751h-.152c-3.196 0-6.1-1.248-8.25-3.285Z" /></svg>
                        <span class="sidebar-label">{{ __('Roles') }}</span>
                    </a>
                @endcan

                @can('view users')
                    <a href="{{ route('users.index') }}"
                       @click="open = false"
                       title="{{ __('Users') }}"
                       @if (request()->routeIs('users.*')) aria-current="page" @endif
                       class="sidebar-link flex items-center gap-3 rounded-lg px-3 py-2.5 text-sm font-medium transition {{ request()->routeIs('users.*') ? 'bg-accent text-accent-on shadow-sm' : 'text-gray-600 hover:bg-gray-100 hover:text-gray-900 dark:text-gray-300 dark:hover:bg-gray-700 dark:hover:text-white' }}">
                        <svg class="h-5 w-5 flex-shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19.128a9.38 9.38 0 0 0 2.625.372 9.337 9.337 0 0 0 4.121-.952 4.125 4.125 0 0 0-7.533-2.493M15 19.128v-.003c0-1.113-.285-2.16-.786-3.07M15 19.128v.106A12.318 12.318 0 0 1 8.624 21c-2.331 0-4.512-.645-6.374-1.766l-.001-.109a6.375 6.375 0 0 1 11.964-3.07M12 6.375a3.375 3.375 0 1 1-6.75 0 3.375 3.375 0 0 1 6.75 0Zm8.25 2.25a2.625 2.625 0 1 1-5.25 0 2.625 2.625 0 0 1 5.25 0Z" /></svg>
                        <span class="sidebar-label">{{ __('Users') }}</span>
                    </a>
                @endcan

                @can('view companies')
                    <a href="{{ route('companies.index') }}"
                       @click="open = false"
                       title="{{ __('Companies') }}"
                       @if (request()->routeIs('companies.*')) aria-current="page" @endif
                       class="sidebar-link flex items-center gap-3 rounded-lg px-3 py-2.5 text-sm font-medium transition {{ request()->routeIs('companies.*') ? 'bg-accent text-accent-on shadow-sm' : 'text-gray-600 hover:bg-gray-100 hover:text-gray-900 dark:text-gray-300 dark:hover:bg-gray-700 dark:hover:text-white' }}">
                        <svg class="h-5 w-5 flex-shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3.75 21h16.5M4.5 3h15M5.25 3v18m13.5-18v18M9 6.75h1.5m-1.5 3h1.5m-1.5 3h1.5m3-6H15m-1.5 3H15m-1.5 3H15M9 21v-3.375c0-.621.504-1.125 1.125-1.125h3.75c.621 0 1.125.504 1.125 1.125V21" /></svg>
                        <span class="sidebar-label">{{ __('Companies') }}</span>
                    </a>
                @endcan

                @can('send announcements')
                    <a href="{{ route('announcements.index') }}"
                       @click="open = false"
                       title="{{ __('Announcements') }}"
                       @if (request()->routeIs('announcements.*')) aria-current="page" @endif
                       class="sidebar-link flex items-center gap-3 rounded-lg px-3 py-2.5 text-sm font-medium transition {{ request()->routeIs('announcements.*') ? 'bg-accent text-accent-on shadow-sm' : 'text-gray-600 hover:bg-gray-100 hover:text-gray-900 dark:text-gray-300 dark:hover:bg-gray-700 dark:hover:text-white' }}">
                        <svg class="h-5 w-5 flex-shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5.882V19.24a1.76 1.76 0 01-3.417.592l-2.147-6.15M18 13a3 3 0 100-6M5.436 13.683A4.001 4.001 0 017 6h1.832c4.1 0 7.625-1.234 9.168-3v14c-1.543-1.766-5.067-3-9.168-3H7a3.988 3.988 0 01-1.564-.317z" /></svg>
                        <span class="sidebar-label">{{ __('Announcements') }}</span>
                    </a>
                @endcan

                @can('view settings')
                    <a href="{{ route('settings.index') }}"
                       @click="open = false"
                       title="{{ __('System Configuration') }}"
                       @if (request()->routeIs('settings.*')) aria-current="page" @endif
                       class="sidebar-link flex items-center gap-3 rounded-lg px-3 py-2.5 text-sm font-medium transition {{ request()->routeIs('settings.*') ? 'bg-accent text-accent-on shadow-sm' : 'text-gray-600 hover:bg-gray-100 hover:text-gray-900 dark:text-gray-300 dark:hover:bg-gray-700 dark:hover:text-white' }}">
                        <svg class="h-5 w-5 flex-shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.065 2.572c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 00-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 00-2.572 1.065c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 00-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 00-1.065-2.572c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 001.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065z" /><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z" /></svg>
                        <span class="sidebar-label">{{ __('System Configuration') }}</span>
                    </a>
                @endcan

                @can('view audit-logs')
                    <a href="{{ route('audit-logs.index') }}"
                       @click="open = false"
                       title="{{ __('Audit Trail') }}"
                       @if (request()->routeIs('audit-logs.*')) aria-current="page" @endif
                       class="sidebar-link flex items-center gap-3 rounded-lg px-3 py-2.5 text-sm font-medium transition {{ request()->routeIs('audit-logs.*') ? 'bg-accent text-accent-on shadow-sm' : 'text-gray-600 hover:bg-gray-100 hover:text-gray-900 dark:text-gray-300 dark:hover:bg-gray-700 dark:hover:text-white' }}">
                        <svg class="h-5 w-5 flex-shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19.5 14.25v-2.625a3.375 3.375 0 0 0-3.375-3.375h-1.5A1.125 1.125 0 0 1 13.5 7.125v-1.5a3.375 3.375 0 0 0-3.375-3.375H8.25m0 12.75h7.5m-7.5 3H12M10.5 2.25H5.625c-.621 0-1.125.504-1.125 1.125v17.25c0 .621.504 1.125 1.125 1.125h12.75c.621 0 1.125-.504 1.125-1.125V11.25a9 9 0 0 0-9-9Z" /></svg>
                        <span class="sidebar-label">{{ __('Audit Trail') }}</span>
                    </a>
                @endcan
                    </div>
                    </div>
                    </div>
                </div>
            @endcanany
        </nav>

        {{-- Runs right here, before the first paint: the group that holds the page you are on is
             always opened on arrival (a folded group would hide the highlighted link), without
             touching what is stored; then every header says whether its group is open. --}}
        <script>
            (function () {
                var root = document.documentElement;
                var closed = (root.getAttribute('data-nav-closed') || '').split(' ').filter(Boolean);

                document.querySelectorAll('[data-nav-group]').forEach(function (group) {
                    var key = group.getAttribute('data-nav-group');

                    if (group.hasAttribute('data-has-active')) {
                        closed = closed.filter(function (item) { return item !== key; });
                    }
                });

                if (closed.length) {
                    root.setAttribute('data-nav-closed', closed.join(' '));
                } else {
                    root.removeAttribute('data-nav-closed');
                }

                document.querySelectorAll('[data-nav-group]').forEach(function (group) {
                    var header = group.querySelector('button[aria-controls]');

                    if (header) {
                        header.setAttribute('aria-expanded', closed.indexOf(group.getAttribute('data-nav-group')) === -1 ? 'true' : 'false');
                    }
                });
            })();
        </script>

        </div>
    </div>
</aside>

{{-- Phones, Customer only: the same pages one thumb away. app.css makes room for the bar and drops
     the hamburger when the drawer would hold nothing more. soft-nav.js keeps the highlight right. --}}
@if ($flatOrdering)
    <nav id="bottom-nav" data-soft-nav aria-label="{{ __('Quick navigation') }}"
         class="fixed inset-x-0 bottom-0 z-30 flex h-[calc(4rem+env(safe-area-inset-bottom))] items-stretch gap-0.5 border-t border-gray-200 bg-white px-1 pb-[env(safe-area-inset-bottom)] dark:border-gray-700 dark:bg-gray-900 lg:hidden">
        @foreach (array_merge([[null, 'dashboard', 'dashboard', __('Dashboard'), 'M3 12l2-2m0 0l7-7 7 7M5 10v10a1 1 0 001 1h3m10-11l2 2m-2-2v10a1 1 0 01-1 1h-3m-6 0a1 1 0 001-1v-4a1 1 0 011-1h2a1 1 0 011 1v4a1 1 0 011 1m-6 0h6']], $orderingLinks) as [$permission, $route, $pattern, $label, $icon])
            @if ($permission === null || auth()->user()->canAny((array) $permission))
                <a href="{{ route($route) }}"
                   @if (request()->routeIs($pattern)) aria-current="page" @endif
                   class="my-1 flex min-w-0 flex-1 flex-col items-center justify-center gap-0.5 rounded-lg text-center text-[length:clamp(0.5625rem,2.8vw,0.6875rem)] font-medium leading-tight tracking-tight transition {{ request()->routeIs($pattern) ? 'bg-accent text-accent-on shadow-sm' : 'text-gray-600 dark:text-gray-300' }}">
                    <svg class="h-5 w-5 flex-shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="{{ $icon }}" /></svg>
                    <span class="whitespace-nowrap">{{ $label }}</span>
                </a>
            @endif
        @endforeach
    </nav>
@endif
