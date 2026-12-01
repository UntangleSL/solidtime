import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { computed } from 'vue';
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils';
import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query';
import axios from 'axios';
import DatePicker from '@/packages/ui/src/Input/DatePicker.vue';
import DaysOffDialog from './DaysOffDialog.vue';
import { pickerDate } from './settingsApi';

const { pageProps, addNotification } = vi.hoisted(() => ({
    pageProps: {} as Record<string, unknown>,
    addNotification: vi.fn(),
}));

vi.mock('@inertiajs/vue3', () => ({ usePage: () => ({ props: pageProps }) }));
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

const ORG_URL = 'https://app.example.test/profitability/organizations/org-1';
const SELF_URL = `${ORG_URL}/me/days-off`;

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
    helper_admin: 'Weekends and holidays in this person’s calendar are skipped.',
    working_days: 'Working days: :n',
    admin_badge: 'Set by an Admin',
    remove_aria: 'Remove days off :range',
    empty: 'No days off in :year.',
    holidays_legend: 'Holidays in :year',
    holidays_empty_self: 'You have no holiday calendar. Ask an Admin to assign one.',
    holidays_empty_admin: 'No holiday calendar assigned.',
    working_day_badge: 'Working day',
    working_day_tooltip_self: 'An Admin set this day as a working day for you.',
    working_day_tooltip_admin: 'This day is a working day for this person.',
    close: 'Close days off',
    over_allocated_notice:
        ':month is now over-allocated: :assigned assigned, :available available. Existing assignments were kept.',
    toasts: { added: 'Days off added.', removed: 'Days off removed.' },
    load_error: 'Couldn’t load your days off. Check your connection and try again.',
    save_error: 'Couldn’t save your changes. Nothing was changed. Try again.',
    try_again: 'Try again',
};

function selfPayload(overrides: Record<string, unknown> = {}) {
    return {
        data: {
            calendar: { id: 'c-1', name: 'Madrid' },
            days_off: [
                { id: 'd-1', starts_on: '2027-01-11', ends_on: '2027-01-12', working_days: 2 },
                { id: 'd-2', starts_on: '2027-08-02', ends_on: '2027-08-13', working_days: 10 },
            ],
            admin_days_off: [],
            holidays: [],
            ...overrides,
        },
        meta: { year: 2027, today: '2027-02-12', current_month: '2027-02-01' },
    };
}

let wrapper: VueWrapper | null = null;

