import { PLAYWRIGHT_BASE_URL } from '../playwright/config';
import { test } from '../playwright/fixtures';
import type { TestContext } from '../playwright/fixtures';
import { expect } from '@playwright/test';
import type { APIResponse, Locator, Page } from '@playwright/test';
import {
    createClientViaApi,
    createProjectMemberViaApi,
    createPublicProjectViaApi,
    createTimeEntryWithTimestampsViaApi,
    getMembersViaApi,
    getTimeEntriesViaApi,
    setupTestContext,
} from './utils/api';
import { assertThatTimerIsStopped, startOrStopTimerWithButton } from './utils/currentTimeEntry';

// Fork browser proofs of Phase 9.1 (way of working): the Owner saves the closing rules and an employee
// closes, is locked out and reopens the month (WORK-01, WORK-03, WORK-04); an employee moves part of
// an entry of last month to another project and its project page shows it (WORK-02, WORK-05); the
// employee and the project manager see hours only, never money, on the Dashboard card, the Move hours
// dialog, the Month review and Occupancy (D-09, D-10).
//
// A new organization has no closing settings, so nothing is locked until a test saves them. The server
// decides every month and day in Europe/Madrid and runs on the real clock, so dates are computed from
// it here and every state is set up through the product's own routes.

const HOUR = 3600;

const MONTH_NAMES = 'Jan Feb Mar Apr May Jun Jul Aug Sep Oct Nov Dec'.split(' ');

// Three users are set up and a whole flow runs, which the default 20 s does not cover.
test.describe.configure({ timeout: 60 * 1000 });

/** Today on the server's calendar (Europe/Madrid), YYYY-MM-DD. */
function serverToday(): string {
    const parts = new Intl.DateTimeFormat('en-CA', {
        timeZone: 'Europe/Madrid',
        year: 'numeric',
        month: '2-digit',
        day: '2-digit',
    }).formatToParts(new Date());
    const part = (type: string) => parts.find((entry) => entry.type === type)?.value ?? '';
    return `${part('year')}-${part('month')}-${part('day')}`;
}

/** The first day of the server's current month, YYYY-MM-DD. */
function serverMonth(): string {
    return `${serverToday().slice(0, 7)}-01`;
}

/** The first day of the month `offset` months from `month`. */
function addMonths(month: string, offset: number): string {
    const date = new Date(
        Date.UTC(Number(month.slice(0, 4)), Number(month.slice(5, 7)) - 1 + offset, 1)
    );
    return date.toISOString().slice(0, 10);
}

/** The first weekday from the 8th of the month: mid-month, so it never sits next to a month edge. */
function weekdayOf(month: string): string {
    for (let day = 8; day <= 14; day++) {
        const date = new Date(`${month.slice(0, 7)}-${String(day).padStart(2, '0')}T00:00:00Z`);
        if (date.getUTCDay() >= 1 && date.getUTCDay() <= 5) {
            return date.toISOString().slice(0, 10);
        }
    }
    throw new Error('A week always has a weekday');
}

/** "Jan 2027" for 2027-01-01, as the app writes a month. */
function monthName(month: string): string {
    return `${MONTH_NAMES[Number(month.slice(5, 7)) - 1]} ${month.slice(0, 4)}`;
}

