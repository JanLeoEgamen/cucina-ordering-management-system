/**
 * Snack Cart: staff open a session through its modal, the menu shows it beside the meal session,
 * and one cart holding both becomes two orders. The server rules are SnackCartTest.
 */
import { expect, fixtures, signIn, test } from './support/test.js';

// The session it opens stays on the menu for the specs that run after this one.
test('staff open a snack cart session, and one cart orders from both', async ({ page }) => {
    const { menu } = fixtures();

    await signIn(page, 'test@example.com');
    await page.goto('/snack-cart-sessions');
    await page.locator('#create-ready-to-eat-meal-session').click();

    const form = page.locator('#create-ready-to-eat-meal-session-form');
    await form.locator('#create-start-time').fill('00:00');
    await form.locator('#create-end-time').fill('23:59');
    await form.locator('[data-wizard-next]').click();
    await form.locator('input[name="dish_ids[]"]').first().check();
    await form.locator('[data-wizard-bulk]').fill('5');
    await form.locator('[data-wizard-bulk-apply]').click();
    await form.locator('[data-wizard-next]').click();
    await form.locator('[data-wizard-submit]').click();
    await expect(page.locator('#ready-to-eat-meal-sessions-table tbody [data-row-action="edit"]')).toHaveCount(1);

    await page.goto('/menu');

    const cards = page.locator('[data-dish-card]:visible');
    const everything = await cards.count();

    await page.locator('[data-filter-session="snack_cart"]').click();
    await expect(cards).toHaveCount(1);
    await cards.locator('[data-card-step="1"]').click();

    // The other tab keeps the cart.
    await page.locator('[data-filter-session="ready_to_eat"]').click();
    await expect(cards).toHaveCount(everything - 1);
    await page.locator(`[data-dish-card="${menu.plain}"] [data-card-step="1"]`).click();

    await page.locator('#cart-fab').click();
    await expect(page.locator('#cart-lines [data-line-id]')).toHaveCount(2);
    await page.locator('#checkout-next').click();
    await page.locator('[data-pay-choice="cash"]').click();
    await expect(page.locator('#checkout-split-note')).toBeVisible();
    await page.locator('#checkout-next').click();

    await expect(page.locator('#placed-summary')).toContainText(/ORD-\d{8}-\d{4} & ORD-\d{8}-\d{4}/);
    // No location is set in the test data, so the receipt says "at the cart".
    await expect(page.locator('#placed-summary')).toContainText('Collect your Snack Cart items any time at the cart.');

    await page.goto('/payments');
    await expect(page.getByText('Snack Cart', { exact: true }).filter({ visible: true }).last()).toBeVisible();
    await expect(page.locator('main, body').getByRole('row').filter({ hasText: 'Snack Cart' })).toHaveCount(1);

    await page.goto('/orders');
    await expect(page.locator('#orders-table tbody tr').filter({ hasText: 'Snack Cart' }).first()).toBeVisible();
    await expect(page.locator('#orders-table tbody tr').filter({ hasText: 'Ready-To-Eat' }).first()).toBeVisible();
});