function mountDialog(props: Record<string, unknown> = { show: true, mode: 'self' }) {
    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    wrapper = mount(DaysOffDialog, {
        props: props as never,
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

async function click(testid: string, index = 0) {
    const element = byTestId(testid)[index];
    if (!element) throw new Error(`No element ${testid}[${index}]`);
    element.click();
    await flushPromises();
}

function rowTexts(): string[] {
    return byTestId('profitability-days-off-row').map((row) => row.textContent ?? '');
}

beforeEach(() => {
    vi.clearAllMocks();
    pageProps.workPlanning = {
        enabled: true,
        urls: { my_assignments: `${ORG_URL}/me/assignments`, days_off: SELF_URL },
        labels: { days_off: daysOffLabels },
    };
    pageProps.profitability = { enabled: false };
    axiosGet.mockResolvedValue({ data: selfPayload() });
    axiosPost.mockResolvedValue({ status: 201, data: { data: {}, meta: { over_allocated: [] } } });
    axiosDelete.mockResolvedValue({ status: 204, data: {} });
});

afterEach(() => {
    wrapper?.unmount();
    wrapper = null;
    document.body.innerHTML = '';
});

describe('DaysOffDialog, self mode', () => {
    it('loads the member’s own days off from the workPlanning URL', async () => {
        mountDialog();
        await flushPromises();
        expect(axiosGet).toHaveBeenCalledWith(SELF_URL);
        expect(byTestId('profitability-days-off-dialog')).toHaveLength(1);
        expect(document.body.textContent).toContain('My days off');
        expect(one('profitability-days-off-calendar').textContent).toContain(
            'Holiday calendar: Madrid'
        );
        expect(document.body.textContent).toContain(daysOffLabels.helper_self);
        const rows = rowTexts();
        expect(rows).toHaveLength(2);
        expect(rows[0]).toContain('Mon 11 Jan – Tue 12 Jan 2027');
        expect(rows[0]).toContain('Working days: 2');
        expect(rows[1]).toContain('Mon 2 Aug – Fri 13 Aug 2027');
    });

    it('marks ranges that ended before the server today as past', async () => {
        mountDialog();
        await flushPromises();
        const rows = byTestId('profitability-days-off-row');
        expect(rows[0]?.getAttribute('data-past')).toBe('true');
        expect(rows[1]?.getAttribute('data-past')).toBeNull();
    });

    it('defaults From and To to the next working day after the server today', async () => {
        const dialog = mountDialog();
        await flushPromises();
        const pickers = dialog.findAllComponents(DatePicker);
        // 2027-02-12 is a Friday: the next working day is Monday 15.
        expect(pickerDate(pickers[0]?.props('modelValue') as string)).toBe('2027-02-15');
        expect(pickerDate(pickers[1]?.props('modelValue') as string)).toBe('2027-02-15');
    });

    it('adds a range with the two dates, toasts and shows the new row with its working days', async () => {
        const dialog = mountDialog();
        await flushPromises();
        axiosPost.mockResolvedValueOnce({
            status: 201,
            data: {
                data: {
                    id: 'd-3',
                    starts_on: '2027-03-01',
                    ends_on: '2027-03-05',
                    working_days: 5,
                },
                meta: { over_allocated: [] },
            },
        });
        axiosGet.mockResolvedValue({
            data: selfPayload({
                days_off: [
                    ...selfPayload().data.days_off,
                    { id: 'd-3', starts_on: '2027-03-01', ends_on: '2027-03-05', working_days: 5 },
                ],
            }),
        });
        const pickers = dialog.findAllComponents(DatePicker);
        pickers[0]?.vm.$emit('update:modelValue', '2027-03-01T12:00:00Z');
        await flushPromises();
        pickers[1]?.vm.$emit('update:modelValue', '2027-03-05T12:00:00Z');
        await flushPromises();
        await click('profitability-days-off-add');

        expect(axiosPost).toHaveBeenCalledWith(SELF_URL, {
            starts_on: '2027-03-01',
            ends_on: '2027-03-05',
        });
        expect(addNotification).toHaveBeenCalledWith('success', 'Days off added.');
        const rows = rowTexts();
        expect(rows).toHaveLength(3);
        expect(rows[1]).toContain('Mon 1 Mar – Fri 5 Mar 2027');
        expect(rows[1]).toContain('Working days: 5');
    });

    it('moves To forward when From moves past it', async () => {
        const dialog = mountDialog();
        await flushPromises();
        const pickers = dialog.findAllComponents(DatePicker);
        pickers[0]?.vm.$emit('update:modelValue', '2027-03-10T12:00:00Z');
        await flushPromises();
        expect(pickerDate(pickers[1]?.props('modelValue') as string)).toBe('2027-03-10');
    });

    it('removes a range with DELETE and no confirmation', async () => {
        mountDialog();
        await flushPromises();
        const button = byTestId('profitability-days-off-remove')[1];
        expect(button?.getAttribute('aria-label')).toBe(
            'Remove days off Mon 2 Aug – Fri 13 Aug 2027'
        );
        await click('profitability-days-off-remove', 1);
        expect(axiosDelete).toHaveBeenCalledWith(`${SELF_URL}/d-2`);
        expect(addNotification).toHaveBeenCalledWith('success', 'Days off removed.');
        expect(document.body.querySelector('[role="alertdialog"]')).toBeNull();
    });

    it('keeps the dates and toasts the save error when an add fails', async () => {
        axiosPost.mockRejectedValueOnce({ response: { status: 500, data: {} } });
        const dialog = mountDialog();
        await flushPromises();
        const pickers = dialog.findAllComponents(DatePicker);
        pickers[0]?.vm.$emit('update:modelValue', '2027-03-01T12:00:00Z');
        await flushPromises();
        await click('profitability-days-off-add');
        expect(addNotification).toHaveBeenCalledWith('error', daysOffLabels.save_error);
        expect(pickerDate(pickers[0]?.props('modelValue') as string)).toBe('2027-03-01');
    });

    it('shows the empty line for a year without days off', async () => {
        axiosGet.mockResolvedValue({ data: selfPayload({ days_off: [] }) });
        mountDialog();
        await flushPromises();
        expect(one('profitability-days-off-empty').textContent).toContain('No days off in 2027.');
    });

    it('shows the load error and tries again', async () => {
        axiosGet.mockRejectedValue(new Error('offline'));
        mountDialog();
        // The query retries once after 300 ms before it reports the error.
        await flushPromises();
        await new Promise((resolve) => setTimeout(resolve, 400));
        await flushPromises();
        expect(one('profitability-days-off-error').textContent).toContain(daysOffLabels.load_error);
        axiosGet.mockResolvedValue({ data: selfPayload() });
        await click('profitability-days-off-retry');
        expect(rowTexts()).toHaveLength(2);
    });

    it('emits close from the footer button', async () => {
        const dialog = mountDialog();
        await flushPromises();
        await click('profitability-days-off-close');
        expect(dialog.emitted('close')).toHaveLength(1);
    });
});

describe('DaysOffDialog, holidays, Admin decisions and notices', () => {
    it('lists an Admin’s extra days off read-only with the badge, no delete and no note', async () => {
        axiosGet.mockResolvedValue({
            data: selfPayload({
                admin_days_off: [
                    { starts_on: '2027-05-03', ends_on: '2027-05-04', working_days: 2 },
                ],
            }),
        });
        mountDialog();
        await flushPromises();
        const rows = byTestId('profitability-days-off-row');
        expect(rows).toHaveLength(3);
        const adminRow = rows[1] as HTMLElement;
        expect(adminRow.textContent).toContain('Mon 3 May – Tue 4 May 2027');
        expect(adminRow.textContent).toContain('Set by an Admin');
        expect(adminRow.textContent).toContain('Working days: 2');
        expect(adminRow.querySelector('[data-testid="profitability-days-off-remove"]')).toBeNull();
        expect(byTestId('profitability-days-off-remove')).toHaveLength(2);
        expect(byTestId('profitability-days-off-admin-badge')).toHaveLength(1);
    });

    it('lists the calendar’s holidays with the Working day badge and its tooltip', async () => {
        axiosGet.mockResolvedValue({
            data: selfPayload({
                holidays: [
                    { date: '2027-01-01', name: 'New Year', works: true },
                    { date: '2027-12-25', name: 'Christmas', works: false },
                ],
            }),
        });
        mountDialog();
        await flushPromises();
        expect(document.body.textContent).toContain('Holidays in 2027');
        const holidays = byTestId('profitability-days-off-holiday');
        expect(holidays).toHaveLength(2);
        expect(holidays[0]?.textContent).toContain('Fri 1 Jan 2027');
        expect(holidays[0]?.textContent).toContain('New Year');
        expect(holidays[0]?.textContent).toContain('Working day');
        expect(holidays[1]?.textContent).not.toContain('Working day');

        const trigger = one('profitability-days-off-working-day');
        trigger.dispatchEvent(new PointerEvent('pointermove', { bubbles: true }));
        trigger.focus();
        await new Promise((resolve) => setTimeout(resolve, 350));
        await flushPromises();
        expect(one('profitability-days-off-working-day-tooltip').textContent).toContain(
            daysOffLabels.working_day_tooltip_self
        );
    });

    it('tells a member without a holiday calendar to ask an Admin', async () => {
        axiosGet.mockResolvedValue({ data: selfPayload({ calendar: null, holidays: [] }) });
        mountDialog();
        await flushPromises();
        expect(one('profitability-days-off-calendar').textContent).toContain('No holiday calendar');
        expect(one('profitability-days-off-holidays-empty').textContent).toContain(
            daysOffLabels.holidays_empty_self
        );
    });

    it('shows the 422 message under the add row and keeps the dates', async () => {
        const message = 'These days are already marked.';
        axiosPost.mockRejectedValueOnce({
            response: { status: 422, data: { message, errors: { starts_on: [message] } } },
        });
        const dialog = mountDialog();
        await flushPromises();
        const pickers = dialog.findAllComponents(DatePicker);
        pickers[0]?.vm.$emit('update:modelValue', '2027-08-02T12:00:00Z');
        await flushPromises();
        await click('profitability-days-off-add');

        expect(one('profitability-days-off-add-error').textContent).toContain(message);
        expect(addNotification).not.toHaveBeenCalled();
        expect(pickerDate(pickers[0]?.props('modelValue') as string)).toBe('2027-08-02');
    });

    it('lists each over-allocated month after an add and clears the notice on close', async () => {
        axiosPost.mockResolvedValueOnce({
            status: 201,
            data: {
                data: {
                    id: 'd-3',
                    starts_on: '2027-08-16',
                    ends_on: '2027-09-03',
                    working_days: 15,
                },
                meta: {
                    over_allocated: [
                        {
                            month: '2027-08-01',
                            assigned_seconds: 576000,
                            available_seconds: 504000,
                        },
                        {
                            month: '2027-09-01',
                            assigned_seconds: 504000,
                            available_seconds: 432000,
                        },
                    ],
                },
            },
        });
        mountDialog();
        await flushPromises();
        await click('profitability-days-off-add');

        const notice = one('profitability-days-off-notice');
        expect(notice.getAttribute('role')).toBe('status');
        const lines = byTestId('profitability-days-off-notice-line').map(
            (line) => line.textContent?.trim() ?? ''
        );
        expect(lines).toEqual([
            'Aug 2027 is now over-allocated: 160 h assigned, 140 h available. Existing assignments were kept.',
            'Sep 2027 is now over-allocated: 140 h assigned, 120 h available. Existing assignments were kept.',
        ]);
        expect(addNotification).toHaveBeenCalledWith('success', 'Days off added.');

        await click('profitability-days-off-close');
        expect(byTestId('profitability-days-off-notice')).toHaveLength(0);
    });

    it('clears the notice on the next add', async () => {
        axiosPost.mockResolvedValueOnce({
            status: 201,
            data: {
                data: {},
                meta: {
                    over_allocated: [
                        {
                            month: '2027-02-01',
                            assigned_seconds: 576000,
                            available_seconds: 504000,
                        },
                    ],
                },
            },
        });
        mountDialog();
        await flushPromises();
        await click('profitability-days-off-add');
        expect(byTestId('profitability-days-off-notice-line')).toHaveLength(1);
        await click('profitability-days-off-add');
        expect(byTestId('profitability-days-off-notice')).toHaveLength(0);
    });
});
