/**
 * Announcements: the confirm popup, the recipient picker and the history, reached through the
 * sidebar (so the page module starts after a soft visit). The server rules are AnnouncementTest.
 */
import { expect, signIn, test } from './support/test.js';

test('staff schedule an announcement for a role, cancel it, then send one now', async ({ page }) => {
    await signIn(page, 'test@example.com');
    await page.goto('/dashboard');
    await page.locator('#app-sidebar a[title="Announcements"]').click();

    const form = page.locator('#announcement-form');
    const history = page.locator('section[aria-labelledby="announcement-history"]');

    await expect(form.locator('#title')).toBeHidden();
    await form.getByRole('radio', { name: /^Schedule announcement/ }).check();
    await form.locator('#title').fill('Holiday');
    await form.locator('#message').fill('Closed on Friday.');
    await form.getByLabel('By role').check();
    await form.locator('#announcement-roles').click();
    await form.getByRole('checkbox', { name: 'Customer' }).check();
    await form.getByRole('button', { name: 'OK', exact: true }).click();
    // The app's own calendar, not the browser's.
    await form.getByRole('button', { name: /^Send Date/ }).click();
    await page.locator('[data-date-panel] [data-next]').click();
    await page.locator('[data-date-panel] [data-day$="-15"]').click();
    // And the app's own time list.
    await form.getByRole('button', { name: /^Send Time/ }).click();
    const times = page.locator('[data-time-panel]');
    await times.getByRole('listbox', { name: 'Hour' }).getByRole('option', { name: '09' }).click();
    await times.getByRole('listbox', { name: 'Minute' }).getByRole('option', { name: '30', exact: true }).click();
    await times.getByRole('listbox', { name: 'AM or PM' }).getByRole('option', { name: 'PM' }).click();
    await times.getByRole('button', { name: 'Done' }).click();
    await expect(form.locator('#send_time')).toHaveValue('21:30');
    await form.getByRole('button', { name: 'Schedule announcement' }).click();
    await page.locator('button[data-confirm-yes]').click();

    await expect(history).toContainText('Roles: Customer');
    await expect(history).toContainText('Scheduled for');

    await history.getByRole('button', { name: 'Cancel announcement' }).click();
    await page.locator('button[data-confirm-yes]').click();
    await expect(history).toContainText('Nothing has been announced yet.');

    await form.getByRole('radio', { name: /^Announce now/ }).check();
    await form.locator('#title').fill('Hello');
    await form.locator('#message').fill('First announcement.');
    await form.getByRole('button', { name: 'Announce now' }).click();
    await page.locator('button[data-confirm-yes]').click();

    await expect(history).toContainText('Everyone');
    await expect(history.locator('li')).toHaveCount(1);
});
