import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { computed, nextTick } from 'vue';
import { mount, type VueWrapper } from '@vue/test-utils';
import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query';
import axios from 'axios';
import ProjectAssignmentsCard from './ProjectAssignmentsCard.vue';
import { NumberField } from '@/packages/ui/src/number-field';
import { Combobox } from '@/packages/ui/src/combobox';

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
const axiosPut = vi.mocked(axios.put);

const ASSIGNMENTS_URL =
    'https://app.example.test/profitability/organizations/org-1/projects/p-1/assignments';

const labels = {
    common: {
        no_minimum: 'No minimum hours',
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

function field(name: string, month: string) {
    return wrapper!
        .findAllComponents(NumberField)
        .find(
            (item) =>
                item.find('input').attributes('aria-label') === `${name}, ${month}, assigned hours`
        );
}

async function type(name: string, month: string, value: number | null) {
    const target = field(name, month);
    if (!target) throw new Error(`No input for ${name} in ${month}`);
    target.vm.$emit('update:modelValue', value);
    await settle();
}

function cellOf(memberId: string, month: string): HTMLElement | null {
    return document.body.querySelector<HTMLElement>(
        `[data-testid="profitability-assignments-row"][data-member-id="${memberId}"] [data-month="${month}"]`
    );
}

function saveButton(): HTMLButtonElement {
    return query('profitability-assignments-save') as HTMLButtonElement;
}

async function openEditor(response = payload()) {
    share();
    axiosGet.mockResolvedValue(response);
    mountCard();
    await vi.waitFor(() => expect(query('profitability-assignments-edit')).not.toBeNull());
    query('profitability-assignments-edit')?.click();
    await settle();
}

describe('ProjectAssignmentsCard', () => {
    beforeEach(() => {
        for (const key of Object.keys(pageProps)) delete pageProps[key];
        axiosGet.mockReset();
        axiosPut.mockReset();
        addNotification.mockReset();
        window.history.replaceState(null, '', '/projects/p-1');
    });

    afterEach(() => {
        wrapper?.unmount();
        wrapper = null;
        document.body.innerHTML = '';
    });

    it('renders the month review under the assignments, also when nobody is assigned', async () => {
        const reviewUrl = ASSIGNMENTS_URL.replace(/assignments$/, 'month-review');
        share({ assignments_url: ASSIGNMENTS_URL, month_review_url: reviewUrl });
        const assignments = payload({ people: [] });
        axiosGet.mockImplementation(async (url) =>
            url === reviewUrl
                ? {
                      data: {
                          data: { month: '2027-02-01', state: null, people: [] },
                          meta: { default_month: '2027-02-01', current_month: '2027-03-01' },
                      },
                  }
                : assignments
        );
        mountCard();
        await settle();

        const card = query('profitability-assignments-card')!;
        expect(query('profitability-assignments-empty')).not.toBeNull();
        expect(
            card.querySelector('[data-testid="profitability-month-review-empty"]')
        ).not.toBeNull();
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

    it('turns current and future months into inputs and keeps past months read-only', async () => {
        await openEditor();
        expect(query('profitability-assignments-edit')).toBeNull();
        const inputs = all('profitability-assignments-cell') as HTMLInputElement[];
        // Ana: March to July (5 months); the placeholder row and February stay read-only
        expect(inputs.map((input) => input.getAttribute('aria-label'))).toEqual([
            'Ana Ruiz, Mar 2027, assigned hours',
            'Ana Ruiz, Apr 2027, assigned hours',
            'Ana Ruiz, May 2027, assigned hours',
            'Ana Ruiz, Jun 2027, assigned hours',
            'Ana Ruiz, Jul 2027, assigned hours',
        ]);
        expect(inputs[0]?.getAttribute('placeholder')).toBe('0');
        expect(field('Ana Ruiz', 'Mar 2027')?.props('modelValue')).toBe(80);
        expect(field('Ana Ruiz', 'Apr 2027')?.props('modelValue')).toBeNull();
        expect(text(cellOf('m-ana', '2027-02-01'))).toBe('40 h');
        expect(cellOf('m-ana', '2027-02-01')?.querySelector('span')?.className).toContain(
            'text-text-secondary'
        );
        expect(text(query('profitability-assignments-past-note'))).toBe(
            'Past months are read-only.'
        );
        // Live free hours under each input: 120 h available, 80 h typed in March
        const free = all('profitability-assignments-free').map(text);
        expect(free.slice(0, 2)).toEqual(['40 h free', '120 h free']);
        expect(text(query('profitability-assignments-status'))).toBe('Unsaved changes: 0');
        expect(saveButton().disabled).toBe(true);
    });

    it('blocks a raise above the free hours with the message and the reason', async () => {
        await openEditor();
        await type('Ana Ruiz', 'Apr 2027', 130);

        const error = cellOf('m-ana', '2027-04-01')?.querySelector(
            '[data-testid="profitability-assignments-cell-error"]'
        );
        expect(text(error)).toBe('Ana Ruiz has only 120 h free in Apr 2027. Assign 120 h or less.');
        expect(error?.className).toContain('text-red-700');
        const caption = cellOf('m-ana', '2027-04-01')?.querySelector(
            '[data-testid="profitability-assignments-free"]'
        );
        expect(text(caption)).toBe('10 h over');
        expect(caption?.getAttribute('data-over')).toBe('true');
        expect(saveButton().disabled).toBe(true);
        expect(text(query('profitability-assignments-status'))).toBe(
            'Fix the highlighted months before saving.'
        );

        // Exactly the free hours is accepted
        await type('Ana Ruiz', 'Apr 2027', 120);
        expect(query('profitability-assignments-cell-error')).toBeNull();
        expect(saveButton().disabled).toBe(false);
        expect(text(query('profitability-assignments-status'))).toBe('Unsaved changes: 1');
    });

    it('says there are no free hours when nothing is free', async () => {
        const response = payload();
        response.data.data.candidates[0]!.months['2027-05-01'] = {
            available_seconds: null,
            assigned_elsewhere_seconds: 0,
        };
        await openEditor(response);
        await type('Ana Ruiz', 'May 2027', 1);
        expect(text(query('profitability-assignments-cell-error'))).toBe(
            'Ana Ruiz has no free hours in May 2027.'
        );
    });

    it('never limits a person without minimum hours and says so under the input', async () => {
        const months = windowOf('2027-02');
        const entry = (available: number | null) => ({
            available_seconds: available,
            no_minimum: true,
            assigned_elsewhere_seconds: 0,
        });
        await openEditor(
            payload({
                candidates: [
                    {
                        member_id: 'm-ana',
                        name: 'Ana Ruiz',
                        // April is mixed: its ordinary days still count as free hours
                        months: Object.fromEntries(
                            months.map((month, index) => [
                                month,
                                entry(index === 2 ? 80 * H : null),
                            ])
                        ),
                    },
                ],
            })
        );
        const caption = (month: string) =>
            text(
                cellOf('m-ana', month)?.querySelector(
                    '[data-testid="profitability-assignments-free"]'
                )
            );
        expect(caption('2027-03-01')).toBe('No minimum hours');
        expect(caption('2027-04-01')).toBe('80 h free');

        await type('Ana Ruiz', 'Mar 2027', 300);
        await type('Ana Ruiz', 'Apr 2027', 300);
        expect(caption('2027-04-01')).toBe('No minimum hours');
        expect(all('profitability-assignments-cell-error')).toHaveLength(0);
        expect(document.querySelector('[data-over="true"]')).toBeNull();
        expect(saveButton().disabled).toBe(false);
    });

    it('shows an unchanged over-allocated cell in red without blocking Save', async () => {
        const response = payload();
        // Availability dropped to 60 h after Ana got 80 h in March
        response.data.data.candidates[0]!.months['2027-03-01'] = {
            available_seconds: 60 * H,
            assigned_elsewhere_seconds: 0,
        };
        await openEditor(response);
        const caption = cellOf('m-ana', '2027-03-01')?.querySelector(
            '[data-testid="profitability-assignments-free"]'
        );
        expect(text(caption)).toBe('20 h over');
        expect(caption?.className).toContain('text-red-700');
        expect(caption?.querySelector('svg')).not.toBeNull();
        expect(query('profitability-assignments-cell-error')).toBeNull();

        // Lowering it is allowed even while it is still over
        await type('Ana Ruiz', 'Mar 2027', 70);
        expect(query('profitability-assignments-cell-error')).toBeNull();
        expect(saveButton().disabled).toBe(false);
    });

    it('never disables Save for a plan mismatch', async () => {
        await openEditor();
        await type('Ana Ruiz', 'Mar 2027', 50);
        const checks = all('profitability-assignments-check');
        expect(checks[1]?.getAttribute('data-status')).toBe('under');
        expect(text(checks[1])).toBe('30 h left to assign');
        expect(cellsOf('profitability-assignments-assigned')[1]).toBe('50 h');
        expect(saveButton().disabled).toBe(false);
    });

    it('saves only the changed cells, toasts and returns to read-only', async () => {
        await openEditor();
        axiosPut.mockResolvedValue({ status: 204 });
        await type('Ana Ruiz', 'Apr 2027', 10);
        await type('Ana Ruiz', 'Mar 2027', 80);
        await type('Ana Ruiz', 'May 2027', 0);
        expect(text(query('profitability-assignments-status'))).toBe('Unsaved changes: 1');
        const reads = axiosGet.mock.calls.length;

        saveButton().click();
        await settle();
        expect(axiosPut).toHaveBeenCalledWith(ASSIGNMENTS_URL, {
            cells: [{ member_id: 'm-ana', month: '2027-04-01', planned_seconds: 10 * H }],
            removed_member_ids: [],
        });
        await vi.waitFor(() => expect(query('profitability-assignments-footer')).toBeNull());
        expect(addNotification).toHaveBeenCalledWith('success', 'Assignments saved.');
        expect(all('profitability-assignments-cell')).toHaveLength(0);
        // Every profitability query was refreshed, this card included
        expect(axiosGet.mock.calls.length).toBeGreaterThan(reads);
        await vi.waitFor(() =>
            expect(document.activeElement).toBe(query('profitability-assignments-edit'))
        );
    });

    it('shows the server message under the right cell on a 422 and keeps the values', async () => {
        await openEditor();
        axiosPut.mockRejectedValue(
            Object.assign(new Error('Unprocessable'), {
                response: {
                    status: 422,
                    data: {
                        message: 'Invalid',
                        errors: {
                            'cells.1.planned_seconds': [
                                'Ana Ruiz has only 9.5 h free in May 2027. Assign 9.5 h or less.',
                            ],
                        },
                    },
                },
            })
        );
        await type('Ana Ruiz', 'Apr 2027', 10);
        await type('Ana Ruiz', 'May 2027', 10);
        saveButton().click();
        await settle();

        const errors = all('profitability-assignments-cell-error');
        expect(errors).toHaveLength(1);
        expect(cellOf('m-ana', '2027-05-01')?.contains(errors[0]!)).toBe(true);
        expect(text(errors[0])).toBe(
            'Ana Ruiz has only 9.5 h free in May 2027. Assign 9.5 h or less.'
        );
        expect(field('Ana Ruiz', 'May 2027')?.props('modelValue')).toBe(10);
        expect(query('profitability-assignments-footer')).not.toBeNull();
        expect(saveButton().disabled).toBe(true);
        expect(addNotification).not.toHaveBeenCalled();

        // Changing the cell clears the server message
        await type('Ana Ruiz', 'May 2027', 9.5);
        expect(query('profitability-assignments-cell-error')).toBeNull();
        expect(saveButton().disabled).toBe(false);
    });

    it('toasts a transport error and keeps the values', async () => {
        await openEditor();
        axiosPut.mockRejectedValue(new Error('Network Error'));
        await type('Ana Ruiz', 'Apr 2027', 10);
        saveButton().click();
        await settle();
        expect(addNotification).toHaveBeenCalledWith(
            'error',
            'Couldn’t save your changes. Nothing was changed. Try again.'
        );
        expect(field('Ana Ruiz', 'Apr 2027')?.props('modelValue')).toBe(10);
    });

    it('keeps typed values when the window moves and the data refetches', async () => {
        share();
        axiosGet.mockImplementation((_url, config) => {
            const from = (config as { params?: { from?: string } } | undefined)?.params?.from;
            return Promise.resolve(payload({}, from ?? '2027-02'));
        });
        mountCard();
        await vi.waitFor(() => expect(query('profitability-assignments-edit')).not.toBeNull());
        query('profitability-assignments-edit')?.click();
        await settle();
        await type('Ana Ruiz', 'Apr 2027', 10);

        query('profitability-assignments-next')?.click();
        await vi.waitFor(() =>
            expect(text(query('profitability-assignments-window'))).toBe('Aug 2027 – Jan 2028')
        );
        query('profitability-assignments-previous')?.click();
        await vi.waitFor(() =>
            expect(text(query('profitability-assignments-window'))).toBe('Feb – Jul 2027')
        );
        expect(field('Ana Ruiz', 'Apr 2027')?.props('modelValue')).toBe(10);
        expect(text(query('profitability-assignments-status'))).toBe('Unsaved changes: 1');
    });

    it('discards the edits and returns focus to Edit assignments', async () => {
        await openEditor();
        await type('Ana Ruiz', 'Apr 2027', 10);
        query('profitability-assignments-discard')?.click();
        await settle();
        expect(query('profitability-assignments-footer')).toBeNull();
        expect(text(cellOf('m-ana', '2027-04-01'))).toBe('—');
        expect(document.activeElement).toBe(query('profitability-assignments-edit'));
        expect(axiosPut).not.toHaveBeenCalled();
    });

    it('adds a member from the picker, never a placeholder, and focuses the new row', async () => {
        const response = payload();
        // Even if a placeholder slipped into the candidates, the picker leaves it out
        response.data.data.candidates.push({
            member_id: 'm-old',
            name: 'Old Placeholder',
            months: availability(response.data.meta.months, 120 * H),
        });
        await openEditor(response);
        expect(text(query('profitability-assignments-remove-helper'))).toBe(
            'Removing a person clears their hours from this month on. Past months stay.'
        );
        const picker = wrapper!.findComponent(Combobox);
        picker.vm.$emit('update:open', true);
        await settle();
        expect(all('profitability-assignments-person-option').map(text)).toEqual(['Ben Ortiz']);

        picker.vm.$emit('update:modelValue', 'm-ben');
        await settle();
        const rows = all('profitability-assignments-row');
        expect(rows.map((row) => row.getAttribute('data-member-id'))).toEqual([
            'm-ana',
            'm-old',
            'm-ben',
        ]);
        expect(document.activeElement?.getAttribute('aria-label')).toBe(
            'Ben Ortiz, Mar 2027, assigned hours'
        );
        // Ben has 120 h available and 100 h on other projects
        expect(
            text(
                cellOf('m-ben', '2027-03-01')?.querySelector(
                    '[data-testid="profitability-assignments-free"]'
                )
            )
        ).toBe('20 h free');

        picker.vm.$emit('update:open', true);
        await settle();
        expect(all('profitability-assignments-person-option')).toHaveLength(0);
        expect(text(query('profitability-assignments-picker-empty'))).toBe(
            'Everyone is already assigned.'
        );
    });

    it('names the Add person trigger "Add person", not Reka’s "Show popup"', async () => {
        await openEditor();
        const trigger = query('profitability-assignments-picker')?.querySelector('button');
        expect(text(trigger)).toBe('Add person');
        expect(trigger?.getAttribute('aria-label')).toBe('Add person');
    });

    it('saves a new person with their typed hours', async () => {
        await openEditor();
        axiosPut.mockResolvedValue({ status: 204 });
        wrapper!.findComponent(Combobox).vm.$emit('update:modelValue', 'm-ben');
        await settle();
        await type('Ben Ortiz', 'Apr 2027', 30);
        expect(text(query('profitability-assignments-cell-error'))).toBe(
            'Ben Ortiz has only 20 h free in Apr 2027. Assign 20 h or less.'
        );
        await type('Ben Ortiz', 'Apr 2027', 20);
        saveButton().click();
        await settle();
        expect(axiosPut).toHaveBeenCalledWith(ASSIGNMENTS_URL, {
            cells: [{ member_id: 'm-ben', month: '2027-04-01', planned_seconds: 20 * H }],
            removed_member_ids: [],
        });
    });

    it('removes a person: clears this month on, keeps past months and sends the id', async () => {
        await openEditor();
        axiosPut.mockResolvedValue({ status: 204 });
        const remove = all('profitability-assignments-remove');
        expect(remove.map((button) => button.getAttribute('aria-label'))).toEqual([
            'Remove Ana Ruiz from this project',
            'Remove Old Placeholder from this project',
        ]);
        remove[0]?.click();
        await settle();

        expect(text(cellOf('m-ana', '2027-02-01'))).toBe('40 h');
        expect(text(cellOf('m-ana', '2027-03-01'))).toBe('—');
        expect(field('Ana Ruiz', 'Mar 2027')).toBeUndefined();
        expect(cellsOf('profitability-assignments-assigned')[1]).toBe('0 h');
        expect(text(query('profitability-assignments-status'))).toBe('Unsaved changes: 1');

        saveButton().click();
        await settle();
        expect(axiosPut).toHaveBeenCalledWith(ASSIGNMENTS_URL, {
            cells: [],
            removed_member_ids: ['m-ana'],
        });
    });

    it('lets a placeholder row be removed but never edited', async () => {
        await openEditor();
        expect(cellOf('m-old', '2027-03-01')?.querySelector('input')).toBeNull();
        all('profitability-assignments-remove')[1]?.click();
        await settle();
        expect(text(query('profitability-assignments-status'))).toBe('Unsaved changes: 1');
    });

    it('restores removed and added people on Discard', async () => {
        await openEditor();
        wrapper!.findComponent(Combobox).vm.$emit('update:modelValue', 'm-ben');
        await settle();
        all('profitability-assignments-remove')[0]?.click();
        await settle();
        query('profitability-assignments-discard')?.click();
        await settle();
        expect(
            all('profitability-assignments-row').map((row) => row.getAttribute('data-member-id'))
        ).toEqual(['m-ana', 'm-old']);
        expect(text(cellOf('m-ana', '2027-03-01'))).toBe('80 h');
    });

    it('drops a person added in this edit without sending a removal', async () => {
        await openEditor();
        wrapper!.findComponent(Combobox).vm.$emit('update:modelValue', 'm-ben');
        await settle();
        await type('Ben Ortiz', 'Apr 2027', 5);
        all('profitability-assignments-remove')[2]?.click();
        await settle();
        expect(cellOf('m-ben', '2027-04-01')).toBeNull();
        expect(text(query('profitability-assignments-status'))).toBe('Unsaved changes: 0');
    });

    it('opens the editor with the picker from the empty state', async () => {
        share();
        axiosGet.mockResolvedValue(payload({ people: [] }));
        mountCard();
        await vi.waitFor(() =>
            expect(query('profitability-assignments-assign-people')).not.toBeNull()
        );
        query('profitability-assignments-assign-people')?.click();
        await settle();
        expect(query('profitability-assignments-empty')).toBeNull();
        expect(query('profitability-assignments-footer')).not.toBeNull();
        expect(wrapper!.findComponent(Combobox).props('open')).toBe(true);
        expect(all('profitability-assignments-person-option').map(text)).toEqual([
            'Ana Ruiz',
            'Ben Ortiz',
        ]);
    });

    it('moves to the same month in the next row on Enter and selects on focus', async () => {
        await openEditor();
        wrapper!.findComponent(Combobox).vm.$emit('update:modelValue', 'm-ben');
        await settle();
        const ana = all('profitability-assignments-cell').find(
            (input) => input.getAttribute('aria-label') === 'Ana Ruiz, Apr 2027, assigned hours'
        ) as HTMLInputElement;
        const ben = all('profitability-assignments-cell').find(
            (input) => input.getAttribute('aria-label') === 'Ben Ortiz, Apr 2027, assigned hours'
        ) as HTMLInputElement;
        const select = vi.spyOn(ben, 'select');

        ana.focus();
        ana.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true }));
        await settle();
        expect(document.activeElement).toBe(ben);
        expect(select).toHaveBeenCalled();

        // The last row has nowhere to go
        ben.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true }));
        await settle();
        expect(document.activeElement).toBe(ben);
    });

    it('keeps the previous rows with a small spinner while the next window loads', async () => {
        share();
        let release: (value: unknown) => void = () => {};
        axiosGet.mockImplementation((_url, config) => {
            const from = (config as { params?: { from?: string } } | undefined)?.params?.from;
            if (from === '2027-08') return new Promise((resolve) => (release = resolve));
            return Promise.resolve(payload());
        });
        mountCard();
        await vi.waitFor(() => expect(query('profitability-assignments-table')).not.toBeNull());
        expect(query('profitability-assignments-refetching')).toBeNull();

        query('profitability-assignments-next')?.click();
        await settle();
        expect(query('profitability-assignments-refetching')).not.toBeNull();
        expect(all('profitability-assignments-row')).toHaveLength(2);
        expect(text(query('profitability-assignments-window'))).toBe('Feb – Jul 2027');

        release(payload({}, '2027-08'));
        await vi.waitFor(() =>
            expect(text(query('profitability-assignments-window'))).toBe('Aug 2027 – Jan 2028')
        );
        expect(query('profitability-assignments-refetching')).toBeNull();
    });
});
