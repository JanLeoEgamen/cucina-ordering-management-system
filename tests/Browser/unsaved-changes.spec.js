/**
 * "Discard changes?" (resources/js/ui/unsaved-guard.js): asked only when something was typed.
 */
import { expect, signIn, test } from './support/test.js';

test('closing a drawer or leaving the page asks only when something was typed', async ({ page }) => {
    await signIn(page, 'test@example.com');
    await page.goto('/companies');

    const create = page.locator('#create-company');
    const drawer = page.locator('[data-overlay="create-company-drawer"]');
    const name = page.locator('#create-company-name');
    const backdrop = drawer.locator('> div').first();
    const cancel = drawer.getByRole('button', { name: 'Cancel' });
    const dialog = page.getByRole('alertdialog', { name: 'Discard changes?' });

    // The page's script has run once the table is drawn.
    await expect(page.getByText('Bounty Fresh Inc.')).toBeVisible();

    // Untouched: closes at once.
    await create.click();
    await cancel.click();
    await expect(backdrop).toHaveAttribute('aria-hidden', 'true');

    // Typed: the first click only asks, inline on the button; the second closes.
    await create.click();
    await name.fill('Acme');
    await cancel.click();
    const armed = drawer.getByRole('button', { name: 'Click again to discard' });
    await expect(armed).toBeVisible();
    await expect(backdrop).toHaveAttribute('aria-hidden', 'false');
    await expect(name).toHaveValue('Acme');
    // Typing again puts the button back.
    await name.fill('Acme Foods');
    await expect(cancel).toBeVisible();

    // The X does the same, and a double click is not two decisions.
    const close = drawer.locator('button').first();
    await close.dblclick();
    await expect(backdrop).toHaveAttribute('aria-hidden', 'false');
    await page.waitForTimeout(500);
    await close.click();
    await expect(backdrop).toHaveAttribute('aria-hidden', 'true');

    // A form on a page, left through the sidebar and with Back.
    await page.locator('#app-sidebar a[title="Announcements"]').click();
    await page.locator('#announcement-form input[name="when"][value="now"]').check();
    await page.locator('#announcement-form #title').fill('Holiday');
    await page.locator('#app-sidebar a[title="Dashboard"]').click();
    await dialog.locator('[data-confirm-no]').click();
    await expect(page).toHaveURL(/announcements/);
    await page.goBack();
    await dialog.locator('[data-confirm-no]').click();
    await expect(page).toHaveURL(/announcements/);
    await expect(page.locator('#announcement-form #title')).toHaveValue('Holiday');
    await page.locator('#app-sidebar a[title="Dashboard"]').click();
    await dialog.locator('[data-confirm-yes]').click();
    await expect(page).toHaveURL(/dashboard/);
});
