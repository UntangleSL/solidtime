import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { computed, defineComponent, h } from 'vue';
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils';
import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query';
import axios from 'axios';
import CloseMonthDialog from './CloseMonthDialog.vue';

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

const H = 3600;
const MONTHS_URL = 'https://app.example.test/profitability/organizations/org-1/me/months';
const DETAIL_URL = `${MONTHS_URL}/2027-01`;

pageProps.workPlanning = {
    enabled: true,
    urls: { my_months: MONTHS_URL },
    labels: {
        my_assignments: {
            try_again: 'Try again',
            month: {
                closed_toast: ':month closed. You can reopen it until :date.',
                save_error: 'Couldn’t change the month. Nothing was changed. Try again.',
            },
            close: {
                title: 'Close :month?',
                available: 'Available',
                logged: 'Logged',
                missing: 'Missing hours',
                missing_note: 'Missing hours are time you did not report.',
                without_project: 'Time without a project: :h.',
                without_project_aria: 'Entries without a project',
                no_description: 'No description',
                go_to_time: 'Go to Time',
                days_ahead: 'Working days left after today: :n.',
                timer_running: 'Your timer is running. Stop it to close the month.',
                admin_note: 'You are an Owner or Admin.',
                no_working_week: 'You have no working week.',
                no_minimum: 'You have no minimum hours.',
                consequence: 'You can reopen it until :date. Then until :review_date.',
                consequence_no_review: 'You can reopen it until :date. After that it is final.',
                keep_open: 'Keep month open',
                confirm: 'Close month',
                load_error: 'Couldn’t load this month.',
            },
        },
    },
};

function detail(overrides: Record<string, unknown> = {}, meta: Record<string, unknown> = {}) {
    return {
        data: {
            month: '2027-01-01',
            state: 'open',
            closes_on: '2027-02-07',
            review_ends_on: '2027-03-02',
            available_seconds: 160 * H,
            logged_seconds: 152 * H,
            missing_seconds: 8 * H,
            without_project: { seconds: 0, entries: [] },
            working_days_left: 0,
            timer_running: false,
            ...overrides,
        },
        meta: { current_month: '2027-02-01', today: '2027-02-03', locks_apply: true, ...meta },
    };
}

function serve(body: unknown) {
    axiosGet.mockImplementation((url: string) =>
        url === DETAIL_URL
            ? Promise.resolve({ data: body })
            : Promise.reject(new Error(`Unexpected GET ${url}`))
    );
}

function refusal(message: string) {
    return Object.assign(new Error('Unprocessable'), {
        response: { status: 422, data: { message, errors: { month: [message] } } },
    });
}

let wrapper: VueWrapper | null = null;

function mountDialog() {
    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    const mounted = mount(CloseMonthDialog, {
        props: { show: true, month: '2027-01-01' },
        attachTo: document.body,
        global: {
            plugins: [[VueQueryPlugin, { queryClient }]],
            mocks: { route: (name: string) => `https://app.example.test/${name}` },
        },
    });
    wrapper = mounted;
    return mounted;
}

function byTestId(testid: string): HTMLElement[] {
    return Array.from(document.body.querySelectorAll<HTMLElement>(`[data-testid="${testid}"]`));
}

function one(testid: string): HTMLElement {
    const element = byTestId(testid)[0];
    if (!element) throw new Error(`No element ${testid}`);
    return element;
}

function textOf(testid: string): string {
    return (one(testid).textContent ?? '').replace(/\s+/g, ' ').trim();
}

function notices(): (string | null)[] {
    return byTestId('profitability-close-month-notice').map((element) =>
        element.getAttribute('data-notice')
    );
}

function confirmButton(): HTMLButtonElement {
    return one('profitability-close-month-confirm') as HTMLButtonElement;
}

beforeEach(() => {
    vi.clearAllMocks();
    serve(detail());
    axiosPost.mockResolvedValue({ status: 204 });
});

afterEach(() => {
    wrapper?.unmount();
    wrapper = null;
    document.body.innerHTML = '';
});

