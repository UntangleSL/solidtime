import { PLAYWRIGHT_BASE_URL } from '../playwright/config';
import { test } from '../playwright/fixtures';
import { expect } from '@playwright/test';

// Fork browser proof of Phase 11 (reminders): the Owner finds what is missing in Notifications, its link
// opens the place to solve it, and the choice of emails in the profile survives a reload (REMI-01..04).

test('the owner sees a pending item, opens its link and turns one email off', async ({ page }) => {
    await page.goto(PLAYWRIGHT_BASE_URL + '/dashboard');
    // A new organization: its Owner has no working week yet
    await page.getByRole('link', { name: 'Notifications (1)' }).click();
    await expect(page).toHaveURL(/\/notifications$/);
    const item = page.getByTestId('reminder');
    await expect(item).toHaveCount(1);
    await expect(item).toContainText('1 person without a working week');
    await item.getByRole('link').click();
    await expect(page.getByTestId('profitability-settings-reminders-status')).toHaveText(
        'Emails are off. Nobody gets them.'
    );

    await page.goto(PLAYWRIGHT_BASE_URL + '/user/profile');
    const form = page.getByTestId('reminder-emails');
    await expect(form.getByLabel('Monday summary')).toBeChecked();
    await form.getByLabel('Monday summary').click();
    await form.getByRole('button', { name: 'Save' }).click();
    await expect(form.getByText('Saved.', { exact: true })).toBeVisible();
    await page.reload();
    await expect(form.getByLabel('Monday summary')).not.toBeChecked();
    await expect(form.getByLabel('The month is about to close')).toBeChecked();
});
