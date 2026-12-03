{{-- Import sessions from an Excel file: the same four step wizard as Import dishes
     (resources/js/ui/import-wizard.js, App\Support\SessionImport). --}}
@can('create ' . $kind['resource'])
    @php
        $canUpdate = auth()->user()->can('edit ' . $kind['resource']);
        $canSeeSessions = auth()->user()->can('view ' . $kind['resource']);
        $download = 'inline-flex items-center gap-2 rounded-full px-4 py-2.5 text-sm font-semibold transition focus:outline-none focus:ring-4';
        $downloadMain = $download . ' bg-indigo-600 text-white shadow-sm hover:bg-indigo-700 focus:ring-gray-300 dark:focus:ring-gray-600';
        $downloadSide = $download . ' border border-gray-200 bg-white font-medium text-gray-700 hover:bg-gray-50 focus:ring-gray-200 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-200 dark:hover:bg-gray-600 dark:focus:ring-gray-700';
        $card = 'block h-full rounded-xl border border-gray-200 p-4 text-sm transition peer-checked:border-indigo-600 peer-checked:bg-indigo-50 peer-checked:ring-2 peer-checked:ring-indigo-200 peer-focus-visible:ring-4 peer-focus-visible:ring-gray-300 hover:bg-gray-50 dark:border-gray-700 dark:hover:bg-gray-700/40 dark:peer-checked:bg-indigo-900/20 dark:peer-checked:ring-indigo-900/50';
        $tip = 'list-decimal space-y-1 pl-5 text-xs text-gray-600 dark:text-gray-400';
        $chosen = 'mt-1 text-xs text-gray-500 dark:text-gray-400';
    @endphp

    <x-ui.modal name="import-sessions-modal" size="2xl">
        <div class="border-b border-gray-100 px-6 pb-4 pt-5 dark:border-gray-700">
            <div class="flex items-center justify-between">
                <h3 class="text-lg font-semibold text-gray-900 dark:text-white">{{ __('Import :kind', ['kind' => $kind['label'] . 's']) }}</h3>
                <button type="button"
                        class="rounded-full border border-gray-200 p-2 text-gray-500 transition hover:bg-gray-100 dark:border-gray-600 hover:text-gray-900 focus:outline-none focus:ring-4 focus:ring-gray-200 dark:text-gray-400 dark:hover:bg-gray-700 dark:hover:text-white"
                        x-on:click="show = false">
                    <span class="sr-only">{{ __('Close') }}</span>
                    <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M18 6L6 18M6 6l12 12" />
                    </svg>
                </button>
            </div>

            <ol class="mt-4 flex items-center gap-2 text-xs" aria-label="{{ __('Steps') }}">
                @foreach ([1 => __('What to do'), 2 => __('Template'), 3 => __('Upload'), 4 => __('Review')] as $number => $name)
                    <li data-import-stepper="{{ $number }}" class="flex items-center gap-2 {{ $number < 4 ? 'flex-1' : '' }}">
                        <span data-import-dot class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-gray-200 text-[11px] font-semibold text-gray-600 dark:bg-gray-700 dark:text-gray-300">{{ $number }}</span>
                        <span data-import-name class="hidden font-medium text-gray-500 sm:inline dark:text-gray-400">{{ $name }}</span>
                        @if ($number < 4)
                            <span class="h-px flex-1 bg-gray-200 dark:bg-gray-700" aria-hidden="true"></span>
                        @endif
                    </li>
                @endforeach
            </ol>
        </div>

        <form id="import-sessions-form" method="POST" action="{{ route($kind['resource'] . '.import') }}" enctype="multipart/form-data"
              data-modal="import-sessions-modal"
              data-loading-label="{{ __('Importing...') }}"
              data-checking-label="{{ __('Checking...') }}"
              data-choose-file="{{ __('Choose the Excel file to import.') }}"
              data-failed="{{ __('The file could not be imported. Try again.') }}">
            @csrf
            <input type="hidden" name="preview" value="1">

            <div class="px-6 py-5">
                <section data-import-step="1">
                    <p class="text-sm font-semibold text-gray-900 dark:text-white">{{ __('What do you want to do?') }}</p>

                    <div class="mt-4 grid gap-3">
                        <label class="relative cursor-pointer">
                            <input type="radio" name="mode" value="add" checked class="peer sr-only">
                            <span class="{{ $card }}">
                                <span data-mode-title class="block font-semibold text-gray-900 dark:text-white">{{ __('Add new sessions') }}</span>
                                <span class="mt-0.5 block text-xs text-gray-500 dark:text-gray-400">{{ __('Adds the sessions that are not there yet. One that is already there is skipped, never changed.') }}</span>
                            </span>
                        </label>

                        @if ($canUpdate)
                            <label class="relative cursor-pointer">
                                <input type="radio" name="mode" value="update" class="peer sr-only">
                                <span class="{{ $card }}">
                                    <span data-mode-title class="block font-semibold text-gray-900 dark:text-white">{{ __('Add new and update upcoming sessions') }}</span>
                                    <span class="mt-0.5 block text-xs text-gray-500 dark:text-gray-400">{{ __('Changes upcoming sessions (times, stock, added dishes). Past sessions are never changed, and nothing is removed.') }}</span>
                                </span>
                            </label>
                        @endif
                    </div>
                </section>

                <section data-import-step="2" class="hidden">
                    <p class="text-sm font-semibold text-gray-900 dark:text-white">{{ __('Get your template') }}</p>

                    <div data-import-help="add" class="mt-3 space-y-4">
                        <div class="flex flex-wrap gap-2">
                            <a href="{{ route($kind['resource'] . '.import.template') }}" download class="{{ $downloadMain }}">{{ __('Download blank template') }}</a>
                        </div>
                        <ol class="{{ $tip }}">
                            <li>{{ __('Sheet "Sessions": one row per dish. Pick the date and times once, on the first dish of a session.') }}</li>
                            <li>{{ __('Put its other dishes on the rows below. Leave an empty row before the next session.') }}</li>
                            <li>{{ __('Save it as .xlsx, then continue.') }}</li>
                        </ol>
                    </div>

                    <div data-import-help="update" class="mt-3 hidden space-y-4">
                        <div class="flex flex-wrap gap-2">
                            @if ($canSeeSessions)
                                <a href="{{ route($kind['resource'] . '.import.template', ['current' => 1]) }}" download class="{{ $downloadMain }}">{{ __('Download upcoming sessions') }}</a>
                                <a href="{{ route($kind['resource'] . '.import.template') }}" download class="{{ $downloadSide }}">{{ __('Blank template instead') }}</a>
                            @else
                                <a href="{{ route($kind['resource'] . '.import.template') }}" download class="{{ $downloadMain }}">{{ __('Download blank template') }}</a>
                            @endif
                        </div>
                        <ol class="{{ $tip }}">
                            <li>{{ __('Change the cells you want, or add dishes under a session. The grey ID stays on its first row.') }}</li>
                            <li>{{ __('Total Stock includes the plates already ordered.') }}</li>
                            <li>{{ __('Save it as .xlsx, then continue.') }}</li>
                        </ol>
                    </div>

                    <p class="mt-4 text-xs text-gray-500 dark:text-gray-400">{{ __('Already have your file? Just press Next.') }}</p>
                </section>

                <section data-import-step="3" class="hidden">
                    <p class="text-sm font-semibold text-gray-900 dark:text-white">{{ __('Upload your file') }}</p>
                    <p class="{{ $chosen }}">{{ __('You chose:') }} <span data-import-mode-label class="font-medium text-gray-800 dark:text-gray-200"></span></p>

                    <div id="import-sessions-errors" role="alert" class="mt-3 hidden max-h-56 space-y-1 overflow-y-auto rounded-lg bg-red-50 p-3 text-sm text-red-700 dark:bg-red-900/30 dark:text-red-300"></div>

                    <div class="mt-4">
                        <label for="import-sessions-file" class="sr-only">{{ __('Excel file') }}</label>
                        <input type="file" name="file" id="import-sessions-file"
                               accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"
                               class="block w-full cursor-pointer rounded-xl border border-gray-200 bg-gray-50 text-sm text-gray-700 file:mr-4 file:cursor-pointer file:border-0 file:bg-gray-200 file:px-4 file:py-2.5 file:text-sm file:font-medium file:text-gray-700 hover:file:bg-gray-300 focus:outline-none focus:ring-4 focus:ring-gray-200 dark:border-gray-600 dark:bg-gray-700/60 dark:text-gray-200 dark:file:bg-gray-600 dark:file:text-gray-100 dark:hover:file:bg-gray-500 dark:focus:ring-gray-600">
                    </div>
                    <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">{{ __('Excel (.xlsx), up to 2 MB and 2,000 rows. Check file saves nothing. Only today and later dates are accepted.') }}</p>
                </section>

                <section data-import-step="4" class="hidden">
                    <p class="text-sm font-semibold text-gray-900 dark:text-white">{{ __('Review before saving') }}</p>
                    <p class="{{ $chosen }}">{{ __('You chose:') }} <span data-import-mode-label class="font-medium text-gray-800 dark:text-gray-200"></span></p>
                    <div id="import-sessions-summary" class="mt-3 rounded-lg bg-emerald-50 p-4 text-sm leading-6 text-emerald-800 dark:bg-emerald-900/30 dark:text-emerald-200"></div>
                    <ul id="import-sessions-details" tabindex="0" aria-label="{{ __('Sessions in the file') }}" class="mt-3 max-h-[40vh] space-y-2 overflow-y-auto"></ul>
                    <p class="mt-3 text-xs text-gray-500 dark:text-gray-400">{{ __('Imported sessions do not notify anyone.') }}</p>
                </section>
            </div>

            <div class="flex items-center justify-end gap-3 border-t border-gray-100 px-6 py-4 dark:border-gray-700">
                <button type="button" class="{{ $cancelButton }}" x-on:click="show = false">{{ __('Cancel') }}</button>
                <button type="button" id="import-sessions-back" class="{{ $cancelButton }} hidden">{{ __('Back') }}</button>
                <button type="button" id="import-sessions-next" class="{{ $submitButton }}">{{ __('Next') }}</button>
                <button type="submit" id="import-sessions-submit" class="{{ $submitButton }} hidden"
                        data-check-label="{{ __('Check file') }}"
                        data-confirm-label="{{ __('Confirm import') }}">{{ __('Check file') }}</button>
            </div>
        </form>
    </x-ui.modal>
@endcan
