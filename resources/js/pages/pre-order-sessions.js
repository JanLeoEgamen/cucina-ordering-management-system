/**
 * Pre-order sessions list page (staff).
 *
 * One self contained script: table, modal wiring, confirmations, requests. The
 * same flow as resources/js/pages/ready-to-eat-meal-sessions.js without stock boxes (a pre-order session has no stock). Everything the
 * page needs - copy, URLs - comes from the Blade view through `data-*`.
 *
 * Flow:
 *   #create-pre-order-session         -> reset the create form, open its modal
 *   [data-view-mode]             -> table or card grid
 *   View                         -> a plain link to the pre-order session page
 *   [data-row-action=edit]       -> GET the session, fill the edit form, open it
 *   [data-row-action=end]        -> confirmation, then POST .../end
 *   [data-row-action=delete]     -> delete form points at the record, open modal
 *   form submit                  -> confirmation modal (copy from the form's data-*)
 *   confirm                      -> send the form, toast, reload; failures keep the modal open
 */
import DataTable from 'datatables.net-dt';
import { initSessionCalendar } from '../ui/session-calendar';
import { initRowMenus, rowMenuHtml } from '../ui/row-menu';
import { initTableToolbar } from '../ui/table-toolbar';
import { showToast } from '../ui/toast';

