<x-app-layout>
    <x-slot name="header">
        <h2 class="text-xl font-semibold text-gray-900 dark:text-white">{{ __('Announcements') }}</h2>
        <p class="mt-0.5 text-sm text-gray-500 dark:text-gray-400">{{ __('Send a notification now or later. You never receive your own.') }}</p>
    </x-slot>

    @php
        // The same field look as the session form.
        $label = 'block text-sm font-medium text-gray-700 dark:text-gray-300';
        $input = 'block w-full rounded-xl border border-gray-200 bg-gray-50 px-3.5 py-2.5 text-sm leading-5 text-gray-900 placeholder-gray-400 transition focus:border-gray-900 focus:bg-white focus:outline-none focus:ring-4 focus:ring-gray-200 dark:border-gray-600 dark:bg-gray-700/60 dark:text-white dark:placeholder-gray-400 dark:focus:border-gray-300 dark:focus:bg-gray-700 dark:focus:ring-gray-600';
    @endphp

    <div class="container mx-auto max-w-3xl space-y-8 px-4 py-6 sm:px-6 lg:px-8">
        <form id="announcement-form" method="POST" action="{{ route('announcements.store') }}"
              data-announcement-confirm
              :data-confirm-title="when === 'later' ? @js(__('Schedule this announcement?')) : @js(__('Send this announcement now?'))"
              :data-confirm-text="when === 'later' ? @js(__('The people you chose will be notified at the time you set. You can cancel it until then.')) : @js(__('The people you chose will be notified. Once sent it cannot be taken back.'))"
              data-confirm-yes="{{ __('Confirm') }}"
              data-confirm-no="{{ __('Cancel') }}"
              data-old-role_ids="{{ json_encode(array_map('intval', (array) old('role_ids', []))) }}"
              data-old-company_ids="{{ json_encode(array_map('intval', (array) old('company_ids', []))) }}"
              x-data="{ when: @js(old('when', '')), audience: @js(old('audience', 'all')) }"
              class="space-y-5 rounded-xl border border-gray-200 bg-white p-6 shadow-sm dark:border-gray-700 dark:bg-gray-800">
            @csrf

            {{-- Asked first: the rest of the form appears once this is answered. --}}
            <fieldset>
                <legend class="text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('When should it be sent?') }}</legend>
                <div class="mt-2 grid gap-3 sm:grid-cols-2">
                    @foreach (['now' => [__('Announce now'), __('People are notified right away.')], 'later' => [__('Schedule announcement'), __('Pick the date and time to send it.')]] as $value => [$heading, $hint])
                        <label class="flex cursor-pointer items-start gap-3 rounded-xl border p-4 transition"
                               :class="when === '{{ $value }}' ? 'border-indigo-600 ring-1 ring-indigo-600' : 'border-gray-200 dark:border-gray-600'">
                            <input type="radio" name="when" value="{{ $value }}" x-model="when" required
                                   class="mt-0.5 border-gray-300 text-indigo-600 focus:ring-indigo-500 dark:border-gray-600 dark:bg-gray-700">
                            <span>
                                <span class="block text-sm font-semibold text-gray-900 dark:text-white">{{ $heading }}</span>
                                <span class="block text-sm text-gray-500 dark:text-gray-400">{{ $hint }}</span>
                            </span>
                        </label>
                    @endforeach
                </div>
                <x-input-error :messages="$errors->get('when')" class="mt-2" />
            </fieldset>

            <div x-show="when" x-cloak class="space-y-5">
            <div>
                <label for="title" class="{{ $label }}">{{ __('Title') }}</label>
                <input type="text" id="title" name="title" value="{{ old('title') }}" maxlength="160" required class="mt-1 {{ $input }}">
                <x-input-error :messages="$errors->get('title')" class="mt-2" />
            </div>

            <div>
                <label for="message" class="{{ $label }}">{{ __('Message') }}</label>
                <textarea id="message" name="message" rows="5" maxlength="500" required aria-describedby="message-help" class="mt-1 {{ $input }}">{{ old('message') }}</textarea>
                <p id="message-help" class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ __('Up to 500 characters.') }}</p>
                <x-input-error :messages="$errors->get('message')" class="mt-2" />
            </div>

            <fieldset>
                <legend class="text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('Recipients') }}</legend>
                <div class="mt-2 flex flex-wrap gap-x-6 gap-y-2">
                    @foreach (['all' => __('Everyone'), 'roles' => __('By role'), 'companies' => __('By company')] as $value => $text)
                        <label class="flex items-center gap-2 text-sm text-gray-700 dark:text-gray-200">
                            <input type="radio" name="audience" value="{{ $value }}" x-model="audience"
                                   class="border-gray-300 text-indigo-600 focus:ring-indigo-500 dark:border-gray-600 dark:bg-gray-700">
                            {{ $text }}
                        </label>
                    @endforeach
                </div>
                <x-input-error :messages="$errors->get('audience')" class="mt-2" />

                <div x-show="audience === 'roles'" x-cloak class="mt-3">
                    <x-ui.checkbox-picker id="announcement-roles" name="role_ids[]" :items="$roles" :placeholder="__('Select roles')" />
                    <x-input-error :messages="$errors->get('role_ids')" class="mt-2" />
                </div>
                <div x-show="audience === 'companies'" x-cloak class="mt-3">
                    <x-ui.checkbox-picker id="announcement-companies" name="company_ids[]" :items="$companies" :placeholder="__('Select companies')" />
                    <x-input-error :messages="$errors->get('company_ids')" class="mt-2" />
                </div>
            </fieldset>

            {{-- A date field (the app's calendar) and a time field, as on the session form. --}}
            <div x-show="when === 'later'" x-cloak>
                <div class="grid gap-4 sm:grid-cols-2">
                    <div>
                        <label for="send_date" class="{{ $label }}">{{ __('Send Date') }}</label>
                        <div class="mt-1">
                            <input type="date" id="send_date" name="send_date" value="{{ old('send_date') }}" min="{{ now()->toDateString() }}" class="{{ $input }}">
                        </div>
                        <x-input-error :messages="$errors->get('send_date')" class="mt-2" />
                    </div>
                    <div>
                        <label for="send_time" class="{{ $label }}">{{ __('Send Time') }}</label>
                        <div class="mt-1">
                            <input type="time" id="send_time" name="send_time" value="{{ old('send_time') }}" class="{{ $input }}">
                        </div>
                        <x-input-error :messages="$errors->get('send_time')" class="mt-2" />
                    </div>
                </div>
            </div>

            <div class="flex justify-end">
                <button type="submit"
                        class="inline-flex w-full items-center justify-center rounded-full bg-indigo-600 px-5 py-2.5 text-sm font-medium text-white transition hover:bg-indigo-700 focus:outline-none focus:ring-4 focus:ring-indigo-300 disabled:opacity-50 sm:w-auto dark:focus:ring-indigo-800">
                    <span x-text="when === 'later' ? @js(__('Schedule announcement')) : @js(__('Announce now'))"></span>
                </button>
            </div>
            </div>
        </form>

        <section aria-labelledby="announcement-history">
            <h3 id="announcement-history" class="text-base font-semibold text-gray-900 dark:text-white">{{ __('History') }}</h3>

            @if ($announcements->isEmpty())
                <p class="mt-2 text-sm text-gray-500 dark:text-gray-400">{{ __('Nothing has been announced yet.') }}</p>
            @else
                <ul class="mt-3 overflow-hidden rounded-xl border border-gray-200 bg-white shadow-sm dark:border-gray-700 dark:bg-gray-800" role="list">
                    @foreach ($announcements as $announcement)
                        <li class="border-b border-gray-100 px-5 py-4 last:border-b-0 dark:border-gray-700/70">
                            <p class="break-words text-sm font-semibold text-gray-900 dark:text-white">{{ $announcement->title }}</p>
                            <p class="mt-0.5 whitespace-pre-line break-words text-sm text-gray-500 dark:text-gray-400">{{ $announcement->message }}</p>
                            <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">{{ $announcement->audience_label }} · {{ __('by :who', ['who' => $announcement->sender_name ?: '—']) }}</p>

                            <div class="mt-2 flex flex-wrap items-center justify-between gap-2">
                                @if ($announcement->sent_at)
                                    <span class="rounded-full bg-green-100 px-2.5 py-0.5 text-xs font-medium text-green-800 dark:bg-green-900/40 dark:text-green-300">
                                        {{ __('Sent :when to :count', ['when' => \Illuminate\Support\Carbon::parse($announcement->sent_at)->format('M j, g:i A'), 'count' => trans_choice('{1} 1 person|[0,*] :count people', (int) $announcement->recipients_count, ['count' => (int) $announcement->recipients_count])]) }}
                                    </span>
                                @else
                                    <span class="rounded-full bg-amber-100 px-2.5 py-0.5 text-xs font-medium text-amber-800 dark:bg-amber-900/40 dark:text-amber-300">
                                        {{ \Illuminate\Support\Carbon::parse($announcement->send_at)->isFuture() ? __('Scheduled for :when', ['when' => \Illuminate\Support\Carbon::parse($announcement->send_at)->format('M j, g:i A')]) : __('Waiting to be sent') }}
                                    </span>
                                    <form method="POST" action="{{ route('announcements.destroy', $announcement->announcement_id) }}"
                                          data-announcement-confirm
                                          data-confirm-title="{{ __('Cancel this announcement?') }}"
                                          data-confirm-text="{{ __('It will not be sent.') }}"
                                          data-confirm-yes="{{ __('Cancel announcement') }}"
                                          data-confirm-no="{{ __('Keep it') }}">
                                        @csrf
                                        @method('DELETE')
                                        <button type="submit" class="rounded-full border border-gray-300 px-3 py-1.5 text-xs font-medium text-gray-700 transition hover:bg-gray-100 focus:outline-none focus:ring-4 focus:ring-gray-200 dark:border-gray-600 dark:text-gray-200 dark:hover:bg-gray-700">
                                            {{ __('Cancel announcement') }}
                                        </button>
                                    </form>
                                @endif
                            </div>
                        </li>
                    @endforeach
                </ul>

                {{ $announcements->links('pagination.numbered') }}
            @endif
        </section>
    </div>

    @push('scripts')
        <x-page-module name="announcements" />
    @endpush
</x-app-layout>
