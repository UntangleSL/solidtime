import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { computed, nextTick } from 'vue';
import { mount, type VueWrapper } from '@vue/test-utils';
import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query';
import axios from 'axios';
import ProjectAssignmentsCard from './ProjectAssignmentsCard.vue';

const { pageProps, addNotification } = vi.hoisted(() => ({
    pageProps: {} as Record<string, unknown>,
    addNotification: vi.fn(),
}));

vi.mock('@inertiajs/vue3', () => ({
    usePage: () => ({ props: pageProps }),
}));

vi.mock('@/utils/useUser', () => ({ getCurrentOrganizationId: () => 'org-1' }));

vi.mock('@/utils/notification', () => ({ useNotificationsStore: () => ({ addNotification }) }));

vi.mock('@/utils/useOrganizationQuery', () => ({
    useOrganizationQuery: () => ({
        organization: computed(() => ({ number_format: 'comma-point' })),
    }),
}));

vi.mock('axios', () => ({
    default: { get: vi.fn(), put: vi.fn() },
}));

const axiosGet = vi.mocked(axios.get);

const ASSIGNMENTS_URL =
    'https://app.example.test/profitability/organizations/org-1/projects/p-1/assignments';

const labels = {
    common: {
        load_error: 'Couldn’t load profitability figures.',
        try_again: 'Try again',
        save_error: 'Couldn’t save your changes. Nothing was changed. Try again.',
        discard_changes: 'Discard changes',
        former_member: 'Former member',
        this_month_suffix: '(this month)',
        previous_months: 'Previous months',
        next_months: 'Next months',
        this_month: 'This month',
        window: ':from – :to',
    },
    assignments: {
        title: 'Team assignments',
        edit: 'Edit assignments',
        save: 'Save assignments',
        assign_people: 'Assign people',
        empty_title: 'Nobody is assigned yet',
        empty_body: 'Assign people and their hours per month to plan this project’s capacity.',
        columns: { person: 'Person', total: 'Total' },
        rows: { assigned: 'Assigned', planned: 'Planned', plan_check: 'Plan check' },
        check: {
            match: 'Matches the plan',
            under: ':n h left to assign',
            over: ':n h above the plan',
            no_plan: 'No plan this month',
        },
        plan_caption: 'The project’s monthly plan is the target.',
        add_person: 'Add person',
        search_people: 'Search people',
        picker_empty: 'Everyone is already assigned.',
        remove_helper: 'Removing a person clears their hours from this month on. Past months stay.',
        remove_aria: 'Remove :name from this project',
        cell_aria: ':name, :month, assigned hours',
        past_note: 'Past months are read-only.',
        free: ':n h free',
        over: ':n h over',
        over_error: ':name has only :free free in :month. Assign :free or less.',
        no_free_error: ':name has no free hours in :month.',
        unsaved: 'Unsaved changes: :n',
        save_disabled_reason: 'Fix the highlighted months before saving.',
        saved: 'Assignments saved.',
    },
};

function share(project: Record<string, unknown> = { assignments_url: ASSIGNMENTS_URL }) {
    pageProps.profitability = {
        enabled: true,
        url: 'https://app.example.test/profitability',
        views: ['projects'],
        labels,
        organization_url: 'https://app.example.test/profitability/organizations/org-1',
        project,
    };
}

const H = 3600;

function windowOf(from: string): string[] {
    const [year, month] = from.split('-').map(Number) as [number, number];
    return Array.from({ length: 6 }, (_, offset) => {
        const index = year * 12 + (month - 1) + offset;
        return `${Math.floor(index / 12)}-${String((index % 12) + 1).padStart(2, '0')}-01`;
    });
}

function availability(months: string[], available: number | null, elsewhere = 0) {
    return Object.fromEntries(
        months.map((month) => [
            month,
            { available_seconds: available, assigned_elsewhere_seconds: elsewhere },
        ])
    );
}

// Window Feb – Jul 2027 with the server's current month in March: February is a past month.
function payload(
    overrides: Record<string, unknown> = {},
    from = '2027-02',
    currentMonth = '2027-03-01'
) {
    const months = windowOf(from);
    return {
        data: {
            data: {
                can_edit: true,
                people: [
                    {
                        member_id: 'm-ana',
                        name: 'Ana Ruiz',
                        is_placeholder: false,
                        months: { [months[0]!]: 40 * H, [months[1]!]: 80 * H },
                    },
                    {
                        member_id: 'm-old',
                        name: 'Old Placeholder',
                        is_placeholder: true,
                        months: { [months[0]!]: 10 * H },
                    },
                ],
                candidates: [
                    { member_id: 'm-ana', name: 'Ana Ruiz', months: availability(months, 120 * H) },
                    {
                        member_id: 'm-ben',
                        name: 'Ben Ortiz',
                        months: availability(months, 120 * H, 100 * H),
                    },
                ],
                planned: Object.fromEntries(
                    months.map((month, index) => [month, index < 2 ? 80 * H : null])
                ),
                ...overrides,
            },
            meta: { from, months, current_month: currentMonth, today: '2027-03-10' },
        },
    };
}

let wrapper: VueWrapper | null = null;

