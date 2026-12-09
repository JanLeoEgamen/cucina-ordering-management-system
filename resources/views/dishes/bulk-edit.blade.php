<x-app-layout>
    <x-slot name="header">
        <x-page-header title="{{ __('Bulk edit dishes') }}">
            <a href="{{ route('dishes.index') }}"
               class="inline-flex items-center rounded-full border border-gray-200 bg-white px-4 py-2.5 text-sm font-medium text-gray-700 transition hover:bg-gray-50 focus:outline-none focus:ring-4 focus:ring-gray-200 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-200 dark:hover:bg-gray-600">
                {{ __('Back to Dish Masterlist') }}
            </a>
        </x-page-header>
    </x-slot>

    @php
        $input = 'block w-full rounded-xl border border-gray-200 bg-gray-50 px-3 py-2.5 text-sm leading-5 text-gray-900 placeholder-gray-400 focus:border-gray-900 focus:bg-white focus:outline-none focus:ring-4 focus:ring-gray-200 dark:border-gray-600 dark:bg-gray-700/60 dark:text-white dark:focus:border-gray-300 dark:focus:ring-gray-600';
        $checkbox = 'h-4 w-4 rounded border-gray-300 text-indigo-600 focus:ring-indigo-500 dark:border-gray-500 dark:bg-gray-700';
        $secondary = 'rounded-full border border-gray-200 bg-white px-5 py-2.5 text-sm font-medium text-gray-700 transition hover:bg-gray-50 focus:outline-none focus:ring-4 focus:ring-gray-200 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-200 dark:hover:bg-gray-600';
        // One row per dish: columns from lg up, stacked with their labels below it.
        $grid = 'grid grid-cols-2 gap-3 px-4 py-3 lg:grid-cols-[1.25rem_3.5rem_minmax(0,1.3fr)_5.5rem_minmax(0,1.3fr)_7rem_6rem_3rem_minmax(0,1.5fr)] lg:items-center';
        $label = 'mb-1 block text-xs font-medium text-gray-500 lg:sr-only dark:text-gray-400';
    @endphp

    <div class="container mx-auto max-w-7xl px-4 py-6 sm:px-6 lg:px-8">
        <div id="bulk-edit" class="rounded-2xl border border-gray-200 bg-white shadow-card dark:border-gray-700 dark:bg-gray-800"
             data-save-url="{{ route('dishes.bulk-edit.save') }}">
            <div class="flex flex-wrap items-center gap-3 border-b border-gray-100 p-4 dark:border-gray-700">
                <input type="search" id="bulk-search" placeholder="{{ __('Search…') }}" aria-label="{{ __('Search dishes') }}" class="{{ $input }} sm:!w-64">
                <label class="flex items-center gap-2 text-sm text-gray-700 dark:text-gray-200">
                    <input type="checkbox" id="bulk-only-needs" class="{{ $checkbox }}" @checked($needsDetails > 0)>
                    <span>{{ __('Only need details') }} (<span id="bulk-needs-count">{{ $needsDetails }}</span>)</span>
                </label>

                {{-- Set the same thing on every ticked dish. --}}
                <div class="flex flex-wrap items-center gap-2 sm:ml-auto">
                    <span class="text-sm text-gray-500 dark:text-gray-400"><span id="bulk-ticked">0</span> {{ __('ticked') }}</span>
                    <div class="w-44">
                        <select id="bulk-set-types" multiple aria-label="{{ __('Set types') }}"
                                data-placeholder="{{ __('Set types') }}" data-count-label="{{ __('{n} types') }}">
                            @foreach ($dishTypes as $type)
                                <option value="{{ $type->dish_type_id }}">{{ $type->type_name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="w-36">
                        <select id="bulk-set-rice" aria-label="{{ __('Set rice') }}">
                            <option value="">{{ __('Set rice') }}</option>
                            <option value="1">{{ __('Comes with rice') }}</option>
                            <option value="0">{{ __('No rice') }}</option>
                        </select>
                    </div>
                    <button type="button" id="bulk-apply" class="{{ $secondary }}">{{ __('Apply') }}</button>
                </div>
            </div>

            <p class="px-4 pt-3 text-xs text-gray-500 dark:text-gray-400">{{ __('Dish name and status come from the item list (Sync) and cannot be edited here.') }}</p>

            <div id="bulk-errors" role="alert" class="m-4 hidden rounded-lg bg-red-50 p-3 text-sm text-red-700 dark:bg-red-900/30 dark:text-red-300"></div>

            <div class="{{ $grid }} border-b border-gray-100 text-[11px] font-semibold uppercase tracking-wider text-gray-500 dark:border-gray-700 dark:text-gray-400">
                <input type="checkbox" id="bulk-tick-all" class="{{ $checkbox }}" aria-label="{{ __('Tick all shown dishes') }}">
                <span class="hidden lg:block">{{ __('Picture') }}</span>
                <span class="hidden lg:block">{{ __('Dish Name') }}</span>
                <span class="hidden lg:block">{{ __('Status') }}</span>
                <span class="hidden lg:block">{{ __('Dish Types') }} *</span>
                <span class="hidden lg:block">{{ __('Price') }} *</span>
                <span class="hidden lg:block">{{ __('Calories') }}</span>
                <span class="hidden lg:block">{{ __('Rice') }}</span>
                <span class="hidden lg:block">{{ __('Description') }}</span>
            </div>

            {{-- A POST form so that leaving with unsaved changes asks first (ui/unsaved-guard.js). --}}
            <form id="bulk-edit-form" method="POST" action="{{ route('dishes.bulk-edit.save') }}" novalidate>
                @csrf
                <ul class="divide-y divide-gray-100 dark:divide-gray-700">
                    @foreach ($dishes as $dish)
                        @php
                            $detail = $details[$dish->dish_id];
                            $own = collect($dish->dish_types)->pluck('type_name', 'dish_type_id');
                            // A type that was turned off stays pickable on the dish that already has it.
                            $options = $dishTypes->pluck('type_name', 'dish_type_id')->union($own);
                        @endphp
                        <li data-row data-id="{{ $dish->dish_id }}" data-name="{{ mb_strtolower($dish->dish_name) }}"
                            data-needs="{{ \App\Models\Dish::needsDetails($dish) ? 1 : 0 }}"
                            data-image-url="{{ route('dishes.image', $dish->dish_id) }}"
                            class="{{ $grid }} data-[dirty=true]:bg-indigo-50 dark:data-[dirty=true]:bg-indigo-900/20">
                            <input type="checkbox" data-tick class="{{ $checkbox }} self-center" aria-label="{{ __('Tick :name', ['name' => $dish->dish_name]) }}">

                            <label class="relative flex h-14 w-14 cursor-pointer items-center justify-center overflow-hidden rounded-lg border border-dashed border-gray-300 bg-gray-50 text-xl text-gray-400 focus-within:ring-4 focus-within:ring-gray-200 hover:border-gray-500 dark:border-gray-600 dark:bg-gray-700">
                                <span aria-hidden="true">+</span>
                                <img data-preview src="{{ $dish->image }}" alt="" onerror="this.classList.add('hidden')" class="absolute inset-0 h-full w-full object-cover {{ $dish->image ? '' : 'hidden' }}">
                                <input type="file" data-field="image" accept="image/jpeg,image/png,image/gif,image/webp" class="sr-only"
                                       aria-label="{{ __('Picture of :name', ['name' => $dish->dish_name]) }}">
                            </label>

                            {{-- Name and status are the item list's (Sync): shown, never editable. --}}
                            <p class="text-sm font-medium text-gray-900 dark:text-white">{{ $dish->dish_name }}</p>

                            <div class="col-start-2 lg:col-start-auto">{!! $badges[(int) $dish->is_active] !!}</div>

                            <div class="col-span-2 min-w-0 lg:col-span-1">
                                <span class="{{ $label }}">{{ __('Dish Types') }} *</span>
                                <select data-field="types" multiple aria-label="{{ __('Dish types of :name', ['name' => $dish->dish_name]) }}"
                                        data-placeholder="{{ __('Pick types') }}" data-count-label="{{ __('{n} types') }}">
                                    @foreach ($options as $id => $name)
                                        <option value="{{ $id }}" @selected($own->has($id))>{{ $name }}</option>
                                    @endforeach
                                </select>
                            </div>

                            <label>
                                <span class="{{ $label }}">{{ __('Price') }} *</span>
                                <input type="number" data-field="price" step="0.01" min="0.01" placeholder="0.00" class="{{ $input }}"
                                       value="{{ (float) $detail['price'] > 0 ? $detail['price'] : '' }}">
                            </label>

                            <label>
                                <span class="{{ $label }}">{{ __('Calories') }}</span>
                                <input type="number" data-field="calories" min="0" class="{{ $input }}" value="{{ $detail['calories'] }}">
                            </label>

                            <label class="flex items-center gap-2">
                                <input type="checkbox" data-field="includes_rice" class="{{ $checkbox }}" @checked($detail['includes_rice'])>
                                <span class="text-xs text-gray-500 lg:sr-only dark:text-gray-400">{{ __('Comes with rice') }}</span>
                            </label>

                            <label class="col-span-2 lg:col-span-1">
                                <span class="{{ $label }}">{{ __('Description') }}</span>
                                <input type="text" data-field="description" maxlength="255" class="{{ $input }}" value="{{ $detail['description'] }}">
                            </label>

                            <p data-error class="col-span-full hidden text-sm text-red-600 dark:text-red-400"></p>
                        </li>
                    @endforeach
                </ul>

                <p id="bulk-empty" class="hidden p-8 text-center text-sm text-gray-500 dark:text-gray-400">{{ __('No dishes to show.') }}</p>

                <div class="sticky bottom-0 z-20 flex flex-wrap items-center justify-end gap-3 rounded-b-2xl border-t border-gray-100 bg-white px-4 py-3 dark:border-gray-700 dark:bg-gray-800">
                    <span class="mr-auto text-sm text-gray-600 dark:text-gray-300"><span id="bulk-changed">0</span> {{ __('changed') }}</span>
                    <button type="submit" id="bulk-save" data-loading-label="{{ __('Saving...') }}"
                            class="rounded-full bg-indigo-600 px-5 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:bg-indigo-700 focus:outline-none focus:ring-4 focus:ring-gray-300 disabled:opacity-50">
                        {{ __('Save changes') }}
                    </button>
                </div>
            </form>
        </div>
    </div>

    @push('scripts')
        <x-page-module name="dishes-bulk-edit" />
    @endpush
</x-app-layout>
