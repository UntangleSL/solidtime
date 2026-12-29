import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { computed, defineComponent, h } from 'vue';
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils';
import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query';
import axios from 'axios';
import CloseMonthDialog from './CloseMonthDialog.vue';
import DaysOffDialog from './DaysOffDialog.vue';
import MoveHoursDialog from './MoveHoursDialog.vue';
import MyAssignmentsCard from './MyAssignmentsCard.vue';

const { pageProps, addNotification } = vi.hoisted(() => ({
    pageProps: {} as Record<string, unknown>,
    addNotification: vi.fn(),
}));

vi.mock('@inertiajs/vue3', () => ({
    usePage: () => ({ props: pageProps }),
    Link: defineComponent({
        props: { href: { type: String, required: true } },
        setup: (props, { slots }) => {
            return () => h('a', { href: props.href }, slots.default?.());
        },
    }),
}));
vi.mock('@/utils/useUser', () => ({ getCurrentOrganizationId: () => 'org-1' }));
vi.mock('@/utils/useOrganizationQuery', () => ({
    useOrganizationQuery: () => ({
        organization: computed(() => ({ number_format: 'comma-point' })),
    }),
}));
vi.mock('@/utils/notification', () => ({ useNotificationsStore: () => ({ addNotification }) }));
vi.mock('axios', () => ({
    default: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() },
}));

const axiosGet = vi.mocked(axios.get);
const axiosPost = vi.mocked(axios.post);
const axiosDelete = vi.mocked(axios.delete);

const H = 3600;
const ORG_URL = 'https://app.example.test/profitability/organizations/org-1';
const MY_URL = `${ORG_URL}/me/assignments`;
const DAYS_OFF_URL = `${ORG_URL}/me/days-off`;
const MONTHS_URL = `${ORG_URL}/me/months`;

const myAssignmentsLabels = {
    title: 'My assignments',
    columns: {
        project: 'Project',
        assigned: 'Assigned',
        logged: 'Logged',
        remaining: 'Remaining',
    },
    over: ':n h over',
    total: 'Total',
    days_off_count: 'Days off this month: :n',
    manage_days_off: 'Manage days off',
    empty_title: 'No hours assigned to you in :month',
    empty_body: 'When a manager assigns you to a project, your hours show here.',
    error: 'Couldn’t load your assignments. Try again.',
    try_again: 'Try again',
    meter_valuetext: 'Logged :logged of :assigned',
};

const daysOffLabels = {
    title_self: 'My days off',
    title_admin: ':name: days off and overrides',
    calendar_line: 'Holiday calendar: :calendar',
    no_calendar_line: 'No holiday calendar',
    year: 'Year',
    legend: 'Days off',
    from: 'From',
    to: 'To',
    add: 'Add days off',
    helper_self: 'No approval needed. Weekends and holidays in your calendar are skipped.',
    working_days: 'Working days: :n',
    admin_badge: 'Set by an Admin',
    remove_aria: 'Remove days off :range',
    empty: 'No days off in :year.',
    holidays_legend: 'Holidays in :year',
    holidays_empty_self: 'You have no holiday calendar. Ask an Admin to assign one.',
    close: 'Close days off',
    toasts: { added: 'Days off added.', removed: 'Days off removed.' },
    load_error: 'Couldn’t load your days off. Check your connection and try again.',
    save_error: 'Couldn’t save your changes. Nothing was changed. Try again.',
    try_again: 'Try again',
};

function daysOffPayload() {
    return {
        data: {
            calendar: { id: 'c-1', name: 'Madrid' },
            days_off: [],
            admin_days_off: [],
            holidays: [],
        },
        meta: { year: 2027, today: '2027-03-15', current_month: '2027-03-01' },
    };
}

function payload(overrides: Record<string, unknown> = {}) {
    return {
        data: {
            month: '2027-03-01',
            projects: [
                {
                    project_id: 'p-1',
                    name: 'Acme web',
                    color: '#ef5350',
                    assigned_seconds: 40 * H,
                    logged_seconds: 12 * H,
                },
                {
                    project_id: 'p-2',
                    name: 'Beta support',
                    color: '#42a5f5',
                    assigned_seconds: 10 * H,
                    logged_seconds: 15 * H,
                },
            ],
            days_off_count: 3,
            ...overrides,
        },
        meta: { current_month: '2027-03-01', today: '2027-03-15' },
    };
}

let wrapper: VueWrapper | null = null;
let queryClient: QueryClient;

function mountCard() {
    queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    wrapper = mount(MyAssignmentsCard, {
        attachTo: document.body,
        global: { plugins: [[VueQueryPlugin, { queryClient }]] },
    });
    return wrapper;
}

function byTestId(testid: string): HTMLElement[] {
    return Array.from(document.body.querySelectorAll<HTMLElement>(`[data-testid="${testid}"]`));
}

function one(testid: string): HTMLElement {
    const element = byTestId(testid)[0];
    if (!element) throw new Error(`No element ${testid}`);
    return element;
}

