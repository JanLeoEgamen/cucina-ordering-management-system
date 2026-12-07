{{-- The month calendar beside a sessions list, always on show. Filled by resources/js/ui/session-calendar.js
     from the same rows the table holds (so the search box and the status filter apply to it too).
     A session is a chip (its start time) on its day and links to its page. --}}
<div data-session-calendar {{ $attributes->class('relative rounded-2xl border border-gray-200 bg-white p-3 shadow-card dark:border-gray-700 dark:bg-gray-800') }}>
    <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
        <div class="flex items-center gap-2">
            <button type="button" data-cal-nav="prev" aria-label="{{ __('Previous month') }}"
                    class="rounded-lg border border-gray-300 bg-white p-2 text-gray-600 transition hover:bg-gray-100 focus:outline-none focus:ring-2 focus:ring-indigo-300 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-200 dark:hover:bg-gray-600">
                <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m15 6-6 6 6 6" /></svg>
            </button>
            <button type="button" data-cal-nav="today"
                    class="rounded-lg border border-gray-300 bg-white px-3 py-1.5 text-sm font-medium text-gray-700 transition hover:bg-gray-100 focus:outline-none focus:ring-2 focus:ring-indigo-300 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-200 dark:hover:bg-gray-600">{{ __('Today') }}</button>
            <button type="button" data-cal-nav="next" aria-label="{{ __('Next month') }}"
                    class="rounded-lg border border-gray-300 bg-white p-2 text-gray-600 transition hover:bg-gray-100 focus:outline-none focus:ring-2 focus:ring-indigo-300 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-200 dark:hover:bg-gray-600">
                <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m9 6 6 6-6 6" /></svg>
            </button>
        </div>

        <h3 data-calendar-title class="text-base font-semibold text-gray-900 dark:text-white" aria-live="polite"></h3>

        <ul class="flex items-center gap-3 text-xs text-gray-500 dark:text-gray-400" aria-label="{{ __('Status') }}">
            <li class="inline-flex items-center gap-1"><span class="h-2.5 w-2.5 rounded-full bg-blue-400"></span>{{ __('Scheduled') }}</li>
            <li class="inline-flex items-center gap-1"><span class="h-2.5 w-2.5 rounded-full bg-green-500"></span>{{ __('Live') }}</li>
            <li class="inline-flex items-center gap-1"><span class="h-2.5 w-2.5 rounded-full bg-gray-400"></span>{{ __('Ended') }}</li>
        </ul>
    </div>

    <div class="overflow-hidden rounded-lg border border-gray-200 dark:border-gray-700">
        <div data-calendar-weekdays class="grid grid-cols-7 bg-gray-50 text-center text-[11px] font-semibold uppercase text-gray-500 dark:bg-gray-700/50 dark:text-gray-300"></div>
        <div data-calendar-grid class="grid grid-cols-7 gap-px bg-gray-200 dark:bg-gray-700"></div>
    </div>

    {{-- The hovered or focused session's details. --}}
    <div data-calendar-card id="session-calendar-card" role="tooltip"
         class="pointer-events-none absolute z-30 hidden w-72 rounded-xl border border-gray-200 bg-white p-3 text-left text-xs text-gray-600 shadow-lg dark:border-gray-600 dark:bg-gray-900 dark:text-gray-300"></div>
</div>
