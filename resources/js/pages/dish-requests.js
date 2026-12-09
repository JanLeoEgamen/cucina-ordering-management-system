/**
 * Dish Requests page: the list of what was asked, and the Request Dish drawer.
 * Copy and URLs come from the Blade view through `data-*` attributes.
 */
import { showToast } from '../ui/toast';
import { forgetChanges } from '../ui/unsaved-guard';

const headers = { 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' };

const escapeHtml = (value) => String(value ?? '').replace(/[&<>"']/g, (character) => ({
    '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;',
}[character]));

const emit = (event, detail) => window.dispatchEvent(new CustomEvent(event, { detail }));

const start = () => {
    const form = document.querySelector('#request-dish-form');
    const errors = document.querySelector('#request-dish-errors');
    const list = document.querySelector('#request-dish-list');

    if (!form || !list) {
        return;
    }

    const showErrors = (messages) => {
        errors.innerHTML = messages.map((message) => '<div>' + escapeHtml(message) + '</div>').join('');
        errors.classList.toggle('hidden', messages.length === 0);
    };

    // A request that never got an answer reads like a refused one, with no message of its own.
    const call = async (url, body) => {
        try {
            const response = await fetch(url, { method: body ? 'POST' : 'GET', headers, body });

            return { ok: response.ok, payload: await response.json().catch(() => ({})) };
        } catch (error) {
            return { ok: false, payload: {} };
        }
    };

    const load = async () => {
        const { ok, payload } = await call(list.dataset.url);
        const rows = ok ? payload : [];

        list.innerHTML = rows.length
            ? rows.map((row) => `
                <li class="flex items-start justify-between gap-3 py-3 text-sm">
                    <div class="min-w-0">
                        <p class="font-medium text-gray-900 dark:text-white">${escapeHtml(row.dish_name)}</p>
                        <p class="text-xs text-gray-500 dark:text-gray-400">${escapeHtml([row.requested_by, row.date, row.notes].filter(Boolean).join(' · '))}</p>
                    </div>
                    <div class="flex shrink-0 flex-col items-end gap-1">
                        <span class="rounded-full px-2.5 py-0.5 text-xs font-medium ${row.status === 'approved' ? 'bg-emerald-100 text-emerald-800 dark:bg-emerald-900/40 dark:text-emerald-200' : 'bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-200'}">${escapeHtml(list.dataset[row.status])}</span>
                        ${row.cancel_url ? `<button type="button" data-cancel-request="${escapeHtml(row.cancel_url)}" class="text-xs font-medium text-red-600 hover:underline dark:text-red-400">${escapeHtml(list.dataset.cancel)}</button>` : ''}
                    </div>
                </li>`).join('')
            : '<li class="py-3 text-sm text-gray-500 dark:text-gray-400">' + escapeHtml(list.dataset.empty) + '</li>';
    };

    // reset() unticks the type boxes; the picker redraws its chips on change.
    const clear = () => {
        form.reset();
        form.querySelector('[data-type-picker]')?.dispatchEvent(new Event('change', { bubbles: true }));
    };

    document.querySelector('#request-dish')?.addEventListener('click', () => {
        clear();
        showErrors([]);
        emit('open-drawer', form.dataset.drawer);
    });

    form.addEventListener('submit', async (event) => {
        event.preventDefault();

        const button = form.querySelector('#request-dish-submit');

        if (button.disabled) {
            return;
        }

        showErrors([]);

        const label = button.textContent;
        button.disabled = true;
        button.textContent = button.dataset.loadingLabel;

        const { ok, payload } = await call(form.action, new FormData(form));

        button.disabled = false;
        button.textContent = label;

        if (!ok) {
            showErrors(Object.values(payload.errors ?? {}).flat().concat(payload.errors ? [] : payload.message ?? []));

            return;
        }

        clear();
        forgetChanges(form);
        emit('close-drawer', form.dataset.drawer);
        showToast(payload.message);
        load();
    });

    list.addEventListener('click', async (event) => {
        const button = event.target.closest('[data-cancel-request]');

        if (!button || button.disabled) {
            return;
        }

        button.disabled = true;

        const body = new FormData();
        body.set('_token', form.elements._token.value);
        body.set('_method', 'DELETE');

        const { ok, payload } = await call(button.dataset.cancelRequest, body);

        showToast(payload.message, ok ? 'success' : 'error');
        load();
    });

    load();
};

export default start;
