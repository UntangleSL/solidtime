import { PLAYWRIGHT_BASE_URL } from '../playwright/config';
import { test } from '../playwright/fixtures';
import type { TestContext } from '../playwright/fixtures';
import { expect } from '@playwright/test';
import type { APIResponse, Locator, Page } from '@playwright/test';
import {
    createClientViaApi,
    createProjectMemberViaApi,
    createPublicProjectViaApi,
    getMembersViaApi,
} from './utils/api';

// Fork browser proofs of Phase 9 (people assignment and occupancy): an Admin creates a holiday calendar
// and assigns it to a person (PEOP-03); a project manager assigns hours and is blocked above the
// person's free hours (PEOP-01, PEOP-02, D-04); an employee sees their assignment on the Dashboard and
// marks days off (PEOP-03, PEOP-06); the project manager and the employee see hours only, never money
// (PEOP-05, D-09, D-10); the Owner changes a person's hours from the Occupancy tab through the
// per-person panel (owner request 2026-12-03). Phase 10: the Owner marks a person as having no minimum
// hours and plans them without a limit, and that person sees it on the Dashboard (FLEX-01, FLEX-02).
//
// The test users run in UTC, so the date pickers show UTC months; the server decides the current month
// in Europe/Madrid. Months sent to the server are computed in Europe/Madrid here; the two only differ
// in the last hour or two of a month.

const HOUR = 3600;

/** The first day of the server's current month (Europe/Madrid), YYYY-MM-DD. */
function serverMonth(): string {
    const parts = new Intl.DateTimeFormat('en-CA', {
        timeZone: 'Europe/Madrid',
        year: 'numeric',
        month: '2-digit',
    }).formatToParts(new Date());
    const year = parts.find((part) => part.type === 'year')?.value ?? '';
    const month = parts.find((part) => part.type === 'month')?.value ?? '';
    return `${year}-${month}-01`;
}

/**
 * The first weekday between the 8th and the 14th of the UTC month `offset` months from now, as
 * YYYY-MM-DD. Mid-month, so it never sits next to a month edge.
 */
function weekdayOfMonth(offset: number): string {
    const now = new Date();
    for (let day = 8; day <= 14; day++) {
        const date = new Date(Date.UTC(now.getUTCFullYear(), now.getUTCMonth() + offset, day));
        if (date.getUTCDay() >= 1 && date.getUTCDay() <= 5) {
            return date.toISOString().slice(0, 10);
        }
    }
    throw new Error('A week always has a weekday');
}

/** Months since year 0 of a YYYY-MM-DD date, to count the pages between two months. */
function monthIndex(isoDate: string): number {
    return Number(isoDate.slice(0, 4)) * 12 + Number(isoDate.slice(5, 7));
}

/**
 * A request to a fork web route with the page's session (the routes live in the web group, never under
 * api/, so they need the session cookie and the XSRF token, not the API token).
 */
async function webRequest(
    page: Page,
    method: 'post' | 'put',
    path: string,
    data: Record<string, unknown>
): Promise<APIResponse> {
    const cookies = await page.context().cookies(PLAYWRIGHT_BASE_URL);
    const xsrf = cookies.find((cookie) => cookie.name === 'XSRF-TOKEN');
    return page.request[method](`${PLAYWRIGHT_BASE_URL}${path}`, {
        headers: {
            'X-XSRF-TOKEN': xsrf ? decodeURIComponent(xsrf.value) : '',
            Accept: 'application/json',
        },
        data,
    });
}

/** The Owner gives the member a 40 h working week in force since January of last year. */
async function setWorkWeek(page: Page, ctx: TestContext, memberId: string) {
    const response = await webRequest(
        page,
        'post',
        `/profitability/organizations/${ctx.orgId}/settings/people/${memberId}/work-weeks`,
        {
            effective_from: `${new Date().getUTCFullYear() - 1}-01-01`,
            weekly_seconds: 40 * HOUR,
            target_percent: 80,
        }
    );
    expect(response.status()).toBe(201);
}

