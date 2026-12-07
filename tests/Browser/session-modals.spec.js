/**
 * The session Create / Edit modals, and the confirmation that opens on top of them.
 */
import { expect, signIn, test } from './support/test.js';

const dialog = (page, selector) => page.locator('[role="dialog"]', { has: page.locator(selector) });

for (const [path, kind] of [['/ready-to-eat-meal-sessions', 'ready-to-eat-meal-session'], ['/pre-order-sessions', 'pre-order-session']]) {
    test(`${path}: Escape closes only the confirmation, saving closes both`, async ({ page }) => {
        await signIn(page, 'test@example.com');
        await page.goto(path);

        const edit = dialog(page, `#edit-${kind}-form`);
        const confirm = dialog(page, '#save-modal-button');

        await page.locator(`#${kind}s-table [data-row-menu-toggle]`).first().click();
        await page.locator(`#${kind}s-table [data-row-action="edit"]`).first().click();
        await expect(edit).toHaveAttribute('aria-hidden', 'false');

        await page.locator(`#edit-${kind}-submit`).click();
        await expect(confirm).toHaveAttribute('aria-hidden', 'false');
        await page.keyboard.press('Escape');
        await expect(confirm).toHaveAttribute('aria-hidden', 'true');
        await expect(edit).toHaveAttribute('aria-hidden', 'false');

        // The click only lands if the confirmation really is on top.
        await page.locator(`#edit-${kind}-submit`).click();
        await page.locator('#save-modal-button').click();
        await expect(edit).toHaveAttribute('aria-hidden', 'true');
        await expect(confirm).toHaveAttribute('aria-hidden', 'true');
    });
}

test('a refused pre-order session stays in its modal with the reason', async ({ page }) => {
    await signIn(page, 'test@example.com');
    await page.goto('/pre-order-sessions');
    await page.locator('#create-pre-order-session').click();

    // Same day and hours as the session of the test data: the server refuses the overlap.
    await page.locator('#create-pre-order-session-form input[name="dish_ids[]"]').first().check();
    await page.locator('#create-pre-order-session-submit').click();
    await page.locator('#save-modal-button').click();

    await expect(page.locator('#create-pre-order-session-errors')).toBeInViewport();
    await expect(dialog(page, '#create-pre-order-session-form')).toHaveAttribute('aria-hidden', 'false');
});