function serveGets(myAssignments: unknown) {
    axiosGet.mockImplementation((url: string) => {
        if (url === MY_URL) return Promise.resolve({ data: myAssignments });
        if (url === DAYS_OFF_URL) return Promise.resolve({ data: daysOffPayload() });
        return Promise.reject(new Error(`Unexpected GET ${url}`));
    });
}

function calls(url: string): number {
    return axiosGet.mock.calls.filter(([called]) => called === url).length;
}

function text(testid: string): string[] {
    return byTestId(testid).map((element) => (element.textContent ?? '').trim());
}

beforeEach(() => {
    vi.clearAllMocks();
    pageProps.workPlanning = {
        enabled: true,
        urls: { my_assignments: MY_URL, days_off: DAYS_OFF_URL },
        labels: { my_assignments: myAssignmentsLabels, days_off: daysOffLabels },
    };
    pageProps.profitability = { enabled: false };
    serveGets(payload());
});

afterEach(() => {
    wrapper?.unmount();
    wrapper = null;
    document.body.innerHTML = '';
});

describe('MyAssignmentsCard', () => {
    it('lists this month’s projects with assigned, logged and remaining hours and a total', async () => {
        mountCard();
        await flushPromises();
        expect(axiosGet).toHaveBeenCalledWith(MY_URL);
        expect(byTestId('profitability-my-assignments-card')).toHaveLength(1);
        expect(one('profitability-my-assignments-card').textContent).toContain('My assignments');
        // Without the months URL the current month is a name only
        expect(text('profitability-my-month-text')).toEqual(['Mar 2027']);
        expect(text('profitability-my-assignments-name')).toEqual(['Acme web', 'Beta support']);
        expect(one('profitability-my-assignments-name').getAttribute('title')).toBe('Acme web');
        expect(text('profitability-my-assignments-assigned')).toEqual(['40 h', '10 h']);
        expect(text('profitability-my-assignments-logged')).toEqual(['12 h', '15 h']);
        const totalRow = one('profitability-my-assignments-total');
        expect(
            Array.from(totalRow.querySelectorAll('[role="cell"]')).map((cell) =>
                (cell.textContent ?? '').trim()
            )
        ).toEqual(['Total', '50 h', '27 h', '28 h']);
        expect(totalRow.className).toContain('font-semibold');
        const table = document.body.querySelector('[role="table"]');
        expect(table?.getAttribute('aria-label')).toBe('My assignments');
        expect(
            Array.from(document.body.querySelectorAll('[role="columnheader"]')).map((header) =>
                (header.textContent ?? '').trim()
            )
        ).toEqual(['Project', 'Assigned', 'Logged', 'Remaining']);
    });

    it('shows remaining as the 600 value with a compact meter of logged against assigned', async () => {
        mountCard();
        await flushPromises();
        const remaining = one('profitability-my-assignments-remaining');
        expect(remaining.textContent?.trim()).toBe('28 h');
        expect(remaining.className).toContain('font-semibold');
        const meters = byTestId('profitability-allocation-meter');
        expect(meters).toHaveLength(2);
        expect(meters[0]?.getAttribute('data-size')).toBe('sm');
        expect(meters[0]?.getAttribute('aria-valuenow')).toBe(String(12 * H));
        expect(meters[0]?.getAttribute('aria-valuemax')).toBe(String(40 * H));
        expect(meters[0]?.getAttribute('aria-valuetext')).toBe('Logged 12 h of 40 h');
    });

    it('marks a project logged beyond its assignment with the amber "n h over" warning', async () => {
        mountCard();
        await flushPromises();
        const rows = byTestId('profitability-my-assignments-row');
        expect(rows.map((row) => row.getAttribute('data-over'))).toEqual(['false', 'true']);
        const over = one('profitability-my-assignments-over');
        expect(over.textContent?.trim()).toBe('5 h over');
        expect(over.className).toContain('text-amber-800');
        expect(over.querySelector('svg')).not.toBeNull();
        expect(
            rows[1]?.querySelector('[data-testid="profitability-allocation-meter-over"]')
        ).not.toBeNull();
        // Only the row within its assignment shows a remaining value
        expect(byTestId('profitability-my-assignments-remaining')).toHaveLength(1);
    });

    it('renders nothing and asks nothing when workPlanning is disabled', async () => {
        pageProps.workPlanning = { enabled: false };
        mountCard();
        await flushPromises();
        expect(byTestId('profitability-my-assignments-card')).toHaveLength(0);
        expect(axiosGet).not.toHaveBeenCalled();
    });

    it('renders nothing when the endpoint answers 404, without retrying', async () => {
        axiosGet.mockRejectedValue(
            Object.assign(new Error('Not Found'), { response: { status: 404 } })
        );
        mountCard();
        await vi.waitFor(() =>
            expect(byTestId('profitability-my-assignments-card')).toHaveLength(0)
        );
        expect(axiosGet).toHaveBeenCalledTimes(1);
    });

    it('shows a spinner while loading and one line with Try again on an error', async () => {
        let reject: (reason: unknown) => void = () => {};
        const serverError = Object.assign(new Error('Server Error'), { response: { status: 500 } });
        axiosGet.mockReturnValueOnce(
            new Promise((_, rejectPromise) => {
                reject = rejectPromise;
            })
        );
        // The card retries a non-404 error once: that retry fails too
        axiosGet.mockRejectedValueOnce(serverError);
        mountCard();
        await flushPromises();
        expect(byTestId('profitability-my-assignments-loading')).toHaveLength(1);
        reject(serverError);
        await vi.waitFor(() =>
            expect(byTestId('profitability-my-assignments-error')).toHaveLength(1)
        );
        expect(axiosGet).toHaveBeenCalledTimes(2);
        const errorLine = one('profitability-my-assignments-error');
        expect(errorLine.textContent).toContain('Couldn’t load your assignments. Try again.');
        const button = errorLine.querySelector('button');
        expect(button?.textContent?.trim()).toBe('Try again');
        button?.click();
        await vi.waitFor(() =>
            expect(byTestId('profitability-my-assignments-row')).toHaveLength(2)
        );
    });

    it('never shows money: no amount, cost, margin or currency symbol', async () => {
        mountCard();
        await flushPromises();
        const cardText = one('profitability-my-assignments-card').textContent ?? '';
        expect(cardText).not.toMatch(/amount|cost|margin/i);
        expect(cardText).not.toMatch(/[€$£¥]|EUR|USD/);
    });

    it('shows the days-off count and opens My days off in self mode from the footer link', async () => {
        const card = mountCard();
        await flushPromises();
        expect(text('profitability-my-assignments-days-off-count')).toEqual([
            'Days off this month: 3',
        ]);
        // The dialog mounts on first use only: nothing about days off is asked before
        expect(card.findComponent(DaysOffDialog).exists()).toBe(false);
        expect(calls(DAYS_OFF_URL)).toBe(0);

        const link = one('profitability-my-assignments-manage-days-off');
        expect(link.tagName).toBe('BUTTON');
        expect(link.textContent?.trim()).toBe('Manage days off');
        expect(link.className).toContain('text-accent-500');
        expect(link.querySelector('svg')).not.toBeNull();
        link.click();
        await flushPromises();

        const dialog = card.findComponent(DaysOffDialog);
        expect(dialog.exists()).toBe(true);
        expect(dialog.props('mode')).toBe('self');
        expect(dialog.props('show')).toBe(true);
        expect(calls(DAYS_OFF_URL)).toBe(1);
        expect(byTestId('profitability-days-off-dialog')).toHaveLength(1);
        expect(document.body.textContent).toContain('My days off');
    });

    it('closes the dialog and returns focus to the link', async () => {
        const card = mountCard();
        await flushPromises();
        one('profitability-my-assignments-manage-days-off').click();
        await flushPromises();

        card.findComponent(DaysOffDialog).vm.$emit('close');
        await flushPromises();

        expect(card.findComponent(DaysOffDialog).props('show')).toBe(false);
        expect(document.activeElement).toBe(one('profitability-my-assignments-manage-days-off'));
    });

    it('refreshes the days-off count after days off are added from the dialog', async () => {
        mountCard();
        await flushPromises();
        expect(calls(MY_URL)).toBe(1);
        one('profitability-my-assignments-manage-days-off').click();
        await flushPromises();

        axiosPost.mockResolvedValueOnce({
            status: 201,
            data: {
                data: {
                    id: 'd-1',
                    starts_on: '2027-03-16',
                    ends_on: '2027-03-16',
                    working_days: 1,
                },
                meta: { over_allocated: [] },
            },
        });
        // The second GET of the card carries the new count
        serveGets(payload({ days_off_count: 4 }));
        one('profitability-days-off-add').click();
        await flushPromises();

        expect(axiosPost).toHaveBeenCalledWith(DAYS_OFF_URL, {
            starts_on: '2027-03-16',
            ends_on: '2027-03-16',
        });
        await vi.waitFor(() =>
            expect(text('profitability-my-assignments-days-off-count')).toEqual([
                'Days off this month: 4',
            ])
        );
        expect(calls(MY_URL)).toBe(2);
    });

    it('shows the compact empty state for a month without assignments and keeps the footer', async () => {
        serveGets(payload({ projects: [], days_off_count: 2 }));
        mountCard();
        await flushPromises();
        const empty = one('profitability-my-assignments-empty');
        expect(empty.className).toContain('py-6');
        expect(empty.textContent).toContain('No hours assigned to you in Mar 2027');
        expect(empty.textContent).toContain(
            'When a manager assigns you to a project, your hours show here.'
        );
        expect(byTestId('profitability-my-assignments-table')).toHaveLength(0);
        expect(byTestId('profitability-my-assignments-total')).toHaveLength(0);
        expect(text('profitability-my-assignments-days-off-count')).toEqual([
            'Days off this month: 2',
        ]);
        expect(byTestId('profitability-my-assignments-manage-days-off')).toHaveLength(1);
    });

    it('keeps the shown figures when a background refresh fails', async () => {
        const card = mountCard();
        await flushPromises();
        axiosGet.mockRejectedValue(
            Object.assign(new Error('Server Error'), { response: { status: 500 } })
        );
        await card.vm.$nextTick();
        // Trigger the refetch the way a days-off save does
        await queryClient.invalidateQueries({ queryKey: ['profitability', 'org-1'] });
        await flushPromises();
        expect(byTestId('profitability-my-assignments-error')).toHaveLength(0);
        expect(byTestId('profitability-my-assignments-row')).toHaveLength(2);
    });
});