/** The Owner makes the member project manager of the project. */
async function makeProjectManager(
    page: Page,
    ctx: TestContext,
    projectId: string,
    memberId: string
) {
    const response = await webRequest(
        page,
        'post',
        `/profitability/organizations/${ctx.orgId}/settings/projects/${projectId}/managers`,
        { member_id: memberId }
    );
    expect(response.status()).toBe(204);
}

/** The Owner assigns the member hours on the project in the server's current month. */
async function assignHours(
    page: Page,
    ctx: TestContext,
    projectId: string,
    memberId: string,
    hours: number
) {
    const response = await webRequest(
        page,
        'put',
        `/profitability/organizations/${ctx.orgId}/projects/${projectId}/assignments`,
        { cells: [{ member_id: memberId, month: serverMonth(), planned_seconds: hours * HOUR }] }
    );
    expect(response.status()).toBe(204);
}

/** A billable public project of a fresh client, with the employee as project member. */
async function billableProject(ctx: TestContext, name: string, memberId: string) {
    const client = await createClientViaApi(ctx, { name: `${name} client` });
    const project = await createPublicProjectViaApi(ctx, {
        name,
        is_billable: true,
        client_id: client.id,
    });
    await createProjectMemberViaApi(ctx, project.id, { member_id: memberId });
    return project;
}

async function memberName(ctx: TestContext, memberId: string): Promise<string> {
    const members = await getMembersViaApi(ctx);
    const name = members.find((member) => member.id === memberId)?.name;
    expect(name).toBeTruthy();
    return name as string;
}

/**
 * Opens a DatePicker and picks `date` (YYYY-MM-DD). The calendar opens on the picker's value (or
 * today when empty), so it first pages from the month it shows to the date's month. Days are found
 * by Reka's `data-value` (the cell's ISO date; outside days of the neighbouring months excluded).
 *
 * A day that is already selected is not clicked: Reka's single-date calendar deselects it, the
 * DatePicker ignores a deselect and stays open. It happens in the days off dialog, where To moves
 * along with From and so already holds the day. The value is right, so Escape closes the calendar,
 * as a person would.
 */
async function pickDate(page: Page, picker: Locator, date: string) {
    await picker.getByRole('button').first().click();
    const firstCell = page.getByRole('gridcell').first();
    await expect(firstCell).toBeVisible({ timeout: 5000 });
    const days = page.getByRole('gridcell').locator('[data-value]:not([data-outside-view])');
    const shown = await days.first().getAttribute('data-value');
    expect(shown).toBeTruthy();
    const pages = monthIndex(date) - monthIndex(shown as string);
    for (let click = 0; click < Math.abs(pages); click++) {
        await page.getByRole('button', { name: pages > 0 ? 'Next page' : 'Previous page' }).click();
    }
    const day = page
        .getByRole('gridcell')
        .locator(`[data-value="${date}"]:not([data-outside-view])`);
    await expect(day).toBeVisible();
    if ((await day.getAttribute('data-selected')) !== null) {
        await page.keyboard.press('Escape');
    } else {
        await day.click();
    }
    await expect(firstCell).not.toBeVisible();
}

/** No money label and no currency symbol in the element (D-09, D-10). */
async function expectNoMoney(element: Locator) {
    for (const money of ['Amount', 'Cost', 'Margin']) {
        await expect(element).not.toContainText(money);
    }
    await expect(element).not.toContainText(/[€$£]/);
}

