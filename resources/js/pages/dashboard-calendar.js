// The dashboard's calendar widget: the sessions travel on the element, so nothing is fetched.
import { initSessionCalendar } from '../ui/session-calendar';

const start = () => {
    const source = document.querySelector('[data-calendar-rows]');

    if (!source) {
        return;
    }

    const rows = JSON.parse(source.dataset.calendarRows);

    initSessionCalendar(() => rows);
};

export default start;