const monthLabels = {
    open_ended: 'Close it by :date. After that it closes by itself.',
    closed: 'Closed by you. You can reopen it until :date.',
    review: 'Closed. You can move hours between projects until :date.',
    missing: 'Missing hours: :h',
    close: 'Close month',
    reopen: 'Reopen month',
    move: 'Move hours',
    progress: 'Working days completed: :done of :total',
    open_current: 'Closes by itself on :date.',
    closed_current: 'Closed by you: no new time until you reopen it, by :date at the latest.',
    close_early: 'Close month early',
    close_aria: 'Close month: :month',
    close_early_aria: 'Close month early: :month',
    reopen_aria: 'Reopen month: :month',
    error: 'Couldn’t load your months.',
    closed_toast: ':month closed. You can reopen it until :date.',
    reopened_toast: ':month is open again. It closes by itself on :date.',
    save_error: 'Couldn’t change the month.',
};

function monthRow(month: string, state: string, overrides: Record<string, unknown> = {}) {
    return {
        month,
        state,
        closes_on: '2027-03-07',
        review_ends_on: '2027-03-30',
        available_seconds: 160 * H,
        logged_seconds: 152 * H,
        missing_seconds: 8 * H,
        ...overrides,
    };
}

function monthsPayload(ended: unknown[], locksApply = true, current: unknown = null) {
    return {
        data: { ended, current },
        meta: { current_month: '2027-03-01', today: '2027-03-03', locks_apply: locksApply },
    };
}