test('admin creates a holiday calendar and assigns it to a person', async ({
    page,
    ctx,
    employee,
}) => {
    const employeeName = await memberName(ctx, employee.memberId);

    // The Owner creates the "Madrid" calendar from Settings; the editor opens on it
    await page.goto(`${PLAYWRIGHT_BASE_URL}/profitability?view=settings`);
    const card = page.getByTestId('profitability-holiday-calendars-card');
    await expect(card).toBeVisible();
    await card.getByTestId('profitability-add-calendar').click();
    await page.getByTestId('profitability-calendar-name-input').fill('Madrid');
    await Promise.all([
        page.waitForResponse(
            (response) =>
                response.url().endsWith('/settings/calendars') &&
                response.request().method() === 'POST' &&
                response.status() === 201
        ),
        page.getByTestId('profitability-create-calendar-submit').click(),
    ]);
    await expect(page.getByText('Holiday calendar created.')).toBeVisible();
    const editor = page.getByTestId('profitability-holiday-calendar-dialog');
    await expect(editor.getByTestId('profitability-calendar-rename-input')).toHaveValue('Madrid');
    // The create dialog hands the focus back while it closes, which would close the date picker
    await expect(page.getByTestId('profitability-create-calendar')).toHaveCount(0);

    // A weekday holiday next month
    await pickDate(page, editor.getByTestId('profitability-holiday-date'), weekdayOfMonth(1));
    await editor.getByTestId('profitability-holiday-name').fill('Founders Day');
    await Promise.all([
        page.waitForResponse(
            (response) =>
                response.url().endsWith('/holidays') &&
                response.request().method() === 'POST' &&
                response.status() === 201
        ),
        editor.getByTestId('profitability-add-holiday').click(),
    ]);
    await expect(page.getByText('Holiday added.')).toBeVisible();
    await page.getByTestId('profitability-calendar-close').click();
    await expect(editor).toHaveCount(0);

    const calendarRow = card
        .getByTestId('profitability-calendar-row')
        .filter({ hasText: 'Madrid' });
    await expect(calendarRow).toBeVisible();

    // The People table: the employee follows "Madrid" from now on
    const personRow = page.locator(
        `[data-testid="profitability-settings-person-row"][data-member-id="${employee.memberId}"]`
    );
    await expect(personRow).toContainText(employeeName);
    await personRow.getByTestId('profitability-settings-person-calendar').click();
    await Promise.all([
        page.waitForResponse(
            (response) =>
                response.url().includes(`/people/${employee.memberId}/calendar`) &&
                response.request().method() === 'PUT' &&
                response.status() === 200
        ),
        page.getByRole('option', { name: 'Madrid' }).click(),
    ]);
    await expect(page.getByText('Holiday calendar updated.')).toBeVisible();
    await expect(personRow.getByTestId('profitability-settings-person-calendar')).toContainText(
        'Madrid'
    );
});

test('a project manager assigns hours and is blocked above free hours', async ({
    page,
    ctx,
    employee,
}) => {
    // Arrange: the employee works 40 h a week and manages the project
    const employeeName = await memberName(ctx, employee.memberId);
    const project = await billableProject(ctx, 'Assigned project', employee.memberId);
    await setWorkWeek(page, ctx, employee.memberId);
    await makeProjectManager(page, ctx, project.id, employee.memberId);

    // The project manager opens the project and edits its assignments
    const managerPage = employee.page;
    await managerPage.goto(`${PLAYWRIGHT_BASE_URL}/projects/${project.id}`);
    const card = managerPage.getByTestId('profitability-assignments-card');
    await expect(card).toBeVisible();
    await card.getByTestId('profitability-assignments-edit').click();
    await card.getByRole('button', { name: 'Add person' }).click();
    await managerPage
        .getByTestId('profitability-assignments-person-option')
        .filter({ hasText: employeeName })
        .click();

    // More hours than a month holds: the cell says how many are free and saving is blocked (D-04)
    const row = card.locator(
        `[data-testid="profitability-assignments-row"][data-member-id="${employee.memberId}"]`
    );
    const cell = row.getByTestId('profitability-assignments-cell').first();
    await cell.fill('999');
    await cell.press('Tab');
    const cellError = row.getByTestId('profitability-assignments-cell-error').first();
    await expect(cellError).toBeVisible();
    await expect(cellError).toContainText(employeeName);
    await expect(cellError).toContainText('has only');
    await expect(cellError).toContainText('free');
    const save = card.getByTestId('profitability-assignments-save');
    await expect(save).toHaveText(/Save assignments/);
    await expect(save).toBeDisabled();

    // Within the free hours: the block lifts and the assignment saves
    await cell.fill('8');
    await cell.press('Tab');
    await expect(row.getByTestId('profitability-assignments-cell-error')).toHaveCount(0);
    await expect(save).toBeEnabled();
    await Promise.all([
        managerPage.waitForResponse(
            (response) =>
                response.url().includes(`/projects/${project.id}/assignments`) &&
                response.request().method() === 'PUT' &&
                response.status() === 204
        ),
        save.click(),
    ]);
    await expect(managerPage.getByText('Assignments saved.')).toBeVisible();
    await expect(card.getByTestId('profitability-assignments-save')).toHaveCount(0);
    await expect(row.getByTestId('profitability-assignments-value').first()).toContainText('8');
});