const start = () => {
    const tableElement = document.querySelector('#pre-order-sessions-table');
    const createButton = document.querySelector('#create-pre-order-session');
    const createForm = document.querySelector('#create-pre-order-session-form');
    const createErrors = document.querySelector('#create-pre-order-session-errors');
    const editForm = document.querySelector('#edit-pre-order-session-form');
    const editErrors = document.querySelector('#edit-pre-order-session-errors');
    const endForm = document.querySelector('#end-session-form');
    const deleteForm = document.querySelector('#delete-modal-form');
    const deleteErrors = document.querySelector('#delete-modal-errors');
    const deleteButton = document.querySelector('#delete-modal-button');
    const confirmTitle = document.querySelector('#save-modal-title');
    const confirmMessage = document.querySelector('#save-modal-message');
    const confirmButton = document.querySelector('#save-modal-button');
    const confirmSubject = document.querySelector('#save-modal-subject');

    if (!tableElement || !createForm || !editForm) {
        console.warn('The pre-order sessions page is incomplete; nothing was wired.');

        return;
    }

    /* ---- helpers --------------------------------------------------------- */

    const emit = (event, detail) => window.dispatchEvent(new CustomEvent(event, { detail }));

    const escapeHtml = (value) => String(value ?? '').replace(/[&<>"']/g, (character) => ({
        '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;',
    }[character]));

    // 2026-11-10 -> Nov 10, 2026 (the raw value is kept for sorting).
    const prettyDate = (value) => {
        if (!value) {
            return '—';
        }

        const parsed = new Date(String(value).slice(0, 10) + 'T00:00:00');

        return Number.isNaN(parsed.getTime())
            ? String(value)
            : parsed.toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' });
    };

    // 08:00:00 -> 08:00
    const shortTime = (value) => String(value ?? '').slice(0, 5);

    const messages = (payload) => {
        if (payload && payload.errors) {
            const list = Object.values(payload.errors).flat().filter(Boolean);

            if (list.length) {
                return list;
            }
        }

        return payload && typeof payload.message === 'string' ? [payload.message] : [];
    };

    const showErrors = (element, list) => {
        if (!element) {
            return;
        }

        const items = (list ?? []).filter((message) => typeof message === 'string' && message !== '');

        element.innerHTML = items.map((message) => '<div>' + escapeHtml(message) + '</div>').join('');
        element.classList.toggle('hidden', items.length === 0);
    };

    const send = async (form) => {
        try {
            const response = await fetch(form.action, {
                method: 'POST', // the forms carry _method for PUT / DELETE
                headers: { 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' },
                body: new FormData(form),
            });

            let payload = {};

            try {
                payload = await response.json();
            } catch (error) {
                payload = {};
            }

            return { ok: response.ok, payload };
        } catch (error) {
            console.warn('The request could not be sent.', error);

            return { ok: false, payload: {} };
        }
    };

    // Block a button and show its loading label for as long as a request runs.
    const busy = (button) => {
        const label = button.textContent;

        button.disabled = true;
        button.textContent = button.dataset.loadingLabel ?? label;

        return () => {
            button.disabled = false;
            button.textContent = label;
        };
    };

    const eachField = (form, callback) => {
        for (const field of form.elements) {
            if (!field.name || field.name.startsWith('_')) continue;          // _token, _method
            if (['hidden', 'submit', 'button', 'reset', 'file', 'checkbox'].includes(field.type)) continue;

            callback(field);
        }
    };

    /* ---- table ----------------------------------------------------------- */

    let rowIndexes = new Map();

    const indexCell = (data, type, row, meta) => {
        const number = String(rowIndexes.get(meta.row) ?? meta.row + 1);

        return type === 'display' ? '<span class="tabular-nums text-gray-400 dark:text-gray-500">' + number + '</span>' : number;
    };

    // The session date carries the row, so it is the one emphasised cell.
    const dateCell = (value, type) => (type === 'display'
        ? '<span class="font-medium text-gray-900 dark:text-white">' + escapeHtml(prettyDate(value)) + '</span>'
        : value ?? '');

    // The window reads as one cell: the two times are metadata, not columns.
    const windowCell = (data, type, row) => {
        const window = shortTime(row.start_time) + ' – ' + shortTime(row.end_time);

        return type === 'display'
            ? '<span class="tabular-nums text-gray-600 dark:text-gray-300">' + escapeHtml(window) + '</span>'
            : window;
    };

    const countCell = (value, type) => (type === 'display'
        ? '<span class="tabular-nums text-gray-600 dark:text-gray-300">' + Number(value ?? 0) + '</span>'
        : Number(value ?? 0));

    // The title arrives escaped by the server (DataTables escapes every column that is
    // not raw), so it is printed as it is; an empty one reads as a dash.
    const titleCell = (value, type) => (type === 'display'
        ? (value ? '<span class="text-gray-900 dark:text-white">' + value + '</span>' : '<span class="text-gray-400">—</span>')
        : value ?? '');

    // Behind a three dots menu: beside the calendar the buttons do not fit. Cards keep plain buttons.
    const actionsCell = (value, type) => (type === 'display' ? rowMenuHtml(value, 'Actions') : value);

    const table = new DataTable(tableElement, {
        processing: true,
        serverSide: false,
        autoWidth: false,
        pageLength: 10,
        lengthMenu: [10, 25, 50, 100],
        // Column 0 (#) is not orderable; the date sorts, newest first.
        order: [[1, 'desc']],
        layout: {
            // `null`, not omitted: the layout object is merged over DataTables'
            // defaults, which place the page length in the top row as well.
            topStart: null,
            // The toolbar above the table (resources/js/ui/table-toolbar.js) searches instead.
            topEnd: null,
            bottomStart: ['info', 'pageLength'],
            bottomEnd: 'paging',
        },
        language: {
            // No label next to the box: the placeholder says it (the label is hidden in app.css).
            search: '',
            searchPlaceholder: 'Search…',
            lengthMenu: '_MENU_ per page',
            infoEmpty: 'No rows to show',
            infoFiltered: '(filtered from _MAX_ rows)',
            emptyTable: 'No data available yet',
            zeroRecords: 'No rows match the search and filters',
        },
        ajax: tableElement.dataset.endpoint,
        columns: [
            // `hidden sm:table-cell` hides the column on phones: className is
            // applied to the header cell as well, so both disappear together.
            { data: null, orderable: false, searchable: false, className: 'hidden w-12 sm:table-cell 2xl:hidden', render: indexCell },
            { data: 'order_date', render: dateCell },
            { data: null, orderable: false, searchable: false, render: windowCell },
            { data: 'title', className: 'hidden md:table-cell', render: titleCell },
            { data: 'min_quantity', className: 'hidden sm:table-cell', render: countCell },
            { data: 'dishes_count', className: 'hidden sm:table-cell', render: countCell },
            { data: 'orders_count', className: 'hidden sm:table-cell', render: countCell },
            { data: 'created_by_name', className: 'hidden md:table-cell 2xl:hidden' },
            { data: 'status', className: 'hidden sm:table-cell' },
            { data: 'action', orderable: false, searchable: false, className: 'whitespace-nowrap text-right', render: actionsCell },
        ],
    });

    // Search, sort and the filter dropdown above the table.
    initTableToolbar(table);
    const drawCalendar = initSessionCalendar(() => table.rows({ search: 'applied' }).data().toArray());

    if (drawCalendar) {
        table.on('draw', drawCalendar);
    }
    initRowMenus();

    const reload = () => table.ajax.reload(null, false);

    // Rebuild the display numbers (indexCell above) for the row order the
    // coming draw will show.
    table.on('preDraw', () => {
        rowIndexes = new Map(
            table.rows({ search: 'applied', order: 'applied' }).indexes().toArray()
                .map((index, position) => [index, position + 1]),
        );
    });

    // One named search narrows the feed without a request: the rows are already
    // in the browser, so this only decides which of them the table shows.
    const statusFilter = document.querySelector('#session-status-filter');

    table.search.fixed('filters', (searchData, rowData) => {
        const status = statusFilter?.value ?? '';

        // The server renders the badge, and it carries its state in data-status.
        return status === '' || String(rowData.status ?? '').includes('data-status="' + status + '"');
    });

    statusFilter?.addEventListener('change', () => table.draw());

    /* ---- view mode ------------------------------------------------------- */

    // Cards are drawn from the current page of the table's filtered rows, so search, filters and paging
    // work in both views; `row.action` already carries the buttons the delegated listener below serves.
    const cardsElement = document.querySelector('#pre-order-sessions-cards');
    const viewButtons = Array.from(document.querySelectorAll('[data-view-mode]'));
    const VIEW_STORAGE_KEY = 'cucina.viewMode.preOrderSessions';

    const storedView = (() => {
        try {
            return localStorage.getItem(VIEW_STORAGE_KEY);
        } catch (error) {
            return null;
        }
    })();

    // Phones start on cards; a view the user picked is remembered and wins.
    let viewMode = ['card', 'table'].includes(storedView)
        ? storedView
        : (window.matchMedia('(max-width: 639px)').matches ? 'card' : 'table');

    // No empty state until the first payload has been drawn.
    let feedLoaded = false;

    const cardLine = (label, value) => `
                <div class="flex items-center justify-between gap-2">
                    <dt class="text-gray-500 dark:text-gray-400">${label}</dt>
                    <dd class="truncate tabular-nums text-gray-900 dark:text-white">${value}</dd>
                </div>`;

    // title and created_by_name arrive HTML-escaped from the server (see titleCell).
    const cardTemplate = (session) => `
        <article class="flex flex-col justify-between overflow-hidden rounded-xl border border-gray-200 bg-white shadow-sm dark:border-gray-700 dark:bg-gray-800">
            <div class="flex items-start justify-between gap-2 border-b border-gray-100 p-4 dark:border-gray-700/60">
                <div class="min-w-0">
                    <p class="text-sm font-semibold text-gray-900 dark:text-white">${escapeHtml(prettyDate(session.order_date))}</p>
                    <p class="text-xs tabular-nums text-gray-500 dark:text-gray-400">${escapeHtml(shortTime(session.start_time) + ' – ' + shortTime(session.end_time))}</p>
                    ${session.title ? '<p class="mt-1 truncate text-sm text-gray-700 dark:text-gray-200">' + session.title + '</p>' : ''}
                </div>
                ${session.status ?? ''}
            </div>
            <dl class="flex flex-1 flex-col gap-2 p-4 text-sm">
                ${cardLine('Min. plates', Number(session.min_quantity ?? 0))}
                ${cardLine('Dishes', Number(session.dishes_count ?? 0))}
                ${cardLine('Orders', Number(session.orders_count ?? 0))}
                ${cardLine('Created by', session.created_by_name || '—')}
            </dl>
            <div data-card-actions class="flex flex-nowrap justify-end gap-1.5 border-t border-gray-100 px-3 py-3 dark:border-gray-700/60">
                ${session.action ?? ''}
            </div>
        </article>`;

    const renderCards = () => {
        if (viewMode !== 'card' || !cardsElement || !feedLoaded) {
            return;
        }

        const rows = table.rows({ page: 'current', search: 'applied' }).data().toArray();

        cardsElement.innerHTML = rows.length
            ? rows.map(cardTemplate).join('')
            : '<p class="col-span-full py-8 text-center text-sm text-gray-500 dark:text-gray-400">' + escapeHtml(cardsElement.dataset.empty ?? '') + '</p>';
    };

    // `remember` is false for the first paint: only a real click is persisted.
    const applyViewMode = (mode, remember = true) => {
        viewMode = mode === 'card' ? 'card' : 'table';

        const cardMode = viewMode === 'card';

        tableElement.classList.toggle('hidden', cardMode);
        cardsElement?.classList.toggle('hidden', !cardMode);

        viewButtons.forEach((button) => button.setAttribute('aria-pressed', String(button.dataset.viewMode === viewMode)));

        if (cardMode) {
            renderCards();
        } else {
            // The columns could not be measured while the table was hidden.
            table.columns.adjust();
        }

        if (!remember) {
            return;
        }

        try {
            localStorage.setItem(VIEW_STORAGE_KEY, viewMode);
        } catch (error) {
            // Storage may be disabled; the choice then only lasts this visit.
        }
    };

    // Into DataTables' table row, so search and pagination frame both views.
    const tableRow = tableElement.closest('.dt-layout-table');

    if (cardsElement && tableRow) {
        tableRow.append(cardsElement);
    }

    table.on('draw', () => {
        feedLoaded = true;
        renderCards();
    });

    viewButtons.forEach((button) => {
        button.addEventListener('click', () => applyViewMode(button.dataset.viewMode));
    });

    applyViewMode(viewMode, false);

    /* ---- the dish list --------------------------------------------------- */

    const listOf = (scope) => scope.querySelector('[data-dish-stock-list]');

    // Nothing offered.
    const clearList = (scope) => {
        const list = listOf(scope);

        if (!list) {
            return;
        }

        for (const box of list.querySelectorAll('input[name="dish_ids[]"]')) {
            box.checked = false;
        }

        // One event is enough: the list re-reads its own boxes on change.
        list.dispatchEvent(new Event('change', { bubbles: true }));

        // A fresh list starts unfiltered (the component listens for this).
        list.dispatchEvent(new CustomEvent('dish-list-reset'));
    };

    // Tick the dishes the session offers. A dish of the session that is no longer
    // live in the masterlist is not in the list: saving takes it out of the session.
    const fillList = (scope, dishes) => {
        const list = listOf(scope);

        if (!list) {
            return;
        }

        clearList(scope);

        for (const dish of dishes ?? []) {
            const box = list.querySelector('input[name="dish_ids[]"][value="' + dish.dish_id + '"]');

            if (box) {
                box.checked = true;
            }
        }

        list.dispatchEvent(new Event('change', { bubbles: true }));
    };

    const resetForm = (form) => {
        eachField(form, (field) => {
            field.value = '';
        });

        clearList(form);
    };

    const fillForm = (form, record) => {
        eachField(form, (field) => {
            // The time inputs take HH:MM, the column hands back HH:MM:SS.
            field.value = ['start_time', 'end_time'].includes(field.name)
                ? shortTime(record[field.name])
                : record[field.name] ?? '';
        });

        fillList(form, record.dishes);
    };

    /* ---- wiring ---------------------------------------------------------- */

    createButton?.addEventListener('click', () => {
        resetForm(createForm);

        // A session is usually today: start the date off there.
        if (createForm.elements['order_date']) {
            createForm.elements['order_date'].value = new Date().toLocaleDateString('en-CA');
        }

        // The start and end time come from System Configuration (the form carries them).
        if (createForm.elements['start_time'] && createForm.dataset.defaultStart) {
            createForm.elements['start_time'].value = createForm.dataset.defaultStart;
        }

        if (createForm.elements['end_time'] && createForm.dataset.defaultEnd) {
            createForm.elements['end_time'].value = createForm.dataset.defaultEnd;
        }

        if (createForm.elements['min_quantity'] && createForm.dataset.defaultMin) {
            createForm.elements['min_quantity'].value = createForm.dataset.defaultMin;
        }

        showErrors(createErrors, []);
        emit('open-modal', createForm.dataset.modal);
    });

    // One click = one action: a button ignores further clicks for this long, so
    // hammering Edit or Delete cannot fire a burst of requests or modal opens.
    const CLICK_COOLDOWN_MS = 600;

    // Confirmation before saving: the form waits in `pendingForm`.
    let pendingForm = null;
    let saving = false;

    // Rows are injected by DataTables, so the actions are handled by delegation.
    document.addEventListener('click', async (event) => {
        const button = event.target.closest('[data-row-action]');

        if (!button || button.disabled) {
            return;
        }

        const now = Date.now();

        if (now < Number(button.dataset.readyAt ?? 0)) {
            return;
        }

        button.dataset.readyAt = String(now + CLICK_COOLDOWN_MS);

        if (button.dataset.rowAction === 'edit') {
            // Labelled and blocked while the session is fetched, so a click
            // cannot queue behind the one already running.
            const done = busy(button);

            try {
                const response = await fetch(button.dataset.editUrl, {
                    headers: { 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' },
                });

                if (!response.ok) {
                    const payload = await response.json().catch(() => ({}));

                    showToast(payload.message ?? editForm.dataset.loadError, 'error');
                    showErrors(editErrors, messages(payload));

                    return;
                }

                editForm.action = button.dataset.updateUrl;
                fillForm(editForm, await response.json());
                showErrors(editErrors, []);
                emit('open-modal', editForm.dataset.modal);
            } finally {
                done();
            }

            return;
        }

        if (button.dataset.rowAction === 'end') {
            // Ending is a state change of its own, so it gets its own wording and
            // its own single-slot form; the shared confirmation sends whichever
            // form is waiting in `pendingForm`.
            if (!button.dataset.endUrl) {
                return;
            }

            endForm.action = button.dataset.endUrl;
            pendingForm = { form: endForm, errors: null };

            const subject = button.dataset.subject ?? '';

            confirmTitle.textContent = endForm.dataset.confirmTitle ?? confirmTitle.textContent;
            confirmMessage.textContent = endForm.dataset.confirmMessage ?? confirmMessage.textContent;
            confirmButton.textContent = endForm.dataset.confirmLabel ?? confirmButton.textContent;
            confirmSubject.textContent = prettyDate(subject);
            confirmSubject.classList.toggle('hidden', subject === '');

            emit('open-modal', 'edit-confirmation-modal');

            return;
        }

        if (button.dataset.rowAction === 'delete') {
            // The confirmation is already up: ignore repeat clicks on the row.
            if (deleteForm.closest('[role="dialog"]')?.getAttribute('aria-hidden') === 'false') {
                return;
            }

            deleteForm.action = button.dataset.deleteUrl;
            showErrors(deleteErrors, []);
            emit('open-modal', 'delete-confirmation-modal');
        }
    });

    [createForm, editForm].forEach((form) => {
        const errors = form === createForm ? createErrors : editErrors;

        form.addEventListener('submit', (event) => {
            event.preventDefault();
            showErrors(errors, []);
            pendingForm = { form, errors };

            const subject = form.dataset.subjectField
                ? String(form.elements[form.dataset.subjectField]?.value ?? '').trim()
                : '';

            confirmTitle.textContent = form.dataset.confirmTitle ?? confirmTitle.textContent;
            confirmMessage.textContent = form.dataset.confirmMessage ?? confirmMessage.textContent;
            confirmButton.textContent = form.dataset.confirmLabel ?? confirmButton.textContent;
            confirmSubject.textContent = subject === '' ? '' : prettyDate(subject);
            confirmSubject.classList.toggle('hidden', subject === '');

            emit('open-modal', 'edit-confirmation-modal');
        });
    });

    confirmButton.addEventListener('click', async () => {
        // A second click while the request is in flight would save twice.
        if (!pendingForm || saving) {
            return;
        }

        const { form, errors } = pendingForm;

        pendingForm = null;
        saving = true;

        const done = busy(confirmButton);

        try {
            const { ok, payload } = await send(form);

            // The confirmation stays up, and busy, until the server answers.
            emit('close-modal', 'edit-confirmation-modal');

            if (!ok) {
                // A form keeps the user's input and shows the errors in its
                // modal; the end action has no form open to show them in.
                if (errors) {
                    showErrors(errors, messages(payload));
                } else {
                    showToast(messages(payload).join(' ') || 'The pre-order session could not be ended.', 'error');
                }

                return;
            }

            emit('close-modal', createForm.dataset.modal);
            emit('close-modal', editForm.dataset.modal);
            showToast(payload.message);
            reload();
        } finally {
            saving = false;
            done();
        }
    });

    // Delete (soft delete on the server).
    let deleting = false;

    deleteForm.addEventListener('submit', async (event) => {
        event.preventDefault();

        if (deleting) {
            return;
        }

        deleting = true;

        const done = busy(deleteButton);

        try {
            const { ok, payload } = await send(deleteForm);

            if (!ok) {
                showErrors(deleteErrors, messages(payload));

                return;
            }

            emit('close-modal', 'delete-confirmation-modal');
            showToast(payload.message);
            reload();
        } finally {
            deleting = false;
            done();
        }
    });
};

// Started by resources/js/ui/soft-nav.js on every visit (see <x-page-module>); what start() adds to
// document / window is removed when the page is left.
export default start;