function serverError() {
    return Object.assign(new Error('Server Error'), { response: { status: 500 } });
}

/** The card with months: `state` is read on every request, so a test changes it after a save. */
function serveMonths(state: {
    ended: unknown[];
    locksApply?: boolean;
    current?: unknown;
    assignments?: Record<string, unknown>;
}) {
    axiosGet.mockImplementation((url: string) => {
        if (url === MY_URL) return Promise.resolve({ data: payload(state.assignments) });
        if (url === MONTHS_URL) {
            return Promise.resolve({
                data: monthsPayload(state.ended, state.locksApply, state.current),
            });
        }
        if (url === `${MONTHS_URL}/2027-01/entries`) {
            return Promise.resolve({
                data: {
                    data: {
                        month: '2027-01-01',
                        state: 'review',
                        review_ends_on: '2027-03-09',
                        recorded_seconds: 0,
                        available_seconds: null,
                        logged_seconds: 0,
                        entries: [],
                        targets: [],
                    },
                    meta: { today: '2027-03-03' },
                },
            });
        }
        const detail = url.startsWith(`${MONTHS_URL}/`) ? url.slice(MONTHS_URL.length + 1) : null;
        if (detail === '2027-02' || detail === '2027-03') {
            return Promise.resolve({
                data: {
                    data: {
                        ...monthRow(`${detail}-01`, 'open'),
                        without_project: { seconds: 0, entries: [] },
                        working_days_left: 0,
                        timer_running: false,
                    },
                    meta: { locks_apply: true },
                },
            });
        }
        return Promise.reject(new Error(`Unexpected GET ${url}`));
    });
}

/** The lines of ended months; the current month (Mar 2027) has its own tests. */
function monthLines(): [string | null, string | null][] {
    return byTestId('profitability-my-month')
        .map((line): [string | null, string | null] => [
            line.getAttribute('data-month'),
            line.getAttribute('data-state'),
        ])
        .filter(([month]) => month !== '2027-03-01');
}

function currentLine(): HTMLElement {
    const line = byTestId('profitability-my-month').find(
        (element) => element.getAttribute('data-month') === '2027-03-01'
    );
    if (!line) throw new Error('No current month line');
    return line;
}

/** The text of each cell of the row with the test id. */
function cells(testid: string): string[] {
    return Array.from(one(testid).querySelectorAll('[role="cell"]')).map((cell) =>
        (cell.textContent ?? '').trim()
    );
}

/** A working week: 8 of 20 days completed, so 64 of 160 available hours. */
const monthFigures = {
    available_seconds: 160 * H,
    elapsed_seconds: 64 * H,
    working_days: 20,
    elapsed_working_days: 8,
    other_logged_seconds: 0,
    unassigned_seconds: 110 * H,
};

function lineButton(month: string): HTMLButtonElement {
    const button = document.body.querySelector<HTMLButtonElement>(
        `[data-testid="profitability-my-month"][data-month="${month}"] button`
    );
    if (!button) throw new Error(`No button for ${month}`);
    return button;
}

