@props(['id'])

{{--
    Quick links: type a page's name and jump to it (permission `view quick-links`).

    The list is read from the sidebar, which already holds only the pages this person may open, so
    there is no second list to keep in step. Rendered twice: the desktop top bar and, for phones,
    the sidebar drawer, so the id comes from the `id` prop.
--}}
<div data-quick-links
     x-data="{
         q: '',
         show: false,
         links: [],
         get matches() {
             const q = this.q.trim().toLowerCase();

             return this.links.filter((link) => link.label.toLowerCase().includes(q));
         },
     }"
     x-init="links = [...document.querySelectorAll('#app-sidebar nav a.sidebar-link')].map((a) => ({ label: a.title, href: a.href }))"
     @click.outside="show = false"
     @focusout="if (! $el.contains($event.relatedTarget)) show = false"
     @keydown.escape="show = false"
     {{ $attributes->merge(['class' => 'relative']) }}>
    {{-- Enter opens the first match. --}}
    <form role="search" @submit.prevent="if (q.trim() && matches.length) window.location.assign(matches[0].href)">
        <label for="{{ $id }}-quick-links" class="sr-only">{{ __('Search quick links') }}</label>
        <input type="search" id="{{ $id }}-quick-links" x-model="q" @focus="show = true" @input="show = true"
               placeholder="{{ __('Search quick links') }}" autocomplete="off"
               class="block w-full rounded-full border border-gray-200 bg-white px-4 py-2 text-base text-gray-900 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 dark:border-gray-600 dark:bg-gray-800 dark:text-white lg:text-sm">
    </form>

    {{-- mousedown.prevent: Safari does not focus a clicked link, so the focusout above would close
         the list before the click lands. --}}
    <div x-show="show" x-cloak @mousedown.prevent
         class="absolute inset-x-0 z-40 mt-2 max-h-[60vh] overflow-y-auto rounded-2xl border border-gray-200 bg-white p-2 shadow-card-lift dark:border-gray-700 dark:bg-gray-800">
        <ul>
            <template x-for="(link, index) in matches" :key="link.href">
                <li>
                    <a :href="link.href" x-text="link.label"
                       :class="{ 'bg-gray-100 dark:bg-gray-700': q.trim() && index === 0 }"
                       class="block rounded-lg px-3 py-2 text-sm font-medium text-gray-700 hover:bg-gray-100 focus:bg-gray-100 focus:outline-none dark:text-gray-200 dark:hover:bg-gray-700 dark:focus:bg-gray-700"></a>
                </li>
            </template>
        </ul>
        <p x-show="! matches.length" role="status" class="px-3 py-2 text-sm text-gray-500 dark:text-gray-400">{{ __('No page found.') }}</p>
    </div>
</div>