test('an employee sees the assignment on the Dashboard and marks days off', async ({
    page,
    ctx,
    employee,
}) => {
    // Arrange: the Owner assigns the employee 8 h on the project this month
    const project = await billableProject(ctx, 'Dashboard project', employee.memberId);
    await setWorkWeek(page, ctx, employee.memberId);
    await assignHours(page, ctx, project.id, employee.memberId, 8);

    // The Dashboard card lists the project with its hours
    const employeePage = employee.page;
    await employeePage.goto(`${PLAYWRIGHT_BASE_URL}/dashboard`);
    await expect(employeePage.getByTestId('dashboard_view')).toBeVisible();
    const card = employeePage.getByTestId('profitability-my-assignments-card');
    await expect(card).toBeVisible();
    const projectRow = card
        .getByTestId('profitability-my-assignments-row')
        .filter({ hasText: 'Dashboard project' });
    await expect(projectRow).toBeVisible();
    await expect(projectRow.getByTestId('profitability-my-assignments-assigned')).toContainText(
        '8'
    );

    // "Manage days off" opens the employee's own dialog; a weekday this month is marked off
    await card.getByTestId('profitability-my-assignments-manage-days-off').click();
    const dialog = employeePage.getByTestId('profitability-days-off-dialog');
    await expect(dialog).toBeVisible();
    await expect(employeePage.getByText('My days off')).toBeVisible();
    await expect(dialog.getByTestId('profitability-days-off-empty')).toBeVisible();
    const day = weekdayOfMonth(0);
    await pickDate(employeePage, dialog.getByTestId('profitability-days-off-from'), day);
    await pickDate(employeePage, dialog.getByTestId('profitability-days-off-to'), day);
    const [added] = await Promise.all([
        employeePage.waitForResponse(
            (response) =>
                response.url().endsWith('/me/days-off') &&
                response.request().method() === 'POST' &&
                response.status() === 201
        ),
        dialog.getByTestId('profitability-days-off-add').click(),
    ]);
    expect(added.request().postDataJSON()).toMatchObject({ starts_on: day, ends_on: day });
    await expect(employeePage.getByText('Days off added.')).toBeVisible();
    await expect(dialog.getByTestId('profitability-days-off-row')).toHaveCount(1);

    // Back on the card: the days off line of this month
    await employeePage.getByTestId('profitability-days-off-close').click();
    await expect(dialog).toHaveCount(0);
    await expect(card.getByTestId('profitability-my-assignments-days-off-count')).toBeVisible();
    await expect(card.getByTestId('profitability-my-assignments-days-off-count')).toContainText(
        'Days off this month'
    );
});

