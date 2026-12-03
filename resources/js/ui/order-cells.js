/**
 * The cells the two staff order tables (Orders, and a Ready-To-Eat Meal Session's page) draw the same way.
 * Tailwind finds these class names because it scans resources/js.
 */
import { escapeHtml, prettyDateTime } from './order-popup';

// A main line with a quieter one under it, neither of which wraps.
export const stacked = (main, sub) => '<span class="block whitespace-nowrap text-sm text-gray-600 dark:text-gray-300">' + escapeHtml(main) + '</span>'
    + (sub ? '<span class="mt-0.5 block whitespace-nowrap text-xs text-gray-500 dark:text-gray-400">' + escapeHtml(sub) + '</span>' : '');

// Which session an order belongs to, under its number: the kind as a badge, then the day and hours.
// `session_label` is "day · hours (kind)"; the kind is dropped from the hours, the badge says it.
export const sessionTag = (row, timeClass = '') => {
    if (!row?.session_name) {
        return '';
    }

    const when = String(row.session_label ?? '').replace(/ \([^)]*\)$/, '');
    const tone = row.session_name === 'Snack Cart'
        ? 'bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-200'
        : 'bg-gray-100 text-gray-700 dark:bg-gray-700 dark:text-gray-200';

    return ' <span class="mt-1 block whitespace-nowrap"><span class="inline-block rounded-full px-2 py-0.5 text-[11px] font-semibold ' + tone + '">'
        + escapeHtml(row.session_name) + '</span></span>'
        + (when ? ' <span class="mt-0.5 block whitespace-nowrap text-xs text-gray-500 dark:text-gray-400 ' + timeClass + '">' + escapeHtml(when) + '</span>' : '');
};

// The time sits under the date, so the columns fit a laptop screen.
export const placedHtml = (value) => {
    const [day, ...time] = prettyDateTime(value).split(', ');

    return stacked(day, time.join(', '));
};

// The method's name and, under it, the customer's reference. When the order was not paid in cash
// and has a proof, the name itself is the link to it (underlined, so it reads as one):
// `data-zoom` opens it in the image viewer. `copy` = the table's dataset.
export const paymentMethodHtml = (order, copy) => {
    const name = escapeHtml(order.method_name ?? '—');
    const method = order.is_cash || !order.proof_url
        ? name
        : '<a href="' + escapeHtml(order.proof_url) + '" target="_blank" rel="noopener" data-zoom data-zoom-caption="' + escapeHtml(copy.proofCaption) + '"'
            + ' title="' + escapeHtml(copy.proofLabel) + '" aria-label="' + escapeHtml((order.method_name ?? '') + ': ' + copy.proofLabel) + '"'
            + ' class="rounded font-medium text-indigo-600 underline underline-offset-4 transition hover:text-indigo-800 hover:decoration-2 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500 dark:text-indigo-400 dark:hover:text-indigo-300">'
            + name + '</a>';

    return '<span class="block text-sm text-gray-700 dark:text-gray-300">' + method + '</span>'
        + (order.reference_number ? '<span class="mt-0.5 block text-xs tabular-nums text-gray-500 dark:text-gray-400">' + escapeHtml(order.reference_number) + '</span>' : '');
};

// The order number is a button: the keyboard's and a screen reader's way into a row or card
// that the mouse can click anywhere.
export const openButton = (order, copy, classes) => '<button type="button" data-order-open="' + Number(order.order_id) + '"'
    + ' aria-label="' + escapeHtml((copy.openLabel ?? '') + ' ' + order.order_number) + '" aria-haspopup="dialog"'
    + ' class="rounded text-left focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500 ' + classes + '">'
    + escapeHtml(order.order_number) + '</button>';

// A row (`tr.row-clickable`) or card (`data-order-card`) opens its order wherever it is clicked,
// except on something with a job of its own (a link, the proof) and while text is being selected
// (copying an order or reference number). Rows and cards are drawn by script, hence delegation.
export const onOrderOpen = (tableElement, table, open) => document.addEventListener('click', (event) => {
    const button = event.target.closest('[data-order-open]');

    if (button) {
        open(button.dataset.orderOpen);

        return;
    }

    if (event.target.closest('a, button, input, select, label, [data-zoom]') || window.getSelection()?.toString()) {
        return;
    }

    const card = event.target.closest('[data-order-card]');

    if (card) {
        open(card.dataset.orderCard);

        return;
    }

    const row = event.target.closest('tbody tr.row-clickable');

    if (row && tableElement.contains(row)) {
        open(table.row(row).data()?.order_id);
    }
});
