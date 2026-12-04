{{-- Month calendar of the sessions this person may open (resources/js/pages/dashboard-calendar.js). --}}
<div data-calendar-rows="{{ json_encode($rows) }}">
    <h3 class="mb-3 text-sm font-semibold text-gray-500 dark:text-gray-400">{{ __('Session calendar') }}</h3>
    <x-ui.session-calendar />
</div>

@push('scripts')
    <x-page-module name="dashboard-calendar" />
@endpush