test('a person without minimum hours is planned without a limit', async ({
    page,
    ctx,
    employee,
}) => {
    // Arrange: nobody set a working week for the employee, so without the mark nothing could be planned
    const employeeName = await memberName(ctx, employee.memberId);
    const project = await billableProject(ctx, 'Flexible project', employee.memberId);

    // The Owner marks the employee from Settings; the date is already the first of this month
    await page.goto(`${PLAYWRIGHT_BASE_URL}/profitability?view=settings`);
    const personRow = page.locator(
        `[data-testid="profitability-settings-person-row"][data-member-id="${employee.memberId}"]`
    );
    await personRow.getByTestId('profitability-settings-edit-person').click();
    const dialog = page.getByTestId('profitability-person-dialog');
    await expect(dialog).toBeVisible();
    await dialog.getByLabel('No minimum hours').check();
    await expect(dialog.getByTestId('profitability-work-week-hours')).toHaveCount(0);
    await expect(dialog.getByTestId('profitability-work-week-target')).toHaveCount(0);
    const [added] = await Promise.all([
        page.waitForResponse(
            (response) =>
                response.url().endsWith(`/people/${employee.memberId}/work-weeks`) &&
                response.request().method() === 'POST' &&
                response.status() === 201
        ),
        dialog.getByTestId('profitability-add-work-week').click(),
    ]);
    expect(Object.keys(added.request().postDataJSON()).sort()).toEqual([
        'effective_from',
        'no_minimum',
    ]);
    await expect(dialog.getByTestId('profitability-work-week-row')).toContainText(
        'No minimum hours'
    );
    await page.getByTestId('profitability-person-close').click();
    await expect(dialog).toHaveCount(0);
    await expect(personRow).toContainText('No minimum hours');

    // 60 h on the project: no limit is shown and the assignment saves
    await page.goto(`${PLAYWRIGHT_BASE_URL}/projects/${project.id}`);
    const card = page.getByTestId('profitability-assignments-card');
    await expect(card).toBeVisible();
    await card.getByTestId('profitability-assignments-edit').click();
    await card.getByRole('button', { name: 'Add person' }).click();
    await page
        .getByTestId('profitability-assignments-person-option')
        .filter({ hasText: employeeName })
        .click();
    const row = card.locator(
        `[data-testid="profitability-assignments-row"][data-member-id="${employee.memberId}"]`
    );
    const cell = row.getByTestId('profitability-assignments-cell').first();
    await cell.fill('60');
    await cell.press('Tab');
    await expect(row.getByTestId('profitability-assignments-free').first()).toHaveText(
        'No minimum hours'
    );
    await expect(row.getByTestId('profitability-assignments-cell-error')).toHaveCount(0);
    const save = card.getByTestId('profitability-assignments-save');
    await expect(save).toBeEnabled();
    await Promise.all([
        page.waitForResponse(
            (response) =>
                response.url().includes(`/projects/${project.id}/assignments`) &&
                response.request().method() === 'PUT' &&
                response.status() === 204
        ),
        save.click(),
    ]);
    await expect(page.getByText('Assignments saved.')).toBeVisible();

    // The employee sees the 60 h on the Dashboard, and that nothing is asked of them
    const employeePage = employee.page;
    await employeePage.goto(`${PLAYWRIGHT_BASE_URL}/dashboard`);
    const dashboardCard = employeePage.getByTestId('profitability-my-assignments-card');
    await expect(
        dashboardCard
            .getByTestId('profitability-my-assignments-row')
            .filter({ hasText: 'Flexible project' })
            .getByTestId('profitability-my-assignments-assigned')
    ).toContainText('60');
    await expect(dashboardCard.getByTestId('profitability-my-assignments-no-minimum')).toHaveText(
        'No minimum hours'
    );
});

