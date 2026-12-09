<x-app-layout>
    <x-slot name="header">
        <x-page-header title="{{ __('Dish Requests') }}" :action-label="__('Request Dish')" action-id="request-dish" />
    </x-slot>

    @php
        $label = 'block text-sm font-medium text-gray-700 dark:text-gray-300';
        $input = 'block w-full rounded-xl border border-gray-200 bg-gray-50 px-3.5 py-2.5 text-sm leading-5 text-gray-900 placeholder-gray-400 transition focus:border-gray-900 focus:bg-white focus:outline-none focus:ring-4 focus:ring-gray-200 dark:border-gray-600 dark:bg-gray-700/60 dark:text-white dark:placeholder-gray-400 dark:focus:border-gray-300 dark:focus:bg-gray-700 dark:focus:ring-gray-600';
        $submitButton = 'rounded-full bg-indigo-600 px-5 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:bg-indigo-700 focus:outline-none focus:ring-4 focus:ring-gray-300 dark:focus:ring-gray-600';
    @endphp

    {{-- What was asked, newest first; filled by resources/js/pages/dish-requests.js. --}}
    <div class="container mx-auto max-w-7xl px-4 py-6 sm:px-6 lg:px-8">
        <div class="rounded-2xl border border-gray-200 bg-white px-5 py-1 shadow-card dark:border-gray-700 dark:bg-gray-800">
            <ul id="request-dish-list" class="divide-y divide-gray-100 dark:divide-gray-700"
                data-url="{{ route('dish-requests.index') }}"
                data-empty="{{ __('No requests yet.') }}"
                data-pending="{{ __('Pending') }}"
                data-approved="{{ __('Approved') }}"
                data-cancel="{{ __('Cancel request') }}"></ul>
        </div>
    </div>

    {{-- Ask for a dish the item list does not have. --}}
    <x-ui.drawer name="request-dish-drawer" placement="right" size="lg">
        <div class="flex items-center justify-between border-b border-gray-100 px-6 py-4 dark:border-gray-700">
            <h3 class="text-lg font-semibold text-gray-900 dark:text-white">{{ __('Request Dish') }}</h3>
            <button type="button"
                    class="rounded-full border border-gray-200 p-2.5 text-gray-500 transition hover:bg-gray-100 dark:border-gray-600 hover:text-gray-900 focus:outline-none focus:ring-4 focus:ring-gray-200 dark:text-gray-400 dark:hover:bg-gray-700 dark:hover:text-white"
                    x-on:click="show = false">
                <span class="sr-only">{{ __('Close') }}</span>
                <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M18 6L6 18M6 6l12 12" />
                </svg>
            </button>
        </div>

        <div class="flex-1 overflow-y-auto p-6">
            <div id="request-dish-errors" class="mb-4 hidden rounded-lg bg-red-50 p-3 text-sm text-red-700 dark:bg-red-900/30 dark:text-red-300"></div>

            <form id="request-dish-form" method="POST" action="{{ route('dish-requests.store') }}" enctype="multipart/form-data" class="space-y-5"
                  data-drawer="request-dish-drawer" data-loading-label="{{ __('Sending...') }}">
                @csrf
                <div>
                    <label for="request-dish-type" class="{{ $label }}">{{ __('Dish Types') }}</label>
                    <div class="mt-1">
                        <x-ui.type-picker id="request-dish-type" :types="$dishTypes" />
                    </div>
                </div>
                <div>
                    <label for="request-dish-name" class="{{ $label }}">{{ __('Dish Name') }}</label>
                    <input type="text" name="dish_name" id="request-dish-name" required maxlength="255"
                           class="{{ $input }} mt-1" placeholder="{{ __('Enter dish name') }}">
                </div>
                <div>
                    <label for="request-description" class="{{ $label }}">{{ __('Description') }}</label>
                    <textarea name="description" id="request-description" rows="3" maxlength="255" class="{{ $input }} mt-1"
                              placeholder="{{ __('Enter description') }}"></textarea>
                </div>
                <div class="grid gap-5 sm:grid-cols-2">
                    <div>
                        <label for="request-price" class="{{ $label }}">{{ __('Price') }}</label>
                        <div class="relative mt-1">
                            <span class="pointer-events-none absolute inset-y-0 left-0 flex items-center pl-3 text-gray-500 dark:text-gray-400">₱</span>
                            <input type="number" name="price" id="request-price" step="0.01" min="0.01" required
                                   class="{{ $input }} pl-8" placeholder="0.00">
                        </div>
                    </div>
                    <div>
                        <label for="request-calories" class="{{ $label }}">{{ __('Calories') }}</label>
                        <input type="number" name="calories" id="request-calories" min="0" class="{{ $input }} mt-1" placeholder="{{ __('Calories') }}">
                    </div>
                </div>
                <div>
                    <label for="request-image" class="{{ $label }}">{{ __('Image') }}</label>
                    <input type="file" name="image" id="request-image" accept="image/*"
                           class="mt-1 block w-full cursor-pointer rounded-xl border border-gray-200 bg-gray-50 text-sm text-gray-700 file:mr-4 file:cursor-pointer file:border-0 file:bg-gray-200 file:px-4 file:py-2.5 file:text-sm file:font-medium file:text-gray-700 hover:file:bg-gray-300 focus:outline-none focus:ring-4 focus:ring-gray-200 dark:border-gray-600 dark:bg-gray-700/60 dark:text-gray-200 dark:file:bg-gray-600 dark:file:text-gray-100 dark:hover:file:bg-gray-500 dark:focus:ring-gray-600">
                    <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ __('PNG, JPG or WebP, up to 2 MB') }}</p>
                </div>
                <div>
                    <span class="{{ $label }}">{{ __('Rice') }}</span>
                    <div class="mt-2">
                        <x-ui.toggle name="includes_rice" id="request-includes_rice" :on-label="__('Comes with rice')" :off-label="__('No rice')" />
                    </div>
                </div>
                <div>
                    <label for="request-dish-notes" class="{{ $label }}">{{ __('Notes') }}</label>
                    <textarea name="notes" id="request-dish-notes" rows="3" maxlength="500" class="{{ $input }} mt-1"
                              placeholder="{{ __('Anything the person adding it should know') }}"></textarea>
                </div>
                <div class="flex justify-end">
                    <button type="submit" id="request-dish-submit" data-loading-label="{{ __('Sending...') }}" class="{{ $submitButton }}">{{ __('Send request') }}</button>
                </div>
            </form>
        </div>
    </x-ui.drawer>

    @push('scripts')
        <x-page-module name="dish-requests" />
    @endpush
</x-app-layout>
