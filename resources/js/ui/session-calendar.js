/**
 * The month calendar beside a sessions list (<x-ui.session-calendar />). It shows every row the
 * table's search and filters leave, whatever page the table is on, and redraws with the table.
 */
export const statusOfRow = (row) => String(row.status ?? '').match(/data-status="([^"]+)"/)?.[1] ?? 'ended';

const escapeHtml = (value) => String(value ?? '').replace(/[&<>"']/g, (character) => ({
    '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;',
}[character]));

// The table feed arrives HTML escaped, the dashboard's rows do not: undo once, so escapeHtml
// does not double it.
const text = (value) => escapeHtml(String(value ?? '').replace(/&(lt|gt|quot|#039|amp);/g, (entity, name) => ({
    lt: '<', gt: '>', quot: '"', '#039': "'", amp: '&',
}[name])));

// 08:00:00 -> 08:00
const shortTime = (value) => String(value ?? '').slice(0, 5);

// getRows returns the sessions to draw; call the returned function when they change.
export const initSessionCalendar = (getRows) => {
    const calendarElement = document.querySelector('[data-session-calendar]');

    if (!calendarElement) {
        return;
    }

    const calendarGrid = calendarElement.querySelector('[data-calendar-grid]');
    const calendarWeekdays = calendarElement.querySelector('[data-calendar-weekdays]');
    const calendarTitle = calendarElement.querySelector('[data-calendar-title]');

    // First day of the month on show; the month starts as the current one.
    let calendarMonth = new Date(new Date().getFullYear(), new Date().getMonth(), 1);

    const pad = (number) => String(number).padStart(2, '0');

    // 2026-11-05 from a local date (not toISOString: that is UTC and can be a day off).
    const dayKey = (date) => date.getFullYear() + '-' + pad(date.getMonth() + 1) + '-' + pad(date.getDate());

    // A chip is coloured by the session's status, which the server rendered
    // as a badge carrying data-status.
    const CHIP_CLASSES = {
        live: 'bg-green-100 text-green-800 hover:bg-green-200 dark:bg-green-900/40 dark:text-green-300 dark:hover:bg-green-900/60',
        scheduled: 'bg-blue-100 text-blue-800 hover:bg-blue-200 dark:bg-blue-900/40 dark:text-blue-300 dark:hover:bg-blue-900/60',
        ended: 'bg-gray-100 text-gray-700 hover:bg-gray-200 dark:bg-gray-700 dark:text-gray-300 dark:hover:bg-gray-600',
    };

    // The View link the server rendered in the row's actions (absent without
    // the permission, then the chip is plain text).
    const pageUrlOfRow = (row) => (String(row.action ?? '').match(/href="([^"]+)"/)?.[1] ?? '').replace(/&amp;/g, '&');

    // The rows on show, so a chip can name its own by position.
    let drawn = [];

    const card = calendarElement.querySelector('[data-calendar-card]');

    const cardTemplate = (row) => {
        const orders = Number(row.orders_count ?? 0);
        const dishes = row.dishes ?? [];
        // shortcut: the card ignores the pointer so it cannot scroll; a long menu is cut off.
        const lines = dishes.slice(0, 8).map((dish) => '<li class="flex justify-between gap-3 py-0.5">'
            + '<span class="min-w-0 truncate text-gray-900 dark:text-white">' + text(dish.name) + '</span>'
            + '<span class="shrink-0 tabular-nums">' + (Number(dish.left) === 0 ? 'Sold out' : Number(dish.left) + ' left')
            + ' · ' + Number(dish.ordered) + ' ordered</span></li>').join('')
            + (dishes.length > 8 ? '<li class="py-0.5">+' + (dishes.length - 8) + ' more</li>' : '');

        return '<p class="text-sm font-semibold tabular-nums text-gray-900 dark:text-white">'
            + text((row.kind ? row.kind + ' · ' : '') + shortTime(row.start_time) + '–' + shortTime(row.end_time)) + '</p>'
            + '<p class="capitalize">' + text(statusOfRow(row)) + ' · ' + orders + ' order' + (orders === 1 ? '' : 's') + '</p>'
            + (row.created_by_name ? '<p>By ' + text(row.created_by_name) + '</p>' : '')
            + (row.dishes ? '<ul class="mt-2 border-t border-gray-100 pt-2 dark:border-gray-700">' + (lines || '<li>No dishes</li>') + '</ul>' : '');
    };

    const hideCard = () => card.classList.add('hidden');

    const showCard = (event) => {
        const chip = event.target.closest('[data-cal-session]');

        if (!chip) {
            return;
        }

        card.innerHTML = cardTemplate(drawn[chip.dataset.calSession]);
        card.classList.remove('hidden');

        const box = calendarElement.getBoundingClientRect();
        const at = chip.getBoundingClientRect();
        const left = at.left - box.left + (at.width - card.offsetWidth) / 2;
        // Below the chip, or above it when the window has no room below.
        const above = at.bottom + card.offsetHeight + 8 > window.innerHeight && at.top > card.offsetHeight + 8;

        card.style.left = Math.max(0, Math.min(left, box.width - card.offsetWidth)) + 'px';
        card.style.top = (above ? at.top - box.top - card.offsetHeight - 4 : at.bottom - box.top + 4) + 'px';
    };

    calendarElement.addEventListener('mouseover', showCard);
    calendarElement.addEventListener('focusin', showCard);
    calendarElement.addEventListener('mouseout', hideCard);
    calendarElement.addEventListener('focusout', hideCard);

    const chipTemplate = (row) => {
        const status = statusOfRow(row);
        const orders = Number(row.orders_count ?? 0);
        const url = pageUrlOfRow(row);
        const classes = 'mt-0.5 block truncate rounded px-1 py-0.5 text-center text-[11px] font-medium tabular-nums leading-4 transition ' + (CHIP_CLASSES[status] ?? CHIP_CLASSES.ended);
        const label = shortTime(row.start_time) + '–' + shortTime(row.end_time);
        const title = (row.kind ? row.kind + ' · ' : '') + label + ' · ' + orders + ' order' + (orders === 1 ? '' : 's') + ' · ' + status;
        const hover = ' data-cal-session="' + (drawn.push(row) - 1) + '" aria-label="' + escapeHtml(title) + '" aria-describedby="session-calendar-card"';
        // row.kind / row.mark: only the dashboard, which shows both kinds of session together.
        const inner = escapeHtml(shortTime(row.start_time) + (row.mark ? ' ' + row.mark : ''));

        return url !== ''
            ? '<a href="' + escapeHtml(url) + '"' + hover + ' class="' + classes + '">' + inner + '</a>'
            : '<span tabindex="0"' + hover + ' class="' + classes + '">' + inner + '</span>';
    };

    const renderCalendar = () => {
        // Sunday-first weekday header, built once.
        if (calendarWeekdays && calendarWeekdays.childElementCount === 0) {
            const sunday = new Date(2023, 0, 1);

            calendarWeekdays.innerHTML = Array.from({ length: 7 }, (unused, index) => {
                const day = new Date(sunday.getFullYear(), sunday.getMonth(), sunday.getDate() + index);

                return '<div class="py-2">' + escapeHtml(day.toLocaleDateString('en-US', { weekday: 'short' })) + '</div>';
            }).join('');
        }

        if (calendarTitle) {
            calendarTitle.textContent = calendarMonth.toLocaleDateString('en-US', { month: 'long', year: 'numeric' });
        }

        // The filtered rows (search and status filter), grouped by their day.
        const byDay = new Map();

        for (const row of getRows()) {
            const key = String(row.order_date ?? '').slice(0, 10);

            if (!byDay.has(key)) {
                byDay.set(key, []);
            }

            byDay.get(key).push(row);
        }

        for (const rows of byDay.values()) {
            rows.sort((a, b) => String(a.start_time).localeCompare(String(b.start_time)));
        }

        // Six whole weeks, starting on the Sunday on or before the 1st.
        const first = new Date(calendarMonth.getFullYear(), calendarMonth.getMonth(), 1);
        const todayKey = dayKey(new Date());
        const cells = [];

        drawn = [];
        hideCard();

        for (let index = 0; index < 42; index += 1) {
            const date = new Date(first.getFullYear(), first.getMonth(), 1 - first.getDay() + index);
            const key = dayKey(date);
            const inMonth = date.getMonth() === first.getMonth();
            const today = key === todayKey;
            const sessions = byDay.get(key) ?? [];

            cells.push(
                '<div class="min-h-[4rem] min-w-0 p-0.5 ' + (inMonth ? 'bg-white dark:bg-gray-800' : 'bg-gray-50 dark:bg-gray-800/60') + '">'
                + '<span class="inline-flex h-6 min-w-[1.5rem] items-center justify-center rounded-full px-1 text-xs font-medium tabular-nums '
                + (today ? 'bg-indigo-600 text-white' : (inMonth ? 'text-gray-700 dark:text-gray-200' : 'text-gray-400 dark:text-gray-500')) + '"'
                + (today ? ' aria-current="date"' : '') + '>' + date.getDate() + '</span>'
                + sessions.map(chipTemplate).join('')
                + '</div>'
            );
        }

        calendarGrid.innerHTML = cells.join('');
    };

    calendarElement.addEventListener('click', (event) => {
        const nav = event.target.closest('[data-cal-nav]')?.dataset.calNav;

        if (!nav) {
            return;
        }

        if (nav === 'today') {
            calendarMonth = new Date(new Date().getFullYear(), new Date().getMonth(), 1);
        } else {
            calendarMonth = new Date(calendarMonth.getFullYear(), calendarMonth.getMonth() + (nav === 'next' ? 1 : -1), 1);
        }

        renderCalendar();
    });

    renderCalendar();

    return renderCalendar;
};
