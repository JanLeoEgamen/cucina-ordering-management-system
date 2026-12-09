/**
 * Dish Masterlist -> Bulk edit: type into the table, then Save changes.
 *
 * Only changed rows are sent: first as a check (nothing saved), then for real after a confirmation.
 * Picked pictures wait in their file inputs and are uploaded one by one after the rows are saved.
 */
import { confirmDialog } from '../ui/confirm-dialog';
import { showToast } from '../ui/toast';
import { forgetChanges } from '../ui/unsaved-guard';

// The server's picture limit (DishController::detailRules).
const MAX_IMAGE_BYTES = 2048 * 1024;

const start = () => {
    const root = document.querySelector('#bulk-edit');

    if (!root) {
        return;
    }

    const form = root.querySelector('#bulk-edit-form');
    const rows = [...form.querySelectorAll('[data-row]')];
    const search = root.querySelector('#bulk-search');
    const onlyNeeds = root.querySelector('#bulk-only-needs');
    const tickAll = root.querySelector('#bulk-tick-all');
    const save = root.querySelector('#bulk-save');
    const errors = root.querySelector('#bulk-errors');

    const field = (row, name) => row.querySelector(`[data-field="${name}"]`);
    const picture = (row) => field(row, 'image').files[0];

    const read = (row) => ({
        id: Number(row.dataset.id),
        types: [...field(row, 'types').selectedOptions].map((option) => Number(option.value)),
        price: field(row, 'price').value.trim(),
        calories: field(row, 'calories').value.trim(),
        includes_rice: field(row, 'includes_rice').checked,
        description: field(row, 'description').value.trim(),
    });

    const saved = new Map(rows.map((row) => [row, JSON.stringify(read(row))]));
    const edited = (row) => JSON.stringify(read(row)) !== saved.get(row);
    const dirty = (row) => edited(row) || Boolean(picture(row));

    const count = () => {
        rows.forEach((row) => { row.dataset.dirty = String(dirty(row)); });
        root.querySelector('#bulk-changed').textContent = rows.filter(dirty).length;
        root.querySelector('#bulk-ticked').textContent = rows.filter((row) => row.querySelector('[data-tick]').checked).length;
    };

    // Run on a filter change only, so a row never vanishes while it is being typed in.
    const filter = () => {
        const needle = search.value.trim().toLowerCase();

        rows.forEach((row) => {
            const failed = !row.querySelector('[data-error]').classList.contains('hidden');
            const wanted = (!onlyNeeds.checked || row.dataset.needs === '1') && row.dataset.name.includes(needle);

            row.classList.toggle('hidden', !wanted && !failed);
        });

        tickAll.checked = false;
        root.querySelector('#bulk-empty').classList.toggle('hidden', rows.some((row) => !row.classList.contains('hidden')));
        root.querySelector('#bulk-needs-count').textContent = rows.filter((row) => row.dataset.needs === '1').length;
    };

    const showError = (row, message) => {
        const line = row.querySelector('[data-error]');

        line.textContent = message ?? '';
        line.classList.toggle('hidden', !message);
    };

    const showErrors = (payload) => {
        const general = [];

        rows.forEach((row) => showError(row, payload.errors?.[`rows.${row.dataset.id}`]?.[0]));

        for (const [key, list] of Object.entries(payload.errors ?? {})) {
            if (!/^rows\.\d+$/.test(key)) {
                general.push(...list);
            }
        }

        if (!payload.errors) {
            general.push(payload.message ?? 'The changes could not be saved. Try again.');
        }

        errors.textContent = general.join(' ');
        errors.classList.toggle('hidden', general.length === 0);
        filter();
        form.querySelector('[data-error]:not(.hidden)')?.closest('[data-row]').scrollIntoView({ block: 'center' });
    };

    const post = async (url, body, headers = {}) => {
        try {
            const response = await fetch(url, {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '',
                    ...headers,
                },
                body,
            });

            return { ok: response.ok, payload: await response.json().catch(() => ({})) };
        } catch (error) {
            return { ok: false, payload: {} };
        }
    };

    const send = (changed, preview) => post(
        root.dataset.saveUrl,
        JSON.stringify({ preview, rows: changed.map(read) }),
        { 'Content-Type': 'application/json' },
    );

    const run = async () => {
        const changed = rows.filter(edited);
        const withPicture = rows.filter(picture);

        if (changed.length === 0 && withPicture.length === 0) {
            showToast('Nothing has changed.', 'warning');

            return;
        }

        showErrors({ errors: {} });

        const text = [];

        if (changed.length) {
            const { ok, payload } = await send(changed, true);

            if (!ok) {
                showErrors(payload);

                return;
            }

            text.push(payload.message);
        }

        if (withPicture.length) {
            text.push(`${withPicture.length} ${withPicture.length === 1 ? 'picture' : 'pictures'} to upload.`);
        }

        if (!await confirmDialog({ title: 'Save changes?', text: text.join(' '), yes: 'Save', no: 'Cancel' })) {
            return;
        }

        if (changed.length) {
            const { ok, payload } = await send(changed, false);

            if (!ok) {
                showErrors(payload);

                return;
            }

            changed.forEach((row) => {
                const values = read(row);

                saved.set(row, JSON.stringify(values));
                row.dataset.needs = Number(values.price) > 0 && values.types.length ? '0' : '1';
            });
        }

        let failed = 0;

        for (const row of withPicture) {
            const body = new FormData();
            body.append('image', picture(row));

            const { ok, payload } = await post(row.dataset.imageUrl, body);

            if (ok) {
                field(row, 'image').value = '';
            } else {
                failed += 1;
                showError(row, payload.errors?.image?.[0] ?? payload.message ?? 'The picture was not uploaded.');
            }
        }

        count();
        filter();

        if (failed) {
            showToast(`${failed} ${failed === 1 ? 'picture was' : 'pictures were'} not uploaded. Press Save changes to try again.`, 'error');

            return;
        }

        forgetChanges(form);
        showToast('Changes saved.');
    };

    let saving = false;

    form.addEventListener('submit', async (event) => {
        event.preventDefault();

        if (saving) {
            return;
        }

        const label = save.textContent;

        saving = true;
        save.disabled = true;
        save.textContent = save.dataset.loadingLabel;

        try {
            await run();
        } finally {
            saving = false;
            save.disabled = false;
            save.textContent = label;
        }
    });

    form.addEventListener('input', count);
    form.addEventListener('change', (event) => {
        const input = event.target;

        if (input.dataset.field === 'image' && input.files[0]) {
            if (input.files[0].size > MAX_IMAGE_BYTES) {
                input.value = '';
                showToast('The picture may not be larger than 2 MB.', 'error');
            } else {
                const preview = input.closest('[data-row]').querySelector('[data-preview]');

                preview.src = URL.createObjectURL(input.files[0]);
                preview.classList.remove('hidden');
            }
        }

        count();
    });

    search.addEventListener('input', filter);
    onlyNeeds.addEventListener('change', filter);

    tickAll.addEventListener('change', () => {
        rows.filter((row) => !row.classList.contains('hidden'))
            .forEach((row) => { row.querySelector('[data-tick]').checked = tickAll.checked; });
        count();
    });

    root.querySelector('#bulk-apply').addEventListener('click', () => {
        const types = [...root.querySelector('#bulk-set-types').selectedOptions].map((option) => option.value);
        const rice = root.querySelector('#bulk-set-rice').value;
        // Only what is on screen: a ticked row hidden by a search is not changed behind your back.
        const ticked = rows.filter((row) => !row.classList.contains('hidden') && row.querySelector('[data-tick]').checked);

        if (!ticked.length || (!types.length && rice === '')) {
            showToast('Tick some dishes, then choose types or rice.', 'warning');

            return;
        }

        // The form notes its values on the first touch; this button is outside it, so touch it here.
        form.dispatchEvent(new Event('focusin', { bubbles: true }));

        ticked.forEach((row) => {
            if (types.length) {
                const select = field(row, 'types');

                [...select.options].forEach((option) => { option.selected = types.includes(option.value); });
                select.dispatchEvent(new Event('change', { bubbles: true }));
            }

            if (rice !== '') {
                field(row, 'includes_rice').checked = rice === '1';
            }
        });

        count();
    });

    filter();
    count();
};

// Started by resources/js/ui/soft-nav.js on every visit (see <x-page-module>); what start() adds to
// document / window is removed when the page is left.
export default start;