describe('MyAssignmentsCard months', () => {
    beforeEach(() => {
        pageProps.workPlanning = {
            enabled: true,
            urls: { my_assignments: MY_URL, days_off: DAYS_OFF_URL, my_months: MONTHS_URL },
            labels: {
                my_assignments: {
                    ...myAssignmentsLabels,
                    month: monthLabels,
                    close: {
                        title: 'Close :month?',
                        available: 'Available',
                        logged: 'Logged',
                        missing: 'Missing hours',
                        keep_open: 'Keep month open',
                        confirm: 'Close month',
                    },
                    move: { title: 'Move hours: :month', back: 'Back to Dashboard' },
                },
                days_off: daysOffLabels,
            },
        };
        axiosPost.mockResolvedValue({ status: 204 });
        axiosDelete.mockResolvedValue({ status: 204 });
    });

    it('lists one line per ended month above the table, in the server’s order', async () => {
        serveMonths({
            ended: [monthRow('2027-02-01', 'open'), monthRow('2027-01-01', 'review')],
        });
        mountCard();
        await flushPromises();
        expect(monthLines()).toEqual([
            ['2027-02-01', 'open'],
            ['2027-01-01', 'review'],
        ]);
        const line = byTestId('profitability-my-month')[0]!;
        const table = one('profitability-my-assignments-table');
        expect(line.compareDocumentPosition(table) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
        expect(lineButton('2027-01-01').textContent?.trim()).toBe('Move hours');
    });

    it('shows no line for an empty list or a final month', async () => {
        serveMonths({ ended: [monthRow('2027-01-01', 'final')] });
        mountCard();
        await flushPromises();
        expect(calls(MONTHS_URL)).toBe(1);
        expect(monthLines()).toEqual([]);
        expect(byTestId('profitability-my-assignments-table')).toHaveLength(1);
        expect(byTestId('profitability-my-months-error')).toHaveLength(0);
    });

    it('keeps one spinner until assignments and months have both answered', async () => {
        let answer: (value: unknown) => void = () => {};
        axiosGet.mockImplementation((url: string) =>
            url === MY_URL
                ? Promise.resolve({ data: payload() })
                : new Promise((resolve) => {
                      answer = resolve;
                  })
        );
        mountCard();
        await flushPromises();
        expect(byTestId('profitability-my-assignments-loading')).toHaveLength(1);
        expect(byTestId('profitability-my-assignments-table')).toHaveLength(0);
        answer({ data: monthsPayload([monthRow('2027-02-01', 'open')]) });
        await flushPromises();
        expect(byTestId('profitability-my-assignments-loading')).toHaveLength(0);
        expect(monthLines()).toHaveLength(1);
        expect(byTestId('profitability-my-assignments-table')).toHaveLength(1);
    });

    it('says when the months can not be loaded and keeps the table', async () => {
        axiosGet.mockImplementation((url: string) =>
            url === MY_URL ? Promise.resolve({ data: payload() }) : Promise.reject(serverError())
        );
        mountCard();
        await vi.waitFor(() => expect(byTestId('profitability-my-months-error')).toHaveLength(1));
        expect(one('profitability-my-months-error').textContent).toContain(
            'Couldn’t load your months.'
        );
        expect(byTestId('profitability-my-assignments-table')).toHaveLength(1);
        serveMonths({ ended: [monthRow('2027-02-01', 'open')] });
        one('profitability-my-months-error').querySelector('button')?.click();
        expect(byTestId('profitability-my-assignments-table')).toHaveLength(1);
        await flushPromises();
        expect(monthLines()).toHaveLength(1);
        expect(byTestId('profitability-my-months-error')).toHaveLength(0);
    });

    it('keeps the month lines when the assignments fail', async () => {
        axiosGet.mockImplementation((url: string) =>
            url === MONTHS_URL
                ? Promise.resolve({ data: monthsPayload([monthRow('2027-02-01', 'open')]) })
                : Promise.reject(serverError())
        );
        mountCard();
        await vi.waitFor(() =>
            expect(byTestId('profitability-my-assignments-error')).toHaveLength(1)
        );
        expect(monthLines()).toHaveLength(1);
    });

    it('closes a month from the dialog and puts focus on its Reopen month button', async () => {
        const state = { ended: [monthRow('2027-02-01', 'open')] };
        serveMonths(state);
        const card = mountCard();
        await flushPromises();
        expect(card.findComponent(CloseMonthDialog).exists()).toBe(false);

        lineButton('2027-02-01').click();
        await flushPromises();
        expect(calls(`${MONTHS_URL}/2027-02`)).toBe(1);
        expect(axiosPost).not.toHaveBeenCalled();

        state.ended = [monthRow('2027-02-01', 'closed')];
        one('profitability-close-month-confirm').click();
        await flushPromises();
        await new Promise((resolve) => setTimeout(resolve, 10));

        expect(axiosPost).toHaveBeenCalledWith(`${MONTHS_URL}/2027-02/close`);
        expect(card.findComponent(CloseMonthDialog).props('show')).toBe(false);
        expect(addNotification).toHaveBeenCalledWith(
            'success',
            'Feb 2027 closed. You can reopen it until 7 Mar 2027.'
        );
        expect(calls(MONTHS_URL)).toBe(2);
        expect(monthLines()).toEqual([['2027-02-01', 'closed']]);
        expect(document.activeElement).toBe(lineButton('2027-02-01'));
        expect(lineButton('2027-02-01').textContent?.trim()).toBe('Reopen month');
    });

    it('returns focus to the line when the dialog is left, and asks again on the next opening', async () => {
        serveMonths({ ended: [monthRow('2027-02-01', 'open')] });
        mountCard();
        await flushPromises();
        lineButton('2027-02-01').click();
        await flushPromises();
        one('profitability-close-month-keep').click();
        await flushPromises();
        expect(document.activeElement).toBe(lineButton('2027-02-01'));
        lineButton('2027-02-01').click();
        await flushPromises();
        expect(calls(`${MONTHS_URL}/2027-02`)).toBe(2);
        expect(axiosPost).not.toHaveBeenCalled();
    });

    it('reopens without a dialog, disabling the other month buttons meanwhile', async () => {
        const state = {
            ended: [monthRow('2027-02-01', 'closed'), monthRow('2027-01-01', 'open')],
        };
        serveMonths(state);
        let answer: (value: unknown) => void = () => {};
        axiosDelete.mockReturnValueOnce(
            new Promise((resolve) => {
                answer = resolve;
            })
        );
        const card = mountCard();
        await flushPromises();
        lineButton('2027-02-01').click();
        await flushPromises();
        expect(axiosDelete).toHaveBeenCalledWith(`${MONTHS_URL}/2027-02/close`);
        expect(card.findComponent(CloseMonthDialog).exists()).toBe(false);
        expect(lineButton('2027-02-01').disabled).toBe(true);
        expect(lineButton('2027-01-01').disabled).toBe(true);

        state.ended = [monthRow('2027-02-01', 'open'), monthRow('2027-01-01', 'open')];
        answer({ status: 204 });
        await flushPromises();
        expect(addNotification).toHaveBeenCalledWith(
            'success',
            'Feb 2027 is open again. It closes by itself on 7 Mar 2027.'
        );
        expect(lineButton('2027-01-01').disabled).toBe(false);
        expect(document.activeElement).toBe(lineButton('2027-02-01'));
        expect(lineButton('2027-02-01').textContent?.trim()).toBe('Close month');
    });

    it('moves focus to the card title when the reopened line is gone', async () => {
        const state = { ended: [monthRow('2027-02-01', 'closed')] as unknown[] };
        serveMonths(state);
        mountCard();
        await flushPromises();
        state.ended = [];
        lineButton('2027-02-01').click();
        await flushPromises();
        expect(document.activeElement?.tagName).toBe('H3');
        expect(document.activeElement?.textContent?.trim()).toBe('My assignments');
    });

    it('shows the server’s refusal of a reopen as an error toast and refetches', async () => {
        const state = { ended: [monthRow('2027-02-01', 'closed')] };
        serveMonths(state);
        const message = 'The time to close or reopen Feb 2027 ended on 7 Mar 2027.';
        axiosDelete.mockRejectedValueOnce(
            Object.assign(new Error('Unprocessable'), {
                response: { status: 422, data: { message, errors: { month: [message] } } },
            })
        );
        mountCard();
        await flushPromises();
        state.ended = [monthRow('2027-02-01', 'review')];
        lineButton('2027-02-01').click();
        await flushPromises();
        expect(addNotification).toHaveBeenCalledWith('error', message);
        expect(monthLines()).toEqual([['2027-02-01', 'review']]);
    });

    it.each([true, false])(
        'opens Move hours of a month in review and returns focus to it (locks apply: %s)',
        async (locksApply) => {
            serveMonths({ ended: [monthRow('2027-01-01', 'review')], locksApply });
            const card = mountCard();
            await flushPromises();
            // Mounted on first use: nothing about the month's entries is asked before
            expect(card.findComponent(MoveHoursDialog).exists()).toBe(false);
            expect(calls(`${MONTHS_URL}/2027-01/entries`)).toBe(0);

            lineButton('2027-01-01').focus();
            lineButton('2027-01-01').click();
            await flushPromises();
            const dialog = card.findComponent(MoveHoursDialog);
            expect(dialog.props('month')).toBe('2027-01-01');
            expect(dialog.props('show')).toBe(true);
            expect(calls(`${MONTHS_URL}/2027-01/entries`)).toBe(1);

            one('profitability-move-hours-back').click();
            await flushPromises();
            await new Promise((resolve) => setTimeout(resolve, 10));
            expect(dialog.props('show')).toBe(false);
            expect(document.activeElement).toBe(lineButton('2027-01-01'));
        }
    );

    it('focuses the card title when the month of Move hours is gone on leaving', async () => {
        const state = { ended: [monthRow('2027-01-01', 'review')] as unknown[] };
        serveMonths(state);
        const card = mountCard();
        await flushPromises();
        lineButton('2027-01-01').focus();
        lineButton('2027-01-01').click();
        await flushPromises();
        state.ended = [];
        await queryClient.invalidateQueries({ queryKey: ['profitability', 'org-1'] });
        await flushPromises();
        card.findComponent(MoveHoursDialog).vm.$emit('close');
        await flushPromises();
        await new Promise((resolve) => setTimeout(resolve, 10));
        expect(document.activeElement?.tagName).toBe('H3');
    });
});

describe('MyAssignmentsCard pace, other projects and current month', () => {
    const currentOpen = () => monthRow('2027-03-01', 'open', { missing_seconds: 100 * H });

    function project(
        project_id: string,
        assigned_seconds: number,
        logged_seconds: number
    ): Record<string, unknown> {
        return {
            project_id,
            name: project_id,
            color: '#ef5350',
            assigned_seconds,
            logged_seconds,
        };
    }

    beforeEach(() => {
        pageProps.workPlanning = {
            enabled: true,
            urls: { my_assignments: MY_URL, days_off: DAYS_OFF_URL, my_months: MONTHS_URL },
            labels: {
                my_assignments: {
                    ...myAssignmentsLabels,
                    pace: { on: 'On pace', behind: ':n h behind', ahead: ':n h ahead' },
                    other_projects: 'Other projects',
                    unassigned: 'Unassigned hours: :h',
                    no_minimum: 'No minimum hours',
                    month: monthLabels,
                    close: { title: 'Close :month?', keep_open: 'Keep month open' },
                },
                days_off: daysOffLabels,
            },
        };
    });

    it('puts a neutral pace line under the meter, and none under a project that is over', async () => {
        serveMonths({ ended: [], assignments: monthFigures });
        mountCard();
        await flushPromises();
        // 40 h x 64 / 160 = 16 h expected, 12 h logged: exactly the 4 h tolerance
        expect(text('profitability-my-assignments-pace')).toEqual(['On pace']);
        const pace = one('profitability-my-assignments-pace');
        expect(pace.className).toContain('text-xs');
        expect(pace.className).toContain('text-text-secondary');
        expect(pace.className).not.toContain('amber');
        expect(pace.querySelector('svg')).toBeNull();
        const rows = byTestId('profitability-my-assignments-row');
        const meter = rows[0]!.querySelector('[data-testid="profitability-allocation-meter"]')!;
        expect(meter.compareDocumentPosition(pace) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
        expect(
            rows[1]!.querySelector('[data-testid="profitability-my-assignments-over"]')
        ).not.toBeNull();
        expect(rows[1]!.contains(pace)).toBe(false);
    });

    it('says how far behind or ahead a project is', async () => {
        serveMonths({
            ended: [],
            assignments: {
                ...monthFigures,
                projects: [project('p-behind', 40 * H, 10 * H), project('p-ahead', 20 * H, 13 * H)],
            },
        });
        mountCard();
        await flushPromises();
        expect(text('profitability-my-assignments-pace')).toEqual(['6 h behind', '5 h ahead']);
    });

    it('shows no pace, progress or unassigned hours without a working week', async () => {
        serveMonths({
            ended: [],
            current: monthRow('2027-03-01', 'open', {
                available_seconds: null,
                missing_seconds: null,
            }),
            assignments: {
                available_seconds: null,
                elapsed_seconds: null,
                working_days: 0,
                elapsed_working_days: 0,
                other_logged_seconds: 0,
                unassigned_seconds: null,
            },
        });
        mountCard();
        await flushPromises();
        expect(byTestId('profitability-my-assignments-pace')).toHaveLength(0);
        expect(byTestId('profitability-my-assignments-unassigned')).toHaveLength(0);
        expect(byTestId('profitability-my-month-missing')).toHaveLength(0);
        expect(currentLine().textContent).not.toContain('Working days completed');
        expect(currentLine().textContent).toContain('Closes by itself on 7 Mar 2027.');
        expect(one('profitability-my-assignments-footer').textContent).not.toContain('0 h');
    });

    it('says "No minimum hours" in the footer where the unassigned hours would be', async () => {
        serveMonths({
            ended: [],
            assignments: {
                available_seconds: null,
                no_minimum: true,
                elapsed_seconds: null,
                working_days: 0,
                elapsed_working_days: 0,
                other_logged_seconds: 0,
                unassigned_seconds: null,
                projects: [project('p-1', 60 * H, 10 * H)],
            },
        });
        mountCard();
        await flushPromises();
        expect(text('profitability-my-assignments-no-minimum')).toEqual(['No minimum hours']);
        expect(text('profitability-my-assignments-assigned')).toEqual(['60 h']);
        expect(byTestId('profitability-my-assignments-unassigned')).toHaveLength(0);
    });

    it('keeps the unassigned hours of a mixed month', async () => {
        serveMonths({ ended: [], assignments: { ...monthFigures, no_minimum: true } });
        mountCard();
        await flushPromises();
        expect(byTestId('profitability-my-assignments-no-minimum')).toHaveLength(0);
        expect(byTestId('profitability-my-assignments-unassigned')).toHaveLength(1);
    });

    it('adds an Other projects row before Total, with its hours in the Logged total', async () => {
        serveMonths({
            ended: [],
            assignments: { ...monthFigures, other_logged_seconds: 3 * H },
        });
        mountCard();
        await flushPromises();
        expect(cells('profitability-my-assignments-other')).toEqual([
            'Other projects',
            '—',
            '3 h',
            '—',
        ]);
        expect(cells('profitability-my-assignments-total')).toEqual([
            'Total',
            '50 h',
            '30 h',
            '28 h',
        ]);
        const other = one('profitability-my-assignments-other');
        const totalRow = one('profitability-my-assignments-total');
        expect(
            other.compareDocumentPosition(totalRow) & Node.DOCUMENT_POSITION_FOLLOWING
        ).toBeTruthy();
    });

    it('has no Other projects row at zero', async () => {
        serveMonths({ ended: [], assignments: monthFigures });
        mountCard();
        await flushPromises();
        expect(byTestId('profitability-my-assignments-other')).toHaveLength(0);
    });

    it('renders a table for other projects when nothing is assigned', async () => {
        serveMonths({
            ended: [],
            assignments: { ...monthFigures, projects: [], other_logged_seconds: 3 * H },
        });
        mountCard();
        await flushPromises();
        expect(byTestId('profitability-my-assignments-empty')).toHaveLength(0);
        expect(byTestId('profitability-my-assignments-table')).toHaveLength(1);
        expect(cells('profitability-my-assignments-total')).toEqual(['Total', '0 h', '3 h', '0 h']);
    });

    it('puts unassigned hours first in the footer, also in the empty state', async () => {
        serveMonths({
            ended: [],
            assignments: { ...monthFigures, projects: [], unassigned_seconds: 120 * H },
        });
        mountCard();
        await flushPromises();
        expect(byTestId('profitability-my-assignments-empty')).toHaveLength(1);
        expect(text('profitability-my-assignments-unassigned')).toEqual([
            'Unassigned hours: 120 h',
        ]);
        const footer = one('profitability-my-assignments-footer').textContent ?? '';
        expect(footer.indexOf('Unassigned hours')).toBeLessThan(footer.indexOf('Days off'));
    });

    it('shows the working days of the current month and offers to close it early', async () => {
        serveMonths({ ended: [], current: currentOpen(), assignments: monthFigures });
        const card = mountCard();
        await flushPromises();
        const line = currentLine();
        expect(line.textContent).toContain('Mar 2027 · Working days completed: 8 of 20');
        expect(line.textContent).toContain('Closes by itself on 7 Mar 2027.');
        // Missing hours of a month in progress never show on the card (UI-D32)
        expect(byTestId('profitability-my-month-missing')).toHaveLength(0);
        const button = lineButton('2027-03-01');
        expect(button.textContent?.trim()).toBe('Close month early');
        expect(button.getAttribute('aria-label')).toBe('Close month early: Mar 2027');
        const table = one('profitability-my-assignments-table');
        expect(line.compareDocumentPosition(table) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();

        button.click();
        await flushPromises();
        expect(card.findComponent(CloseMonthDialog).props('month')).toBe('2027-03-01');
        expect(calls(`${MONTHS_URL}/2027-03`)).toBe(1);
        expect(axiosPost).not.toHaveBeenCalled();
    });

    it('offers to reopen a current month closed early, without missing hours', async () => {
        serveMonths({
            ended: [],
            current: monthRow('2027-03-01', 'closed', { missing_seconds: 100 * H }),
            assignments: monthFigures,
        });
        mountCard();
        await flushPromises();
        expect(currentLine().textContent).toContain(
            'Closed by you: no new time until you reopen it, by 7 Mar 2027 at the latest.'
        );
        expect(byTestId('profitability-my-month-missing')).toHaveLength(0);
        expect(lineButton('2027-03-01').textContent?.trim()).toBe('Reopen month');
    });

    it('shows month and progress only when no lock applies', async () => {
        serveMonths({ ended: [], locksApply: false, assignments: monthFigures });
        mountCard();
        await flushPromises();
        expect((currentLine().textContent ?? '').trim()).toBe(
            'Mar 2027 · Working days completed: 8 of 20'
        );
        expect(currentLine().querySelector('button')).toBeNull();
    });

    it('names the current month from the assignments when the months fail', async () => {
        axiosGet.mockImplementation((url: string) =>
            url === MY_URL
                ? Promise.resolve({ data: payload(monthFigures) })
                : Promise.reject(serverError())
        );
        mountCard();
        await vi.waitFor(() => expect(byTestId('profitability-my-months-error')).toHaveLength(1));
        expect(currentLine().textContent).toContain('Mar 2027');
        expect(currentLine().querySelector('button')).toBeNull();
    });

    it('keeps the current month line when the assignments fail', async () => {
        axiosGet.mockImplementation((url: string) =>
            url === MONTHS_URL
                ? Promise.resolve({ data: monthsPayload([], true, currentOpen()) })
                : Promise.reject(serverError())
        );
        mountCard();
        await vi.waitFor(() =>
            expect(byTestId('profitability-my-assignments-error')).toHaveLength(1)
        );
        expect(lineButton('2027-03-01').textContent?.trim()).toBe('Close month early');
    });
});