test('the project manager and the employee see no money', async ({ page, ctx, employee }) => {
    // Arrange: the employee manages the project and has 8 h on it this month
    const employeeName = await memberName(ctx, employee.memberId);
    const project = await billableProject(ctx, 'Hours only project', employee.memberId);
    await setWorkWeek(page, ctx, employee.memberId);
    await makeProjectManager(page, ctx, project.id, employee.memberId);
    await assignHours(page, ctx, project.id, employee.memberId, 8);

    // As project manager: the Occupancy view, hours per person, no money (D-09)
    const employeePage = employee.page;
    await employeePage.goto(`${PLAYWRIGHT_BASE_URL}/profitability?view=occupancy`);
    const occupancy = employeePage.getByTestId('profitability-occupancy-view');
    await expect(occupancy).toBeVisible();
    await expect(occupancy.getByTestId('profitability-occupancy-table')).toContainText(
        employeeName
    );
    await expectNoMoney(occupancy);

    // As employee: the Dashboard card, own hours only, no money (D-10)
    await employeePage.goto(`${PLAYWRIGHT_BASE_URL}/dashboard`);
    const card = employeePage.getByTestId('profitability-my-assignments-card');
    await expect(
        card
            .getByTestId('profitability-my-assignments-row')
            .filter({ hasText: 'Hours only project' })
    ).toBeVisible();
    await expectNoMoney(card);
});

test("the owner changes a person's hours from the Occupancy tab", async ({
    page,
    ctx,
    employee,
}) => {
    // Arrange: the employee works 40 h a week and has 8 h this month on the project
    const employeeName = await memberName(ctx, employee.memberId);
    const project = await billableProject(ctx, 'Dedication project', employee.memberId);
    await setWorkWeek(page, ctx, employee.memberId);
    await assignHours(page, ctx, project.id, employee.memberId, 8);

    // The Owner opens the Occupancy tab and clicks the employee's name
    await page.goto(`${PLAYWRIGHT_BASE_URL}/profitability?view=occupancy`);
    const occupancyRow = page.locator(
        `[data-testid="profitability-occupancy-row"][data-member-id="${employee.memberId}"]`
    );
    await occupancyRow.getByTestId('profitability-occupancy-open-person').click();
    const dialog = page.getByTestId('profitability-person-assignments-dialog');
    await expect(dialog).toBeVisible();
    const projectRow = dialog.locator(
        `[data-testid="profitability-person-assignments-row"][data-project-id="${project.id}"]`
    );
    const cell = projectRow.getByTestId('profitability-person-assignments-cell').first();
    await expect(cell).toHaveValue(/^8([.,]0+)?$/);

    // More hours than the month holds: the free-hours message and Save disabled (D-04)
    await cell.fill('999');
    await cell.press('Tab');
    const cellError = projectRow.getByTestId('profitability-person-assignments-cell-error');
    await expect(cellError).toBeVisible();
    await expect(cellError).toContainText(employeeName);
    await expect(cellError).toContainText('has only');
    const save = dialog.getByTestId('profitability-person-assignments-save');
    await expect(save).toBeDisabled();

    // 12 h fit: one batched save, then the Occupancy row shows the new total
    await cell.fill('12');
    await cell.press('Tab');
    await expect(projectRow.getByTestId('profitability-person-assignments-cell-error')).toHaveCount(
        0
    );
    await expect(save).toBeEnabled();
    await Promise.all([
        page.waitForResponse(
            (response) =>
                response.url().includes(`/people/${employee.memberId}/assignments`) &&
                response.request().method() === 'PUT' &&
                response.status() === 204
        ),
        save.click(),
    ]);
    await expect(page.getByText('Assignments saved.')).toBeVisible();
    await dialog.getByTestId('profitability-person-assignments-close').click();
    await expect(dialog).toHaveCount(0);
    // The cell reads a share of the available hours: the 12 h are in the value text of its meter
    await expect(
        occupancyRow.getByTestId('profitability-allocation-meter').first()
    ).toHaveAttribute('aria-valuetext', /^12 h of .+ assigned/);
});