function mountCard() {
    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    wrapper = mount(ProjectAssignmentsCard, {
        props: { projectId: 'p-1' },
        attachTo: document.body,
        global: {
            plugins: [[VueQueryPlugin, { queryClient }]],
            // NumberField reads the organization's number format through an inject (core app.ts)
            provide: { organization: computed(() => ({ number_format: 'comma-point' })) },
        },
    });
    return wrapper;
}

async function settle() {
    for (let i = 0; i < 3; i++) {
        await nextTick();
        await new Promise((resolve) => setTimeout(resolve, 0));
    }
    await nextTick();
}

function query(testid: string): HTMLElement | null {
    return document.body.querySelector<HTMLElement>(`[data-testid="${testid}"]`);
}

function all(testid: string): HTMLElement[] {
    return Array.from(document.body.querySelectorAll<HTMLElement>(`[data-testid="${testid}"]`));
}

function text(element: Element | null | undefined): string {
    return element?.textContent?.replace(/\s+/g, ' ').trim() ?? '';
}

function cellsOf(testid: string): string[] {
    return Array.from(query(testid)?.querySelectorAll('[role="cell"]') ?? []).map((cell) =>
        text(cell)
    );
}

describe('ProjectAssignmentsCard', () => {
    beforeEach(() => {
        for (const key of Object.keys(pageProps)) delete pageProps[key];
        axiosGet.mockReset();
        addNotification.mockReset();
        window.history.replaceState(null, '', '/projects/p-1');
    });

    afterEach(() => {
        wrapper?.unmount();
        wrapper = null;
        document.body.innerHTML = '';
    });

    it('renders nothing and sends no request without an assignments URL', async () => {
        share({ summary_url: 'https://app.example.test/summary' });
        mountCard();
        await settle();
        expect(query('profitability-assignments-card')).toBeNull();

        wrapper?.unmount();
        pageProps.profitability = { enabled: false };
        mountCard();
        await settle();
        expect(query('profitability-assignments-card')).toBeNull();
        expect(axiosGet).not.toHaveBeenCalled();
    });

    it('renders nothing when the endpoint answers 404, without retrying', async () => {
        share();
        axiosGet.mockRejectedValue(
            Object.assign(new Error('Not Found'), { response: { status: 404 } })
        );
        mountCard();
        await vi.waitFor(() => expect(axiosGet).toHaveBeenCalled());
        await settle();
        expect(query('profitability-assignments-card')).toBeNull();
        expect(axiosGet).toHaveBeenCalledTimes(1);
    });

    it('reserves 160px with a spinner while loading', async () => {
        share();
        axiosGet.mockReturnValue(new Promise(() => {}));
        mountCard();
        await settle();
        expect(query('profitability-assignments-loading')?.className).toContain('min-h-[160px]');
        expect(axiosGet).toHaveBeenCalledWith(ASSIGNMENTS_URL, { params: undefined });
    });

    it('renders the six-month grid with the Assigned, Planned and Plan check rows', async () => {
        share();
        axiosGet.mockResolvedValue(payload());
        mountCard();
        await vi.waitFor(() => expect(query('profitability-assignments-table')).not.toBeNull());

        const card = query('profitability-assignments-card')!;
        expect(card.className).toContain('pt-6');
        expect(text(card)).toContain('Team assignments');
        expect(text(query('profitability-assignments-window'))).toBe('Feb – Jul 2027');

        const headers = all('profitability-assignments-month');
        expect(headers.map(text)).toEqual([
            'Feb 2027',
            'Mar 2027 (this month)',
            'Apr 2027',
            'May 2027',
            'Jun 2027',
            'Jul 2027',
        ]);
        expect(headers[1]?.className).toContain('font-semibold');

        const rows = all('profitability-assignments-row');
        expect(rows.map((row) => row.getAttribute('data-member-id'))).toEqual(['m-ana', 'm-old']);
        expect(cellsOf('profitability-assignments-row')).toEqual([
            'Ana Ruiz',
            '40 h',
            '80 h',
            '—',
            '—',
            '—',
            '—',
            '120 h',
        ]);
        expect(text(rows[1])).toContain('Former member');
        expect(rows[0]?.querySelector('[title="Ana Ruiz"]')).not.toBeNull();

        expect(cellsOf('profitability-assignments-assigned')).toEqual([
            '50 h',
            '80 h',
            '0 h',
            '0 h',
            '0 h',
            '0 h',
            '130 h',
        ]);
        expect(cellsOf('profitability-assignments-planned')).toEqual([
            '80 h',
            '80 h',
            '—',
            '—',
            '—',
            '—',
            '160 h',
        ]);

        const checks = all('profitability-assignments-check');
        expect(checks.map((check) => check.getAttribute('data-status'))).toEqual([
            'under',
            'match',
            'no_plan',
            'no_plan',
            'no_plan',
            'no_plan',
        ]);
        expect(text(checks[0])).toBe('30 h left to assign');
        expect(checks[0]?.className).toContain('text-amber-800');
        expect(text(checks[1])).toBe('Matches the plan');
        expect(checks[1]?.className).toContain('text-green-800');
        expect(text(checks[2])).toBe('No plan this month');
        expect(checks[2]?.className).toContain('text-text-secondary');
        expect(text(query('profitability-assignments-caption'))).toBe(
            'The project’s monthly plan is the target.'
        );
        expect(text(card)).not.toMatch(/€|\$|cost|margin|amount/i);
    });

    it('reports assigned hours above the plan as a warning', async () => {
        share();
        const above = payload();
        above.data.data.planned = Object.fromEntries(
            above.data.meta.months.map((month) => [month, 20 * H])
        );
        axiosGet.mockResolvedValue(above);
        mountCard();
        await vi.waitFor(() => expect(query('profitability-assignments-table')).not.toBeNull());
        const checks = all('profitability-assignments-check');
        expect(checks[0]?.getAttribute('data-status')).toBe('over');
        expect(text(checks[0])).toBe('30 h above the plan');
        expect(checks[2]?.getAttribute('data-status')).toBe('under');
    });

    it('shows the empty state with the Assign people button', async () => {
        share();
        axiosGet.mockResolvedValue(payload({ people: [] }));
        mountCard();
        await vi.waitFor(() => expect(query('profitability-assignments-empty')).not.toBeNull());
        expect(text(query('profitability-assignments-empty'))).toContain('Nobody is assigned yet');
        expect(text(query('profitability-assignments-assign-people'))).toBe('Assign people');
        expect(query('profitability-assignments-table')).toBeNull();
    });

    it('shows Edit assignments only when the payload allows editing', async () => {
        share();
        axiosGet.mockResolvedValue(payload({ can_edit: false }));
        mountCard();
        await vi.waitFor(() => expect(query('profitability-assignments-table')).not.toBeNull());
        expect(query('profitability-assignments-edit')).toBeNull();

        wrapper?.unmount();
        axiosGet.mockResolvedValue(payload());
        mountCard();
        await vi.waitFor(() => expect(query('profitability-assignments-edit')).not.toBeNull());
        expect(text(query('profitability-assignments-edit'))).toBe('Edit assignments');
    });

    it('moves the window by six months and writes assign_from', async () => {
        share();
        axiosGet.mockImplementation((_url, config) => {
            const from = (config as { params?: { from?: string } } | undefined)?.params?.from;
            return Promise.resolve(payload({}, from ?? '2027-03'));
        });
        mountCard();
        await vi.waitFor(() => expect(query('profitability-assignments-table')).not.toBeNull());
        expect(axiosGet).toHaveBeenLastCalledWith(ASSIGNMENTS_URL, { params: undefined });
        // The server's window starts at the current month: no "This month" button
        expect(query('profitability-assignments-this-month')).toBeNull();

        query('profitability-assignments-next')?.click();
        await settle();
        expect(axiosGet).toHaveBeenLastCalledWith(ASSIGNMENTS_URL, {
            params: { from: '2027-09' },
        });
        expect(new URLSearchParams(window.location.search).get('assign_from')).toBe('2027-09');
        await vi.waitFor(() =>
            expect(text(query('profitability-assignments-window'))).toBe('Sep 2027 – Feb 2028')
        );
        expect(query('profitability-assignments-this-month')).not.toBeNull();

        query('profitability-assignments-previous')?.click();
        await vi.waitFor(() =>
            expect(text(query('profitability-assignments-window'))).toBe('Mar – Aug 2027')
        );
        query('profitability-assignments-previous')?.click();
        await vi.waitFor(() =>
            expect(text(query('profitability-assignments-window'))).toBe('Sep 2026 – Feb 2027')
        );
        expect(axiosGet).toHaveBeenLastCalledWith(ASSIGNMENTS_URL, {
            params: { from: '2026-09' },
        });
        expect(new URLSearchParams(window.location.search).get('assign_from')).toBe('2026-09');

        // Back to the server's current month (cached from the earlier visit)
        query('profitability-assignments-this-month')?.click();
        await vi.waitFor(() =>
            expect(text(query('profitability-assignments-window'))).toBe('Mar – Aug 2027')
        );
        expect(new URLSearchParams(window.location.search).has('assign_from')).toBe(false);
    });

    it('starts at the window in the URL', async () => {
        share();
        window.history.replaceState(null, '', '/projects/p-1?assign_from=2027-09');
        axiosGet.mockResolvedValue(payload({}, '2027-09'));
        mountCard();
        await settle();
        expect(axiosGet).toHaveBeenCalledWith(ASSIGNMENTS_URL, { params: { from: '2027-09' } });
    });

    it('shows the load error and retries with Try again', async () => {
        share();
        axiosGet.mockRejectedValue(
            Object.assign(new Error('Server Error'), { response: { status: 500 } })
        );
        mountCard();
        await vi.waitFor(() => expect(query('profitability-assignments-error')).not.toBeNull());
        const calls = axiosGet.mock.calls.length;
        axiosGet.mockResolvedValue(payload());
        query('profitability-assignments-retry')?.click();
        await vi.waitFor(() => expect(query('profitability-assignments-table')).not.toBeNull());
        expect(axiosGet.mock.calls.length).toBeGreaterThan(calls);
    });
});