describe('CloseMonthDialog', () => {
    it('fetches the month and shows the figures of the whole month without posting anything', async () => {
        mountDialog();
        await flushPromises();
        expect(axiosGet).toHaveBeenCalledWith(DETAIL_URL);
        expect(axiosPost).not.toHaveBeenCalled();
        expect(document.body.textContent).toContain('Close Jan 2027?');
        expect(textOf('profitability-close-month-available')).toBe('160 h');
        expect(textOf('profitability-close-month-logged')).toBe('152 h');
        expect(textOf('profitability-close-month-missing')).toBe('8 h');
        const missing = one('profitability-close-month-missing');
        expect(missing.className).toContain('text-amber-800');
        expect(missing.querySelector('svg')).not.toBeNull();
        expect(notices()).toEqual(['missing_note']);
        expect(textOf('profitability-close-month-consequence')).toBe(
            'You can reopen it until 7 Feb 2027. Then until 2 Mar 2027.'
        );
        expect(textOf('profitability-close-month-keep')).toBe('Keep month open');
        expect(confirmButton().textContent?.trim()).toBe('Close month');
        expect(confirmButton().disabled).toBe(false);
    });

    it('shows a busy spinner and a disabled confirm while loading', async () => {
        axiosGet.mockReturnValue(new Promise(() => {}));
        mountDialog();
        await flushPromises();
        expect(one('profitability-close-month-loading').getAttribute('aria-busy')).toBe('true');
        expect(confirmButton().disabled).toBe(true);
    });

    it('shows a load error with Try again and keeps confirm disabled', async () => {
        axiosGet.mockRejectedValue(
            Object.assign(new Error('Server Error'), { response: { status: 500 } })
        );
        mountDialog();
        await vi.waitFor(() => expect(byTestId('profitability-close-month-error')).toHaveLength(1));
        expect(textOf('profitability-close-month-error')).toContain('Couldn’t load this month.');
        expect(confirmButton().disabled).toBe(true);
        serve(detail());
        one('profitability-close-month-error').querySelector('button')?.click();
        await vi.waitFor(() => expect(confirmButton().disabled).toBe(false));
    });

    it('closes the month, says until when it can be reopened and emits closed', async () => {
        const dialog = mountDialog();
        await flushPromises();
        confirmButton().click();
        await flushPromises();
        expect(axiosPost).toHaveBeenCalledWith(`${DETAIL_URL}/close`);
        expect(addNotification).toHaveBeenCalledWith(
            'success',
            'Jan 2027 closed. You can reopen it until 7 Feb 2027.'
        );
        expect(dialog.emitted('closed')).toEqual([['2027-01-01']]);
        expect(dialog.emitted('close')).toBeUndefined();
        expect(dialog.emitted('saving')).toEqual([[true], [false]]);
    });

    it('says there is no minimum instead of available and missing hours, and still closes', async () => {
        serve(detail({ available_seconds: null, missing_seconds: null, no_minimum: true }));
        const dialog = mountDialog();
        await flushPromises();
        expect(byTestId('profitability-close-month-available')).toHaveLength(0);
        expect(byTestId('profitability-close-month-missing')).toHaveLength(0);
        expect(textOf('profitability-close-month-logged')).toBe('152 h');
        expect(notices()).toEqual(['no_minimum']);
        expect(textOf('profitability-close-month-notice')).toBe('You have no minimum hours.');
        confirmButton().click();
        await flushPromises();
        expect(dialog.emitted('closed')).toEqual([['2027-01-01']]);
    });

    it('shows a mixed month as usual', async () => {
        serve(detail({ no_minimum: true }));
        mountDialog();
        await flushPromises();
        expect(textOf('profitability-close-month-available')).toBe('160 h');
        expect(textOf('profitability-close-month-missing')).toBe('8 h');
        expect(notices()).toEqual(['missing_note']);
    });

    it('leaves without posting on Keep month open', async () => {
        const dialog = mountDialog();
        await flushPromises();
        one('profitability-close-month-keep').click();
        await flushPromises();
        expect(dialog.emitted('close')).toHaveLength(1);
        expect(axiosPost).not.toHaveBeenCalled();
    });

    it('refuses to close while a timer of the month runs, with the reason on the button', async () => {
        serve(detail({ timer_running: true }));
        mountDialog();
        await flushPromises();
        expect(confirmButton().disabled).toBe(true);
        expect(notices()[0]).toBe('timer_running');
        const reason = document.getElementById(
            confirmButton().getAttribute('aria-describedby') ?? ''
        );
        expect(reason?.textContent?.trim()).toBe(
            'Your timer is running. Stop it to close the month.'
        );
    });

    it('lists the entries without a project and links to Time', async () => {
        serve(
            detail({
                without_project: {
                    seconds: 3 * H,
                    entries: [
                        { id: 'e-1', date: '2027-01-11', description: 'Call', seconds: 2 * H },
                        { id: 'e-2', date: '2027-01-12', description: '', seconds: H },
                    ],
                },
                working_days_left: 4,
            })
        );
        mountDialog();
        await flushPromises();
        expect(notices()).toEqual(['missing_note', 'without_project', 'days_ahead']);
        expect(document.body.textContent).toContain('Time without a project: 3 h.');
        expect(document.body.textContent).toContain('Working days left after today: 4.');
        expect(
            byTestId('profitability-close-month-entry').map((entry) =>
                Array.from(entry.children).map((cell) => (cell.textContent ?? '').trim())
            )
        ).toEqual([
            ['Mon 11 Jan', 'Call', '2 h'],
            ['Tue 12 Jan', 'No description', '1 h'],
        ]);
        const region = document.body.querySelector('[role="region"]');
        expect(region?.getAttribute('aria-label')).toBe('Entries without a project');
        expect(region?.getAttribute('tabindex')).toBe('0');
        const link = Array.from(document.body.querySelectorAll('a')).find(
            (anchor) => anchor.textContent?.trim() === 'Go to Time'
        );
        expect(link?.getAttribute('href')).toBe('https://app.example.test/time');
    });

    it('shows Logged only and says why without a working week', async () => {
        serve(detail({ available_seconds: null, missing_seconds: null }));
        mountDialog();
        await flushPromises();
        expect(byTestId('profitability-close-month-available')).toHaveLength(0);
        expect(byTestId('profitability-close-month-missing')).toHaveLength(0);
        expect(textOf('profitability-close-month-logged')).toBe('152 h');
        expect(notices()).toEqual(['no_working_week']);
        expect(confirmButton().disabled).toBe(false);
    });

    it('shows nothing missing as a neutral 0 h with only the consequence', async () => {
        serve(detail({ logged_seconds: 160 * H, missing_seconds: 0 }));
        mountDialog();
        await flushPromises();
        const missing = one('profitability-close-month-missing');
        expect(missing.textContent?.trim()).toBe('0 h');
        expect(missing.className).not.toContain('text-amber-800');
        expect(notices()).toEqual([]);
        expect(byTestId('profitability-close-month-consequence')).toHaveLength(1);
    });

    it('says the month is final at once when there is no review', async () => {
        serve(detail({ review_ends_on: '2027-02-07' }));
        mountDialog();
        await flushPromises();
        expect(textOf('profitability-close-month-consequence')).toBe(
            'You can reopen it until 7 Feb 2027. After that it is final.'
        );
    });

    it('replaces the consequence with the note for Owner and Admin', async () => {
        serve(detail({}, { locks_apply: false }));
        mountDialog();
        await flushPromises();
        expect(notices()).toEqual(['missing_note', 'admin_note']);
        expect(byTestId('profitability-close-month-consequence')).toHaveLength(0);
    });

    it('shows a refusal above the footer, refetches the figures and stays open', async () => {
        const dialog = mountDialog();
        await flushPromises();
        axiosPost.mockRejectedValueOnce(
            refusal('Your timer is running. Stop it to close the month.')
        );
        serve(detail({ timer_running: true }));
        confirmButton().click();
        await flushPromises();
        const error = one('profitability-close-month-server-error');
        expect(error.getAttribute('role')).toBe('alert');
        expect(error.textContent?.trim()).toBe(
            'Your timer is running. Stop it to close the month.'
        );
        expect(axiosGet).toHaveBeenCalledTimes(2);
        expect(notices()[0]).toBe('timer_running');
        expect(dialog.emitted('closed')).toBeUndefined();
        expect(dialog.emitted('close')).toBeUndefined();
        expect(addNotification).not.toHaveBeenCalled();
    });

    it('toasts a transport error and stays open', async () => {
        const dialog = mountDialog();
        await flushPromises();
        axiosPost.mockRejectedValueOnce(new Error('Network Error'));
        confirmButton().click();
        await flushPromises();
        expect(addNotification).toHaveBeenCalledWith(
            'error',
            'Couldn’t change the month. Nothing was changed. Try again.'
        );
        expect(byTestId('profitability-close-month-server-error')).toHaveLength(0);
        expect(dialog.emitted('closed')).toBeUndefined();
    });
});
