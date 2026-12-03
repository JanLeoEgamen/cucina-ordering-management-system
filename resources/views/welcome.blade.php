{{--
    The public landing page (WelcomeController). A visitor learns what Cucina is for, whether
    ordering is open right now, and how to start; someone signed in gets their way back in.
    Nothing private is on it: dish names, photos and prices of what is on offer, never stock numbers.
--}}
@php
    $signedIn = auth()->check();
    $primary = 'inline-flex items-center justify-center gap-2 rounded-full bg-accent px-6 py-3 text-sm font-semibold text-accent-on shadow-sm transition hover:bg-accent-hover focus:outline-none focus:ring-4 focus:ring-gray-300 dark:focus:ring-gray-600';
    $outline = 'inline-flex items-center justify-center gap-2 rounded-full border border-gray-300 bg-white px-6 py-3 text-sm font-semibold text-gray-800 transition hover:bg-gray-100 focus:outline-none focus:ring-4 focus:ring-gray-200 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100 dark:hover:bg-gray-700 dark:focus:ring-gray-700';
    // The same two buttons on the ink hero: mist fill, and a white outline.
    $heroPrimary = 'inline-flex items-center justify-center gap-2 rounded-full bg-mist px-6 py-3 text-sm font-semibold text-ink shadow-sm transition hover:bg-white focus:outline-none focus:ring-4 focus:ring-white/30';
    $heroOutline = 'inline-flex items-center justify-center gap-2 rounded-full border border-white/30 px-6 py-3 text-sm font-semibold text-white transition hover:bg-white/10 focus:outline-none focus:ring-4 focus:ring-white/20';

    $window = fn ($session) => substr($session->start_time, 0, 5) . ' – ' . substr($session->end_time, 0, 5);
    $day = fn ($session) => \Illuminate\Support\Carbon::parse($session->order_date)->translatedFormat('D, M j');

    // What is on offer right now, for the preview under the hero: the live Ready-To-Eat Meal Session
    // and the running pre-order session, each only when it has dishes. Prices and photos are
    // public here; stock is not (a dish is either orderable or "Sold out").
    $previews = [];

    if ($menuDishes->isNotEmpty()) {
        $previews[] = [
            'id' => 'menu',
            'link' => __('Menu'),
            'banner' => false,
            'title' => __('On the menu now'),
            'note' => __('Open until :time', ['time' => substr($live->end_time, 0, 5)]),
            'dishes' => $menuDishes,
            'unit' => __('each'),
            'soldOut' => fn ($dish) => $dish->available_stock <= 0,
            'url' => route('menu.index'),
            'cta' => __('Order from the menu'),
            'guestCta' => __('Log in to order'),
            'allowed' => auth()->user()?->can('view menu') ?? false,
        ];
    }

    if ($preOrderDishes->isNotEmpty()) {
        $previews[] = [
            'id' => 'pre-orders',
            'link' => __('Pre-orders'),
            'banner' => true,
            'title' => __('Pre-orders are open'),
            'note' => __('For events and big groups: at least :min plates per order. Open until :time', ['min' => $preOrderLimits['min'], 'time' => substr($preOrder->end_time, 0, 5)]),
            'dishes' => $preOrderDishes,
            'unit' => __('per plate'),
            'soldOut' => fn ($dish) => false,
            'url' => route('pre-order-menu.index'),
            'cta' => __('Pre-order'),
            'guestCta' => __('Log in to pre-order'),
            'allowed' => auth()->user()?->can('view pre-order-menu') ?? false,
        ];
    }
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="motion-safe:scroll-smooth">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="csrf-token" content="{{ csrf_token() }}">
        <meta name="google-site-verification" content="GcdSl2dZ6PgZR1eT6DdnN_dyBjJ-YGS5yEg6_bpFFpw" />
        
        <title>{{ \App\Models\Setting::appName() }} &middot; {{ __('Order fresh, pick up fast') }}</title>
        <meta name="description" content="{{ __('Order from the live menu, pay cash on pickup or online, and follow your order.') }}">

        <!-- Fonts -->
        <link rel="preconnect" href="https://fonts.bunny.net">
        <link href="https://fonts.bunny.net/css?family=figtree:400,500,600,700&display=swap" rel="stylesheet" />

        @include('layouts.theme-script')

        <!-- Scripts -->
        @vite(['resources/css/app.css', 'resources/js/app.js'])
    </head>
    <body class="bg-gray-50 font-sans text-gray-900 antialiased dark:bg-gray-900 dark:text-gray-100">
        <x-public-nav :sections="array_map(fn (array $preview) => ['#' . $preview['id'], $preview['link']], $previews)" />

        <main class="mx-auto max-w-6xl space-y-6 px-4 pb-16 pt-4 sm:px-6 lg:px-8">
            {{-- Hero --}}
            <section class="relative overflow-hidden rounded-3xl bg-hero p-7 text-white shadow-card sm:p-12 lg:p-14 dark:bg-gray-800 dark:ring-1 dark:ring-white/10">
                @if ($collage)
                    {{-- The dishes, scrolling up behind the right side of the hero. The left edge fades out
                         so the headline stays readable, and the order ticket floats over them.
                         Decoration only (the same collage as the sign-in panel). --}}
                    {{-- The collage is FADED OUT WITH A MASK (left edge, top and bottom), not covered with a coat of paint: the
                         hero's background is the theme's gradient, and a solid fade of one colour left a hard seam where
                         it ended. A mask lets the tiles dissolve into whatever is behind them. --}}
                    <div class="pointer-events-none absolute inset-y-0 right-0 hidden w-[62%] overflow-hidden lg:block" aria-hidden="true"
                         style="-webkit-mask-image: linear-gradient(to right, transparent 0%, rgba(0,0,0,.45) 22%, #000 55%); mask-image: linear-gradient(to right, transparent 0%, rgba(0,0,0,.45) 22%, #000 55%);">
                        <div class="absolute inset-0"
                             style="-webkit-mask-image: linear-gradient(to bottom, transparent 0%, #000 18%, #000 82%, transparent 100%); mask-image: linear-gradient(to bottom, transparent 0%, #000 18%, #000 82%, transparent 100%);">
                            <x-ui.dish-collage :columns="$collage" />
                        </div>
                    </div>
                @endif

                <div class="relative z-10 grid items-center gap-10 lg:grid-cols-[minmax(0,1.15fr)_minmax(0,0.85fr)]">
                    <div>
                        {{-- Is ordering open? The live session, else the next one. --}}
                        @if ($live)
                            <p class="inline-flex animate-fade-up items-center gap-2.5 rounded-full border border-white/20 bg-white/10 px-4 py-1.5 text-sm font-medium">
                                <span class="relative flex h-2.5 w-2.5"><span class="absolute inline-flex h-full w-full animate-live-dot rounded-full bg-mist"></span><span class="relative inline-flex h-2.5 w-2.5 rounded-full bg-mist"></span></span>
                                {{ __('Ordering is open') }} <span class="text-white/60">&middot;</span> <span class="tabular-nums">{{ $window($live) }}</span>
                            </p>
                        @elseif ($next)
                            <p class="inline-flex animate-fade-up items-center gap-2.5 rounded-full border border-white/20 bg-white/10 px-4 py-1.5 text-sm font-medium">
                                <span class="h-2.5 w-2.5 rounded-full bg-white/40"></span>
                                {{ __('Next session') }} <span class="text-white/60">&middot;</span> <span class="tabular-nums">{{ $day($next) }}, {{ $window($next) }}</span>
                            </p>
                        @else
                            <p class="inline-flex animate-fade-up items-center gap-2.5 rounded-full border border-white/20 bg-white/10 px-4 py-1.5 text-sm font-medium">
                                <span class="h-2.5 w-2.5 rounded-full bg-white/40"></span>
                                {{ __('No session is open right now') }}
                            </p>
                        @endif

                        <h1 class="mt-6 animate-fade-up text-4xl font-bold leading-[1.1] tracking-tight sm:text-6xl lg:text-7xl" style="animation-delay: 60ms">
                            {{ __('Order fresh,') }}<br>{{ __('pick up fast.') }}
                        </h1>
                        <p class="mt-5 max-w-xl animate-fade-up text-base text-white/70 sm:text-lg" style="animation-delay: 120ms">
                            {{ __(':app serves in ordering sessions. Pick from the live menu while a session is open, pay cash on pickup or online, and follow your order until it is ready.', ['app' => \App\Models\Setting::appName()]) }}
                        </p>

                        <div class="mt-8 flex animate-fade-up flex-wrap gap-3" style="animation-delay: 180ms">
                            @if ($signedIn)
                                @can('view menu')
                                    <a href="{{ route('menu.index') }}" class="{{ $heroPrimary }}">
                                        {{ __('Order from the menu') }}
                                        <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14m-6-6 6 6-6 6" /></svg>
                                    </a>
                                @endcan
                                <a href="{{ route('dashboard') }}" class="{{ $heroOutline }}">{{ __('Open dashboard') }}</a>
                            @else
                                @if (Route::has('register'))
                                    <a href="{{ route('register') }}" class="{{ $heroPrimary }}">
                                        {{ __('Create an account') }}
                                        <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14m-6-6 6 6-6 6" /></svg>
                                    </a>
                                @endif
                                @if ($menuDishes->isNotEmpty())
                                    <a href="#menu" class="{{ $heroOutline }}">{{ __('See what is cooking') }}</a>
                                @else
                                    <a href="{{ route('login') }}" class="{{ $heroOutline }}">{{ __('Log in') }}</a>
                                @endif
                            @endif
                        </div>
                    </div>

                    {{-- An order ticket: the journey of one order, in the app's own status labels. --}}
                    <div class="hidden animate-fade-up lg:block" style="animation-delay: 140ms" aria-hidden="true">
                        <div class="mx-auto max-w-sm rounded-2xl bg-white p-6 text-gray-900 shadow-card-lift dark:bg-gray-900 dark:text-gray-100">
                            <div class="flex items-center justify-between">
                                <p class="text-sm font-semibold">{{ __('Your order') }}</p>
                                <span class="rounded-full bg-gray-100 px-3 py-1 text-xs font-medium text-gray-600 dark:bg-gray-800 dark:text-gray-300">{{ __('Pending') }}</span>
                            </div>

                            <div class="mt-5 space-y-3">
                                @foreach ([72, 54, 63] as $bar)
                                    <div class="flex items-center justify-between gap-4">
                                        <span class="h-3 rounded-full bg-gray-200 dark:bg-gray-700" style="width: {{ $bar }}%"></span>
                                        <span class="h-3 w-10 rounded-full bg-gray-100 dark:bg-gray-800"></span>
                                    </div>
                                @endforeach
                            </div>

                            <ol class="mt-6 space-y-3.5 border-t border-gray-100 pt-5 dark:border-gray-800">
                                @foreach ([[__('Order placed'), true], [__('Payment verified'), true], [__('Ready for pickup'), false]] as [$step, $done])
                                    <li class="flex items-center gap-3 text-sm {{ $done ? 'font-medium' : 'text-gray-400 dark:text-gray-500' }}">
                                        <span class="flex h-5 w-5 items-center justify-center rounded-full {{ $done ? 'bg-accent text-accent-on' : 'border border-gray-300 dark:border-gray-600' }}">
                                            @if ($done)
                                                <svg class="h-3 w-3" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="m4.5 10.5 3.5 3.5 7.5-8" /></svg>
                                            @endif
                                        </span>
                                        {{ $step }}
                                    </li>
                                @endforeach
                            </ol>
                        </div>
                    </div>
                </div>

                @unless ($collage)
                    {{-- Soft rings behind the content, so the hero is not a flat block (the collage does that when there are dishes). --}}
                    <span class="pointer-events-none absolute -right-32 -top-32 h-96 w-96 rounded-full border border-white/10" aria-hidden="true"></span>
                    <span class="pointer-events-none absolute -right-16 -top-16 h-64 w-64 rounded-full border border-white/10" aria-hidden="true"></span>
                @endunless
            </section>

            {{-- What is on offer right now (only while a session has dishes). Looking is public;
                 ordering needs an account, so a visitor's button goes through the menu's login and
                 comes back to the menu afterwards. --}}
            @foreach ($previews as $preview)
                <section id="{{ $preview['id'] }}" aria-labelledby="{{ $preview['id'] }}-title" class="scroll-mt-24 overflow-hidden rounded-2xl bg-white shadow-card dark:bg-gray-800">
                    <div class="flex flex-col gap-4 px-5 pt-5 sm:flex-row sm:items-center sm:justify-between sm:px-6 sm:pt-6 {{ $preview['banner'] ? 'bg-hero pb-5 text-white sm:pb-6 dark:bg-gray-700' : '' }}">
                        <div>
                            <h2 id="{{ $preview['id'] }}-title" class="text-2xl font-bold tracking-tight">{{ $preview['title'] }}</h2>
                            <p class="mt-1 text-sm {{ $preview['banner'] ? 'text-white/70' : 'text-gray-500 dark:text-gray-400' }}">{{ $preview['note'] }}</p>
                        </div>

                        @if ($signedIn)
                            @if ($preview['allowed'])
                                <a href="{{ $preview['url'] }}" class="{{ $preview['banner'] ? $heroPrimary : $primary }} shrink-0 !px-5 !py-2.5">{{ $preview['cta'] }}</a>
                            @endif
                        @else
                            <a href="{{ $preview['url'] }}" class="{{ $preview['banner'] ? $heroPrimary : $primary }} shrink-0 !px-5 !py-2.5">{{ $preview['guestCta'] }}</a>
                        @endif
                    </div>

                    <ul class="flex flex-wrap justify-center gap-3 p-5 sm:p-6">
                        @foreach ($preview['dishes']->take($previewLimit) as $dish)
                            @php($soldOut = $preview['soldOut']($dish))
                            <li data-preview-dish class="w-[calc(50%-0.375rem)] overflow-hidden sm:w-[calc(33.333%-0.5rem)] lg:w-[calc(25%-0.5625rem)] rounded-xl border border-gray-100 dark:border-gray-700 {{ $soldOut ? 'opacity-60' : '' }}">
                                <div class="relative aspect-[4/3] bg-gray-100 dark:bg-gray-700">
                                    <span class="absolute inset-0 flex items-center justify-center text-4xl font-bold text-gray-300 dark:text-gray-500" aria-hidden="true">{{ mb_strtoupper(mb_substr($dish->dish_name, 0, 1)) }}</span>
                                    @if ($dish->image)
                                        <img src="{{ $dish->image }}" alt="" loading="lazy" class="absolute inset-0 h-full w-full object-cover" onerror="this.remove()">
                                    @endif
                                    @if ($soldOut)
                                        <span class="absolute left-2 top-2 rounded-full bg-white px-2.5 py-0.5 text-xs font-semibold text-gray-700 shadow-sm dark:bg-gray-900 dark:text-gray-200">{{ __('Sold out') }}</span>
                                    @endif
                                </div>

                                <div class="p-3">
                                    <h3 class="truncate text-sm font-semibold">{{ $dish->dish_name }}</h3>
                                    <p class="mt-0.5 text-base font-bold tabular-nums">
                                        ₱{{ number_format((float) $dish->price, 2) }}
                                        <span class="text-xs font-normal text-gray-400 dark:text-gray-500">{{ $preview['unit'] }}</span>
                                    </p>
                                </div>
                            </li>
                        @endforeach
                    </ul>

                    @if ($preview['dishes']->count() > $previewLimit)
                        <p class="-mt-2 px-5 pb-5 text-sm text-gray-500 sm:px-6 dark:text-gray-400">{{ __('and :count more on the full menu', ['count' => $preview['dishes']->count() - $previewLimit]) }}</p>
                    @endif
                </section>
            @endforeach

            {{-- Why order here: only things the app really does. --}}
            <section id="why" aria-labelledby="why-title" class="scroll-mt-24 rounded-3xl bg-white px-6 py-10 shadow-card sm:px-10 sm:py-12 dark:bg-gray-800">
                <p class="text-center text-sm font-semibold text-indigo-600 dark:text-indigo-300">{{ __('Why order here') }}</p>
                <h2 id="why-title" class="mt-2 text-center text-2xl font-bold tracking-tight sm:text-3xl">{{ __('Skip the guesswork, enjoy the food') }}</h2>

                <ul class="mt-10 grid gap-8 sm:grid-cols-2 lg:grid-cols-4">
                    @foreach ([
                        [__('See it before you order'), __('While a session is open, its dishes and prices are right on this page.'), 'M2.036 12.322a1.012 1.012 0 010-.639C3.423 7.51 7.36 4.5 12 4.5c4.638 0 8.573 3.007 9.963 7.178.07.207.07.431 0 .639C20.577 16.49 16.64 19.5 12 19.5c-4.638 0-8.573-3.007-9.963-7.178zM15 12a3 3 0 11-6 0 3 3 0 016 0z'],
                        [__('No queueing to order'), __('Order from your phone or computer, then just pick it up.'), 'M10.5 1.5H8.25A2.25 2.25 0 006 3.75v16.5a2.25 2.25 0 002.25 2.25h7.5A2.25 2.25 0 0018 20.25V3.75a2.25 2.25 0 00-2.25-2.25H13.5m-3 0V3h3V1.5m-3 0h3m-3 17.25h3'],
                        [__('Your plates are held'), __('The moment you place an order, its plates are set aside for you.'), 'M9 12.75L11.25 15 15 9.75M21 12a9 9 0 11-18 0 9 9 0 0118 0z'],
                        [__('Know when it is ready'), __('You get a notification when the kitchen says your order is ready for pick up.'), 'M14.857 17.082a23.848 23.848 0 005.454-1.31A8.967 8.967 0 0118 9.75V9A6 6 0 006 9v.75a8.967 8.967 0 01-2.312 6.022c1.733.64 3.56 1.085 5.455 1.31m5.714 0a24.255 24.255 0 01-5.714 0m5.714 0a3 3 0 11-5.714 0'],
                    ] as [$title, $text, $icon])
                        <li class="text-center">
                            <span class="mx-auto flex h-14 w-14 items-center justify-center rounded-2xl bg-indigo-50 text-indigo-600 dark:bg-white/10 dark:text-indigo-300">
                                <svg class="h-7 w-7" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="{{ $icon }}" /></svg>
                            </span>
                            <h3 class="mt-4 text-base font-bold">{{ $title }}</h3>
                            <p class="mx-auto mt-1.5 max-w-[16rem] text-sm leading-relaxed text-gray-500 dark:text-gray-400">{{ $text }}</p>
                        </li>
                    @endforeach
                </ul>
            </section>

            {{-- How ordering works --}}
            <section id="how" aria-labelledby="how-title" class="scroll-mt-24 pt-6">
                <h2 id="how-title" class="mb-8 text-center text-2xl font-bold tracking-tight sm:text-3xl">{{ __('How ordering works') }}</h2>

                <ol class="grid gap-4 sm:grid-cols-3">
                    @foreach ([
                        [__('Pick from the live menu'), __('A session offers a limited stock of dishes for its window. Add what you want; what is gone is gone.'), 'M12 6.253v13m0-13C10.832 5.477 9.246 5 7.5 5S4.168 5.477 3 6.253v13C4.168 18.477 5.754 18 7.5 18s3.332.477 4.5 1.253m0-13C13.168 5.477 14.754 5 16.5 5c1.747 0 3.332.477 4.5 1.253v13C19.832 18.477 18.247 18 16.5 18c-1.746 0-3.332.477-4.5 1.253'],
                        [__('Choose how to pay'), __('Pay cash when you pick up, or pay by e-wallet or bank transfer and attach your proof.'), 'M3 10h18M7 15h1m4 0h1m-7 4h12a3 3 0 003-3V8a3 3 0 00-3-3H6a3 3 0 00-3 3v8a3 3 0 003 3z'],
                        [__('Pick up and track'), __('Follow the order and its payment under My Orders until the kitchen hands it over.'), 'M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-6 9l2 2 4-4'],
                    ] as $index => [$title, $text, $icon])
                        <li class="animate-fade-up rounded-2xl bg-white p-6 shadow-card transition duration-200 hover:-translate-y-0.5 hover:shadow-card-lift dark:bg-gray-800" style="animation-delay: {{ $index * 60 }}ms">
                            <div class="flex items-center justify-between">
                                <span class="flex h-11 w-11 items-center justify-center rounded-full bg-accent text-accent-on">
                                    <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="{{ $icon }}" /></svg>
                                </span>
                                <span class="text-3xl font-bold tabular-nums text-gray-200 dark:text-gray-700">0{{ $index + 1 }}</span>
                            </div>
                            <h3 class="mt-5 text-base font-bold">{{ $title }}</h3>
                            <p class="mt-1.5 text-sm leading-relaxed text-gray-500 dark:text-gray-400">{{ $text }}</p>
                        </li>
                    @endforeach
                </ol>
            </section>

            {{-- Ways to pay, from the methods the kitchen has switched on --}}
            @if ($paymentMethods->isNotEmpty())
                <section class="flex flex-col gap-4 rounded-2xl bg-white p-6 shadow-card sm:flex-row sm:items-center sm:justify-between dark:bg-gray-800">
                    <div>
                        <h2 class="text-base font-bold">{{ __('Ways to pay') }}</h2>
                        <p class="mt-0.5 text-sm text-gray-500 dark:text-gray-400">{{ __('Whatever suits you; every payment is checked before an order is handed over.') }}</p>
                    </div>

                    <ul class="flex flex-wrap gap-2">
                        @foreach ($paymentMethods as $method)
                            <li class="rounded-full border border-gray-200 bg-gray-50 px-4 py-1.5 text-sm font-medium text-gray-700 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-200">{{ $method }}</li>
                        @endforeach
                    </ul>
                </section>
            @endif

            {{-- Closing call to action --}}
            @unless ($signedIn)
                <section class="rounded-3xl bg-hero px-6 py-14 text-center text-white shadow-card dark:bg-gray-800 dark:ring-1 dark:ring-white/10">
                    <h2 class="text-3xl font-bold tracking-tight sm:text-4xl">{{ __('Ready for your first order?') }}</h2>
                    <p class="mx-auto mt-3 max-w-md text-sm text-white/70">{{ __('It takes a minute to sign up, and then the menu is yours to order from.') }}</p>
                    <div class="mt-6 flex flex-wrap justify-center gap-3">
                        @if (Route::has('register'))
                            <a href="{{ route('register') }}" class="{{ $heroPrimary }}">{{ __('Create an account') }}</a>
                        @endif
                        <a href="{{ route('login') }}" class="{{ $heroOutline }}">{{ __('Log in') }}</a>
                    </div>
                </section>
            @endunless
        </main>

        <footer class="border-t border-gray-200 py-6 text-center text-xs text-gray-400 dark:border-gray-800 dark:text-gray-500">
            &copy; {{ date('Y') }} {{ \App\Models\Setting::appName() }}
            <span aria-hidden="true">&middot;</span>
            <a href="{{ route('support') }}" class="underline-offset-4 hover:text-gray-600 hover:underline dark:hover:text-gray-300">{{ __('Help and Support') }}</a>
            <span aria-hidden="true">&middot;</span>
            <a href="{{ route('privacy-policy') }}" class="underline-offset-4 hover:text-gray-600 hover:underline dark:hover:text-gray-300">{{ __('Privacy Policy') }}</a>
            <span aria-hidden="true">&middot;</span>
            <a href="{{ route('terms-of-service') }}" class="underline-offset-4 hover:text-gray-600 hover:underline dark:hover:text-gray-300">{{ __('Terms of Service') }}</a>
        </footer>
    </body>
</html>