/** "7 Feb 2027" for the day `days` after the last day of the month, as the app writes a date. */
function dayAfterMonth(month: string, days: number): string {
    const date = new Date(Date.UTC(Number(month.slice(0, 4)), Number(month.slice(5, 7)), 0 + days));
    return `${date.getUTCDate()} ${monthName(date.toISOString().slice(0, 10))}`;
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

/** The Owner saves the closing rules (Settings, "Month closing") through the web route. */
async function saveClosingRules(
    page: Page,
    ctx: TestContext,
    rules: { close_days: number; review_days: number; first_month: string }
) {
    const response = await webRequest(
        page,
        'put',
        `/profitability/organizations/${ctx.orgId}/settings/closing`,
        { ...rules, first_month: rules.first_month.slice(0, 7) }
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

/** No money label and no currency symbol in the element (D-09, D-10). */
async function expectNoMoney(element: Locator) {
    for (const money of ['Amount', 'Cost', 'Margin']) {
        await expect(element).not.toContainText(money);
    }
    await expect(element).not.toContainText(/[€$£]/);
}

test('an owner sets the closing rules and an employee closes and reopens the month', async ({
    page,
    ctx,
    employee,
}) => {
    const month = serverMonth();
    await setWorkWeek(page, ctx, employee.memberId);

    // The Owner chooses the current month as the first one that closes, sees its dates and saves
    await page.goto(`${PLAYWRIGHT_BASE_URL}/profitability?view=settings`);
    const closing = page.getByTestId('profitability-settings-closing');
    await closing.getByTestId('profitability-closing-first-month').click();
    await page.getByRole('option', { name: monthName(month), exact: true }).click();
    const preview = closing.getByTestId('profitability-settings-closing-preview');
    await expect(preview).toContainText(`Dates for ${monthName(month)}`);
    // The default 7 days to close
    await expect(preview).toContainText(dayAfterMonth(month, 7));
    await Promise.all([
        page.waitForResponse(
            (response) =>
                response.url().endsWith('/settings/closing') &&
                response.request().method() === 'PUT' &&
                response.status() === 204
        ),
        closing.getByTestId('profitability-settings-closing-save').click(),
    ]);
    await expect(page.getByText('Closing dates saved.')).toBeVisible();

    // The employee closes the month early, after seeing the hours that are still missing
    const employeePage = employee.page;
    await employeePage.goto(`${PLAYWRIGHT_BASE_URL}/dashboard`);
    const line = employeePage.locator(
        `[data-testid="profitability-my-month"][data-month="${month}"]`
    );
    await expect(line).toHaveAttribute('data-state', 'open');
    await line.getByRole('button', { name: 'Close month early' }).click();
    const dialog = employeePage.getByTestId('profitability-close-month-dialog');
    await expect(dialog.getByTestId('profitability-close-month-missing')).toHaveText(
        /^\s*[1-9][\d.,]* h\s*$/
    );
    await expectNoMoney(dialog);
    await Promise.all([
        employeePage.waitForResponse(
            (response) =>
                response.url().endsWith(`/me/months/${month.slice(0, 7)}/close`) &&
                response.request().method() === 'POST' &&
                response.status() === 204
        ),
        employeePage.getByTestId('profitability-close-month-confirm').click(),
    ]);
    await expect(line).toHaveAttribute('data-state', 'closed');
    await expect(line).toContainText('Closed by you');

    // No time can be logged today while the month is closed
    const employeeCtx = {
        ...(await setupTestContext(employeePage)),
        orgId: ctx.orgId,
        memberId: employee.memberId,
    };
    const today = serverToday();
    const logTimeToday = () =>
        employeeCtx.request.post(
            `${PLAYWRIGHT_BASE_URL}/api/v1/organizations/${ctx.orgId}/time-entries`,
            {
                data: {
                    member_id: employee.memberId,
                    start: `${today}T12:00:00Z`,
                    end: `${today}T13:00:00Z`,
                    billable: false,
                    type: 'work',
                },
            }
        );
    const refused = await logTimeToday();
    expect(refused.status()).toBe(400);
    expect((await refused.json()).key).toBe('time_entry_month_closed');

    // Reopened, the same request succeeds
    await Promise.all([
        employeePage.waitForResponse(
            (response) =>
                response.url().endsWith(`/me/months/${month.slice(0, 7)}/close`) &&
                response.request().method() === 'DELETE' &&
                response.status() === 204
        ),
        line.getByRole('button', { name: 'Reopen month' }).click(),
    ]);
    await expect(line).toHaveAttribute('data-state', 'open');
    expect((await logTimeToday()).status()).toBe(201);
});

test('a refused drag and a refused timer start leave the screen as it was', async ({
    page,
    ctx,
    employee,
}) => {
    // Arrange: one hour of the employee today, in a month that the employee has closed
    const month = serverMonth();
    const today = serverToday();
    await setWorkWeek(page, ctx, employee.memberId);
    await createTimeEntryWithTimestampsViaApi(
        { ...ctx, memberId: employee.memberId },
        { description: 'Locked hour', start: `${today}T10:00:00Z`, end: `${today}T11:00:00Z` }
    );
    await saveClosingRules(page, ctx, { close_days: 7, review_days: 23, first_month: month });
    const employeePage = employee.page;
    const closed = await webRequest(
        employeePage,
        'post',
        `/profitability/organizations/${ctx.orgId}/me/months/${month.slice(0, 7)}/close`,
        {}
    );
    expect(closed.status()).toBe(204);
    const message = employeePage.getByText(
        `You closed ${monthName(month)}. Reopen it on your Dashboard to change its time.`
    );
    const refusal = (method: string) =>
        employeePage.waitForResponse(
            (response) =>
                response.url().includes('/time-entries') &&
                response.request().method() === method &&
                response.status() === 400
        );

    // Act and assert: the dragged entry goes back to its place
    await employeePage.goto(`${PLAYWRIGHT_BASE_URL}/calendar`);
    const event = employeePage.locator('.fc-event').filter({ hasText: 'Locked hour' }).first();
    await event.scrollIntoViewIfNeeded();
    await expect(event).toBeVisible();
    const before = (await event.boundingBox())!;
    const x = before.x + before.width / 2;
    const y = before.y + before.height / 2;
    await employeePage.mouse.move(x, y);
    await employeePage.mouse.down();
    await employeePage.mouse.move(x, y + 2 * before.height, { steps: 15 });
    await Promise.all([refusal('PUT'), employeePage.mouse.up()]);
    await expect(message.first()).toBeVisible();
    await expect
        .poll(async () => Math.abs(((await event.boundingBox())?.y ?? 0) - before.y))
        .toBeLessThan(3);

    // Act and assert: the timer does not run
    await employeePage.goto(`${PLAYWRIGHT_BASE_URL}/dashboard`);
    await Promise.all([refusal('POST'), startOrStopTimerWithButton(employeePage)]);
    await expect(message.first()).toBeVisible();
    await assertThatTimerIsStopped(employeePage);
});

test('an employee moves part of an entry of last month and the project shows it', async ({
    page,
    ctx,
    employee,
}) => {
    // With 1 close day and 90 review days last month is in review, except on two days. On the 1st it
    // is still open. On a 31st it is already final under the default lengths (7 and 23 days) that a
    // new organization starts with, and a final month can not be chosen. The feature tests cover both
    // states with a fixed clock.
    const dayOfMonth = Number(serverToday().slice(8, 10));
    test.skip(
        dayOfMonth === 1 || dayOfMonth === 31,
        'Last month can not be put in review on the 1st or the 31st of a month'
    );

    const lastMonth = addMonths(serverMonth(), -1);
    const month = lastMonth.slice(0, 7);
    const employeeName = await memberName(ctx, employee.memberId);
    const source = await billableProject(ctx, 'Move source', employee.memberId);
    const target = await billableProject(ctx, 'Move target', employee.memberId);
    await setWorkWeek(page, ctx, employee.memberId);

    // Before any lock: 8 h of the employee on the first project last month
    const employeeEntries = { ...ctx, memberId: employee.memberId };
    const day = weekdayOf(lastMonth);
    const entry = await createTimeEntryWithTimestampsViaApi(employeeEntries, {
        start: `${day}T08:00:00Z`,
        end: `${day}T16:00:00Z`,
        projectId: source.id,
    });
    await saveClosingRules(page, ctx, { close_days: 1, review_days: 90, first_month: lastMonth });

    // The employee opens "Move hours" on last month's line and moves 2 of the 8 h
    const employeePage = employee.page;
    await employeePage.goto(`${PLAYWRIGHT_BASE_URL}/dashboard`);
    const line = employeePage.locator(
        `[data-testid="profitability-my-month"][data-month="${lastMonth}"]`
    );
    await expect(line).toHaveAttribute('data-state', 'review');
    await line.getByRole('button', { name: 'Move hours' }).click();
    const dialog = employeePage.getByTestId('profitability-move-hours-dialog');
    const entryRows = dialog.getByTestId('profitability-move-hours-entry');
    await expect(entryRows).toHaveCount(1);
    await entryRows.getByRole('checkbox').check();
    const part = dialog.getByTestId('profitability-move-hours-part');
    await part.fill('2');
    await part.press('Tab');
    await dialog.getByTestId('profitability-move-hours-target').click();
    await employeePage
        .getByTestId('profitability-move-hours-option')
        .filter({ hasText: 'Move target' })
        .click();

    // Each project before and after, and the total unchanged
    const result = dialog.getByTestId('profitability-move-hours-result');
    const resultCells = (name: string) =>
        result.getByRole('row').filter({ hasText: name }).getByRole('cell');
    await expect(resultCells('Move source')).toHaveText(['8 h', '6 h']);
    await expect(resultCells('Move target')).toHaveText(['0 h', '2 h']);
    await expect(resultCells('Your total (unchanged)')).toHaveText(['8 h', '8 h']);
    await expectNoMoney(dialog);

    const [moved] = await Promise.all([
        employeePage.waitForResponse(
            (response) =>
                response.url().endsWith(`/me/months/${month}/move`) &&
                response.request().method() === 'POST' &&
                response.status() === 204
        ),
        employeePage.getByTestId('profitability-move-hours-confirm').click(),
    ]);
    expect(moved.request().postDataJSON()).toEqual({
        entry_ids: [entry.id],
        project_id: target.id,
        seconds: 2 * HOUR,
    });
    await expect(
        employeePage.getByText('2 h moved to Move target. Your total did not change.')
    ).toBeVisible();
    await expect(entryRows).toHaveCount(2);

    // The stored entries: the first one shortened, the rest on the other project
    const stored = await getTimeEntriesViaApi(employeeEntries);
    expect(
        stored
            .sort((a, b) => a.start.localeCompare(b.start))
            .map((row) => [row.project_id, row.duration])
    ).toEqual([
        [source.id, 6 * HOUR],
        [target.id, 2 * HOUR],
    ]);

    // The Owner opens the target project: its Month review lists the move
    await page.goto(`${PLAYWRIGHT_BASE_URL}/projects/${target.id}?review_month=${month}`);
    const review = page.getByTestId('profitability-month-review');
    await expect(review.getByTestId('profitability-month-review-month')).toHaveText(
        monthName(lastMonth)
    );
    await expect(review.getByTestId('profitability-month-review-state')).toHaveAttribute(
        'data-state',
        'review'
    );
    const move = review.getByTestId('profitability-month-review-move');
    await expect(move).toHaveCount(1);
    await expect(move).toContainText(employeeName);
    await expect(move).toContainText('2 h in from Move source');
});

test('the employee and the project manager see hours only', async ({ page, ctx, employee }) => {
    // Arrange: the employee manages the billable project and has 8 h on it in a month that closes
    const employeeName = await memberName(ctx, employee.memberId);
    const project = await billableProject(ctx, 'Hours only review', employee.memberId);
    await setWorkWeek(page, ctx, employee.memberId);
    await makeProjectManager(page, ctx, project.id, employee.memberId);
    await assignHours(page, ctx, project.id, employee.memberId, 8);
    await saveClosingRules(page, ctx, {
        close_days: 7,
        review_days: 23,
        first_month: serverMonth(),
    });

    // As employee: the Dashboard card with the month line
    const employeePage = employee.page;
    await employeePage.goto(`${PLAYWRIGHT_BASE_URL}/dashboard`);
    const card = employeePage.getByTestId('profitability-my-assignments-card');
    await expect(
        card
            .getByTestId('profitability-my-assignments-row')
            .filter({ hasText: 'Hours only review' })
    ).toBeVisible();
    await expect(card.getByRole('button', { name: 'Close month early' })).toBeVisible();
    await expectNoMoney(card);

    // As project manager: the Month review of the project page
    await employeePage.goto(`${PLAYWRIGHT_BASE_URL}/projects/${project.id}`);
    const review = employeePage.getByTestId('profitability-month-review');
    await expect(review.getByTestId('profitability-month-review-state')).toHaveAttribute(
        'data-state',
        'provisional'
    );
    await expect(
        review.locator(
            `[data-testid="profitability-month-review-row"][data-member-id="${employee.memberId}"]`
        )
    ).toContainText('8 h');
    await expectNoMoney(review);

    // And the Occupancy view
    await employeePage.goto(`${PLAYWRIGHT_BASE_URL}/profitability?view=occupancy`);
    const occupancy = employeePage.getByTestId('profitability-occupancy-view');
    await expect(occupancy.getByTestId('profitability-occupancy-table')).toContainText(
        employeeName
    );
    await expectNoMoney(occupancy);
});
