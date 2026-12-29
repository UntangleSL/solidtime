import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { computed, nextTick } from 'vue';
import { mount, type VueWrapper } from '@vue/test-utils';
import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query';
import axios from 'axios';
import { Select, SelectItem } from '@/packages/ui/src/select';
import OccupancyView from './OccupancyView.vue';

const { pageProps } = vi.hoisted(() => ({
    pageProps: {} as Record<string, unknown>,
}));

vi.mock('@inertiajs/vue3', async () => {
    const { h } = await import('vue');
    return {
        usePage: () => ({ props: pageProps }),
        router: { visit: vi.fn() },
        Link: {
            props: { href: { type: String, default: '' } },
            setup(props: { href: string }, { slots }: { slots: { default?: () => unknown } }) {
                return () => h('a', { href: props.href }, slots.default?.() as never);
            },
        },
    };
});

vi.mock('@/utils/useUser', () => ({ getCurrentOrganizationId: () => 'org-1' }));

vi.mock('@/utils/useOrganizationQuery', () => ({
    useOrganizationQuery: () => ({
        organization: computed(() => ({ number_format: 'comma-point' })),
    }),
}));

vi.mock('@/utils/notification', () => ({
    useNotificationsStore: () => ({ addNotification: vi.fn() }),
}));

vi.mock('axios', () => ({
    default: { get: vi.fn(), put: vi.fn() },
}));

const axiosGet = vi.mocked(axios.get);

const ORG_URL = 'https://app.example.test/profitability/organizations/org-1';
const H = 3600;

const MONTHS = ['2027-03-01', '2027-04-01', '2027-05-01', '2027-06-01', '2027-07-01', '2027-08-01'];

const labels = {
    tabs: { occupancy: 'Occupancy' },
    common: {
        no_minimum: 'No minimum hours',
        former_member: 'Former member',
        try_again: 'Try again',
        load_error: 'Couldn’t load profitability figures.',
        show_all: 'Show all',
        this_month_suffix: '(this month)',
        previous_months: 'Previous months',
        next_months: 'Next months',
        this_month: 'This month',
    },
    occupancy: {
        table_aria: 'Occupancy',
        kpi: {
            available: 'Available hours',
            assigned: 'Assigned (team average)',
            free: 'Free hours',
            over_count: 'People over-allocated',
        },
        kpi_caption: 'Figures for :month.',
        columns: { person: 'Person' },
        cell: {
            assigned_of: ':assigned of :available',
            free: ':n h free',
            over: ':n h over',
            full: 'No free hours',
            none: 'No available hours',
            logged: 'Logged :h',
            percent_of: ':pct of :available',
            logged_of: ':logged of :assigned',
            above_plan: ':n h above plan',
            below_plan: ':n h below plan',
            as_planned: 'As planned',
            no_plan: 'No plan',
            missing: 'Missing :n h',
        },
        no_working_week: 'No working week',
        team: 'Team',
        legend_plan: 'Current and coming months: assigned % of available hours.',
        legend_past: 'Past months: logged of assigned hours.',
        row_flag: 'Over-allocated in :n months',
        over_tooltip: 'Assigned hours are above available hours.',
        sort_tooltip: 'Sort by free hours',
        sort_past_tooltip: 'Sort by deviation from the plan',
        state: { provisional: 'Provisional', review: 'In review' },
        filter: 'Filter people',
        filter_empty: 'No people match this filter.',
        empty_title: 'No one to show yet',
        empty_body_admin:
            'Set each person’s working week in Settings to see their available hours.',
        empty_body_pm: 'An Admin sets each person’s working week.',
        meter_valuetext: ':assigned of :available assigned, :free',
        meter_no_free: 'no free hours',
        window_length: 'Months',
        window_length_option: ':count months',
        window_length_option_one: '1 month',
        person: {
            open_aria: 'Open the assignments of :name',
            title: ':name: assignments',
            close: 'Close assignments',
        },
    },
};

const adminLabels = {
    people: {
        set_in_settings: 'Set in Settings',
        go_to_settings: 'Go to Settings',
    },
};

/** Owner/Admin (`settings` view and the `admin` labels) or a project manager. */
function share(scope: 'owner' | 'pm' = 'owner') {
    pageProps.profitability = {
        enabled: true,
        url: 'https://app.example.test/profitability',
        views:
            scope === 'owner'
                ? ['projects', 'clients', 'people', 'occupancy', 'settings']
                : ['projects', 'occupancy'],
        organization_url: ORG_URL,
        labels: scope === 'owner' ? { ...labels, admin: adminLabels } : labels,
    };
}

type Cell = {
    month: string;
    available_seconds: number | null;
    no_minimum?: boolean;
    assigned_seconds: number;
    logged_seconds: number | null;
    missing_seconds: number | null;
};

/** Six months; the first two (March current, so February-style past is not in view) carry logs. */
function months(overrides: Partial<Cell>[] = []): Cell[] {
    return MONTHS.map((month, index) => ({
        month,
        available_seconds: 120 * H,
        assigned_seconds: 32 * H,
        logged_seconds: index === 0 ? 10 * H : null,
        missing_seconds: null,
        ...(overrides[index] ?? {}),
    }));
}

function person(overrides: Record<string, unknown> = {}) {
    return {
        member_id: 'm-1',
        name: 'Ana',
        is_placeholder: false,
        months: months(),
        ...overrides,
    };
}

function teamMonth(month: string, overrides: Record<string, number | null> = {}) {
    return {
        month,
        available_seconds: 368 * H,
        assigned_seconds: 310 * H,
        free_seconds: 84 * H,
        missing_seconds: null,
        total_assigned_seconds: 320 * H,
        total_logged_seconds: 40 * H,
        ...overrides,
    };
}

function respond(
    rows: unknown[],
    kpi: Record<string, number> = {},
    meta: Record<string, unknown> = {}
) {
    axiosGet.mockResolvedValue({
        data: {
            data: rows,
            meta: {
                from: '2027-03',
                months: MONTHS,
                current_month: '2027-03-01',
                today: '2027-03-15',
                kpi: {
                    available_seconds: 368 * H,
                    assigned_seconds: 310 * H,
                    free_seconds: 84 * H,
                    over_count: 1,
                    ...kpi,
                },
                team: MONTHS.map((month) => teamMonth(month)),
                ...meta,
            },
        },
    });
}

let wrapper: VueWrapper | null = null;

function mountView() {
    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    wrapper = mount(OccupancyView, {
        attachTo: document.body,
        global: {
            plugins: [[VueQueryPlugin, { queryClient }]],
            // NumberField (person editor) reads the number format through an inject (core app.ts)
            provide: { organization: computed(() => ({ number_format: 'comma-point' })) },
        },
    });
    return wrapper;
}

async function settle() {
    for (let i = 0; i < 4; i++) {
        await nextTick();
        await new Promise((resolve) => setTimeout(resolve, 0));
    }
    await nextTick();
}

function all(testid: string, root: ParentNode = document.body): HTMLElement[] {
    return Array.from(root.querySelectorAll<HTMLElement>(`[data-testid="${testid}"]`));
}

function query(testid: string, root: ParentNode = document.body): HTMLElement | null {
    return all(testid, root)[0] ?? null;
}

function clean(value: string | null | undefined): string {
    return value?.replace(/\s+/g, ' ').trim() ?? '';
}

function text(testid: string, root: ParentNode = document.body): string {
    return clean(query(testid, root)?.textContent);
}

function rowNames(): string[] {
    return all('profitability-occupancy-row').map((row) =>
        text('profitability-occupancy-name', row)
    );
}

function cell(row: HTMLElement, month: string): HTMLElement {
    const found = row.querySelector<HTMLElement>(
        `[data-testid="profitability-occupancy-cell"][data-month="${month}"]`
    );
    if (!found) throw new Error(`no cell ${month}`);
    return found;
}

/** The lines of a month cell, top to bottom. */
function cellLines(root: HTMLElement): string[] {
    return Array.from(root.querySelectorAll('span')).map((line) => clean(line.textContent));
}

describe('OccupancyView', () => {
    beforeEach(() => {
        for (const key of Object.keys(pageProps)) delete pageProps[key];
        axiosGet.mockReset();
        window.history.replaceState(null, '', '/profitability?view=occupancy');
        window.localStorage.clear();
    });

    afterEach(() => {
        wrapper?.unmount();
        wrapper = null;
        document.body.innerHTML = '';
    });

    it('fetches the server window and shows the four KPI tiles for the first month', async () => {
        share();
        respond([person()]);
        mountView();
        await settle();

        expect(axiosGet).toHaveBeenCalledWith(`${ORG_URL}/views/occupancy`, {
            params: { months: 3 },
        });
        expect(query('profitability-occupancy-view')).not.toBeNull();
        const values = Array.from(document.body.querySelectorAll('dd')).map((dd) =>
            clean(dd.textContent)
        );
        expect(values).toEqual(['368 h', '84 %', '84 h', '1']);
        expect(query('profitability-occupancy-kpi-over-icon')).not.toBeNull();
        expect(text('profitability-occupancy-kpi-caption')).toBe('Figures for Mar 2027.');
        expect(text('profitability-occupancy-window')).toBe('Mar – Aug 2027');
    });

    it('renders one row per person with the assigned share, a meter, free hours and logged', async () => {
        share();
        respond([person(), person({ member_id: 'm-2', name: 'Bo' })]);
        mountView();
        await settle();

        const table = document.body.querySelector('[role="table"]');
        expect(table?.getAttribute('aria-label')).toBe('Occupancy');
        expect(rowNames()).toEqual(['Ana', 'Bo']);
        const row = all('profitability-occupancy-row')[0] as HTMLElement;
        const march = cell(row, '2027-03-01');
        expect(text('profitability-occupancy-share', march)).toBe('27 % of 120 h');
        expect(text('profitability-occupancy-status', march)).toBe('88 h free');
        expect(text('profitability-occupancy-logged', march)).toBe('Logged 10 h');
        const meter = march.querySelector('[role="meter"]');
        expect(meter?.getAttribute('aria-valuetext')).toBe('32 h of 120 h assigned, 88 h free');
        expect(meter?.getAttribute('aria-valuenow')).toBe(String(32 * H));
        expect(meter?.getAttribute('aria-valuemax')).toBe(String(120 * H));
        expect(all('profitability-allocation-meter', row)).toHaveLength(6);
    });

    it('marks the current month header with the (this month) suffix', async () => {
        share();
        respond([person()]);
        mountView();
        await settle();

        const headers = all('profitability-occupancy-month-header');
        expect(headers).toHaveLength(6);
        const current = Array.from(headers[0]?.querySelectorAll('span') ?? []).map((span) =>
            clean(span.textContent)
        );
        expect(current).toEqual(['Mar 2027', '(this month)']);
        expect(headers[0]?.querySelector('span')?.className).toContain('font-semibold');
        expect(clean(headers[1]?.textContent)).toBe('Apr 2027');
    });

    it('shows an over cell with the red icon, the words and the red meter portion', async () => {
        share();
        respond([person({ months: months([{ assigned_seconds: 126 * H }]) })]);
        mountView();
        await settle();

        const row = all('profitability-occupancy-row')[0] as HTMLElement;
        const march = cell(row, '2027-03-01');
        expect(march.getAttribute('data-status')).toBe('over');
        const over = query('profitability-occupancy-over', march) as HTMLElement;
        expect(clean(over.textContent)).toBe('6 h over');
        expect(over.className).toContain('text-red-700');
        expect(over.className).toContain('font-semibold');
        expect(over.querySelector('svg')).not.toBeNull();
        expect(query('profitability-allocation-meter-over', march)).not.toBeNull();
        expect(march.querySelector('[role="meter"]')?.getAttribute('aria-valuetext')).toBe(
            '126 h of 120 h assigned, 6 h over'
        );
        // The neighbour month is not over
        expect(query('profitability-occupancy-over', cell(row, '2027-04-01'))).toBeNull();
    });

    it('shows full and no-available-hours states in words', async () => {
        share();
        respond([
            person({
                months: months([
                    { assigned_seconds: 120 * H },
                    { available_seconds: 0, assigned_seconds: 0 },
                ]),
            }),
        ]);
        mountView();
        await settle();

        const row = all('profitability-occupancy-row')[0] as HTMLElement;
        expect(text('profitability-occupancy-status', cell(row, '2027-03-01'))).toBe(
            'No free hours'
        );
        expect(text('profitability-occupancy-status', cell(row, '2027-04-01'))).toBe(
            'No available hours'
        );
        expect(
            cell(row, '2027-03-01').querySelector('[role="meter"]')?.getAttribute('aria-valuetext')
        ).toBe('120 h of 120 h assigned, no free hours');
    });

    it('omits the logged line in future months, never "Logged 0 h"', async () => {
        share();
        respond([person()]);
        mountView();
        await settle();

        const row = all('profitability-occupancy-row')[0] as HTMLElement;
        expect(all('profitability-occupancy-logged', row)).toHaveLength(1);
        for (const month of MONTHS.slice(1)) {
            expect(query('profitability-occupancy-logged', cell(row, month))).toBeNull();
        }
    });

    // Owner request 2026-12-03: a person's name opens the per-person editor; a placeholder's stays text
    it('opens the person editor from a name with the Occupancy window, never for a placeholder', async () => {
        share();
        const occupancy = {
            data: {
                data: [
                    person(),
                    person({ member_id: 'm-9', name: 'Old Timer', is_placeholder: true }),
                ],
                meta: {
                    from: '2027-03',
                    months: MONTHS,
                    current_month: '2027-03-01',
                    today: '2027-03-15',
                    kpi: null,
                },
            },
        };
        const personPayload = {
            data: {
                data: {
                    member_id: 'm-1',
                    name: 'Ana',
                    months: {},
                    projects: [],
                    other_months: {},
                    assignable_projects: [],
                },
                meta: {
                    from: '2027-03',
                    months: MONTHS,
                    current_month: '2027-03-01',
                    today: '2027-03-15',
                },
            },
        };
        axiosGet.mockImplementation((url: string) =>
            Promise.resolve(url.includes('/people/') ? personPayload : occupancy)
        );
        mountView();
        await settle();

        const buttons = all('profitability-occupancy-open-person');
        expect(buttons.map((button) => button.getAttribute('data-member-id'))).toEqual(['m-1']);
        expect(buttons[0]?.getAttribute('aria-label')).toBe('Open the assignments of Ana');
        expect(buttons[0]?.tagName).toBe('BUTTON');
        // The placeholder's name is plain text inside its row
        const placeholderRow = all('profitability-occupancy-row').find(
            (row) => row.getAttribute('data-member-id') === 'm-9'
        );
        expect(placeholderRow?.querySelector('button[data-testid]')).toBeNull();
        expect(query('profitability-person-assignments-dialog')).toBeNull();

        buttons[0]?.click();
        await settle();

        expect(axiosGet).toHaveBeenCalledWith(`${ORG_URL}/people/m-1/assignments`, {
            params: { from: '2027-03' },
        });
        expect(query('profitability-person-assignments-dialog')).not.toBeNull();
        expect(text('profitability-person-assignments-dialog')).toContain('Ana: assignments');

        (query('profitability-person-assignments-close') as HTMLElement).click();
        await settle();
        expect(query('profitability-person-assignments-dialog')).toBeNull();
    });

    it('shows the Former member badge and the full name as a title for placeholders', async () => {
        share();
        respond([person({ member_id: 'm-9', name: 'Old Timer', is_placeholder: true })]);
        mountView();
        await settle();

        expect(text('profitability-occupancy-former')).toBe('Former member');
        expect(query('profitability-occupancy-name')?.getAttribute('title')).toBe('Old Timer');
    });

    it('shows hours only: no amount, cost, margin or currency symbol', async () => {
        share();
        respond([
            person({ months: months([{ assigned_seconds: 126 * H }]) }),
            person({ member_id: 'm-2', name: 'Bo' }),
        ]);
        mountView();
        await settle();

        const content = clean(query('profitability-occupancy-view')?.textContent);
        expect(content).not.toMatch(/amount|cost|margin|revenue|rate/i);
        expect(content).not.toMatch(/[€$£¥]/);
        expect(content).toContain('h');
    });

    it('sorts by name first, then by free hours of a clicked month with aria-sort', async () => {
        share();
        respond([
            person({ member_id: 'm-3', name: 'Carla', months: months([{ assigned_seconds: 0 }]) }),
            person({
                member_id: 'm-1',
                name: 'Ana',
                months: months([{ assigned_seconds: 130 * H }]),
            }),
            person({
                member_id: 'm-2',
                name: 'Bo',
                months: months([{ available_seconds: null, assigned_seconds: 0 }]),
            }),
            person({
                member_id: 'm-4',
                name: 'Dan',
                months: months([{ assigned_seconds: 60 * H }]),
            }),
        ]);
        mountView();
        await settle();

        expect(rowNames()).toEqual(['Ana', 'Bo', 'Carla', 'Dan']);
        expect(query('profitability-occupancy-person-header')?.getAttribute('aria-sort')).toBe(
            'ascending'
        );
        const march = all('profitability-occupancy-month-header')[0] as HTMLElement;
        expect(march.getAttribute('aria-sort')).toBe('none');

        (query('profitability-occupancy-sort-month', march) as HTMLElement).click();
        await settle();

        // Carla 120 h free, Dan 60 h free, Ana 10 h over, Bo without a working week last
        expect(rowNames()).toEqual(['Carla', 'Dan', 'Ana', 'Bo']);
        expect(march.getAttribute('aria-sort')).toBe('descending');
        expect(query('profitability-occupancy-person-header')?.getAttribute('aria-sort')).toBe(
            'none'
        );
        expect(all('profitability-occupancy-month-header')[1]?.getAttribute('aria-sort')).toBe(
            'none'
        );

        (query('profitability-occupancy-sort-name') as HTMLElement).click();
        await settle();
        expect(rowNames()).toEqual(['Ana', 'Bo', 'Carla', 'Dan']);
    });

    it('offers no filter for 10 people', async () => {
        share();
        respond(
            Array.from({ length: 10 }, (_, index) =>
                person({ member_id: `m-${index}`, name: `Person ${index}` })
            )
        );
        mountView();
        await settle();

        expect(all('profitability-occupancy-row')).toHaveLength(10);
        expect(query('profitability-occupancy-filter')).toBeNull();
    });

    it('filters 11 people by name, and Show all clears a filter without matches', async () => {
        share();
        respond([
            ...Array.from({ length: 10 }, (_, index) =>
                person({ member_id: `m-${index}`, name: `Person ${index}` })
            ),
            person({ member_id: 'm-ana', name: 'Ana Lopez' }),
        ]);
        mountView();
        await settle();

        const input = query('profitability-occupancy-filter') as HTMLInputElement;
        expect(input).not.toBeNull();
        expect(input.getAttribute('aria-label')).toBe('Filter people');

        input.value = 'lopez';
        input.dispatchEvent(new Event('input'));
        await settle();
        expect(rowNames()).toEqual(['Ana Lopez']);

        input.value = 'nobody';
        input.dispatchEvent(new Event('input'));
        await settle();
        expect(all('profitability-occupancy-row')).toHaveLength(0);
        expect(text('profitability-occupancy-filter-empty')).toContain(
            'No people match this filter.'
        );

        (query('profitability-occupancy-show-all') as HTMLElement).click();
        await settle();
        expect(all('profitability-occupancy-row')).toHaveLength(11);
        expect((query('profitability-occupancy-filter') as HTMLInputElement).value).toBe('');
    });

    it('flags a person over in any visible month with the number of months', async () => {
        share();
        respond([
            person({
                months: months([{ assigned_seconds: 130 * H }, {}, { assigned_seconds: 121 * H }]),
            }),
            person({ member_id: 'm-2', name: 'Bo' }),
        ]);
        mountView();
        await settle();

        const flags = all('profitability-occupancy-row-flag');
        expect(flags).toHaveLength(1);
        expect(flags[0]?.getAttribute('aria-label')).toBe('Over-allocated in 2 months');
        expect(flags[0]?.getAttribute('tabindex')).toBe('0');
        expect(flags[0]?.className).toContain('text-red-700');
        expect(flags[0]?.closest('[data-testid="profitability-occupancy-row"]')).toBe(
            all('profitability-occupancy-row')[0]
        );
        // The over status line is focusable so its tooltip is reachable by keyboard
        expect(query('profitability-occupancy-over')?.getAttribute('tabindex')).toBe('0');
    });

    it('shows only "No working week" in a cell without a week, with Set in Settings for an Owner', async () => {
        share('owner');
        respond([
            person({
                member_id: 'm-7',
                months: months([{ available_seconds: null, assigned_seconds: 8 * H }]),
            }),
        ]);
        mountView();
        await settle();

        const row = all('profitability-occupancy-row')[0] as HTMLElement;
        const march = cell(row, '2027-03-01');
        expect(march.getAttribute('data-status')).toBe('no_week');
        expect(query('profitability-allocation-meter', march)).toBeNull();
        expect(query('profitability-occupancy-logged', march)).toBeNull();
        expect(text('profitability-occupancy-no-working-week', march)).toContain('No working week');
        const link = query('profitability-occupancy-set-in-settings', march);
        expect(link?.textContent?.trim()).toBe('Set in Settings');
        const href = new URL(link?.getAttribute('href') ?? '', 'https://app.example.test');
        expect(href.searchParams.get('view')).toBe('settings');
        expect(href.searchParams.get('member')).toBe('m-7');
    });

    it('says "No minimum hours" with planned and logged hours: no %, meter, limit or Settings link', async () => {
        share();
        const free = { available_seconds: null, no_minimum: true };
        respond([
            person({
                months: months([
                    { ...free, assigned_seconds: 60 * H, logged_seconds: 12 * H },
                    { ...free, assigned_seconds: 0 },
                ]),
            }),
        ]);
        mountView();
        await settle();

        const row = query('profitability-occupancy-row') as HTMLElement;
        const march = cell(row, '2027-03-01');
        expect(march.getAttribute('data-status')).toBe('no_minimum');
        expect(cellLines(march)).toEqual(['60 h', 'No minimum hours', 'Logged 12 h']);
        expect(cellLines(cell(row, '2027-04-01'))).toEqual(['No minimum hours']);
        expect(query('profitability-allocation-meter', march)).toBeNull();
        expect(query('profitability-occupancy-set-in-settings')).toBeNull();
        expect(query('profitability-occupancy-row-flag')).toBeNull();
    });

    it('shows a mixed month as usual, but never over', async () => {
        share();
        const mixed = { available_seconds: 80 * H, no_minimum: true };
        respond([
            person({
                months: months([
                    { ...mixed, assigned_seconds: 100 * H },
                    { ...mixed, assigned_seconds: 20 * H },
                ]),
            }),
        ]);
        mountView();
        await settle();

        const row = query('profitability-occupancy-row') as HTMLElement;
        const march = cell(row, '2027-03-01');
        expect(cellLines(march)).toEqual(['125 % of 80 h', 'No minimum hours', 'Logged 10 h']);
        expect(query('profitability-allocation-meter', march)).toBeNull();
        expect(query('profitability-occupancy-over')).toBeNull();
        expect(query('profitability-occupancy-row-flag')).toBeNull();
        const april = cell(row, '2027-04-01');
        expect(text('profitability-occupancy-share', april)).toBe('25 % of 80 h');
        expect(text('profitability-occupancy-status', april)).toBe('60 h free');
        expect(query('profitability-allocation-meter', april)).not.toBeNull();
    });

    it('is not empty when everybody is without minimum hours', async () => {
        share();
        respond([
            person({
                months: months(MONTHS.map(() => ({ available_seconds: null, no_minimum: true }))),
            }),
        ]);
        mountView();
        await settle();
        expect(query('profitability-occupancy-empty')).toBeNull();
        expect(rowNames()).toEqual(['Ana']);
    });

    it('a project manager sees "No working week" without the Settings link', async () => {
        share('pm');
        respond([person({ months: months([{ available_seconds: null }]) })]);
        mountView();
        await settle();

        expect(text('profitability-occupancy-no-working-week')).toBe('No working week');
        expect(query('profitability-occupancy-set-in-settings')).toBeNull();
    });

    it('first load: a busy spinner card and -- in every KPI tile, no table', async () => {
        share();
        axiosGet.mockReturnValue(new Promise(() => {}));
        mountView();
        await settle();

        const loading = query('profitability-occupancy-loading');
        expect(loading?.getAttribute('aria-busy')).toBe('true');
        expect(loading?.className).toContain('py-12');
        const values = Array.from(document.body.querySelectorAll('dd')).map((dd) =>
            clean(dd.textContent)
        );
        expect(values).toEqual(['--', '--', '--', '--']);
        expect(query('profitability-occupancy-kpi-over-icon')).toBeNull();
        expect(query('profitability-occupancy-table')).toBeNull();
        expect(query('profitability-occupancy-kpi-caption')).toBeNull();
    });

    it('shows the load error with Try again, which refetches', async () => {
        share();
        axiosGet.mockRejectedValue(new Error('network'));
        mountView();
        // The query retries once after 300 ms before it reports the error
        await new Promise((resolve) => setTimeout(resolve, 400));
        await settle();

        expect(text('profitability-occupancy-error')).toContain('Couldn’t load');
        expect(query('profitability-occupancy-table')).toBeNull();
        expect(document.body.querySelectorAll('dd')).toHaveLength(0);

        axiosGet.mockReset();
        respond([person()]);
        (query('profitability-occupancy-retry') as HTMLElement).click();
        await settle();
        expect(axiosGet).toHaveBeenCalledTimes(1);
        expect(query('profitability-occupancy-error')).toBeNull();
        expect(all('profitability-occupancy-row')).toHaveLength(1);
    });

    it('empty for an Owner: heading, the admin body and Go to Settings', async () => {
        share('owner');
        respond(
            [
                person({ months: months(MONTHS.map(() => ({ available_seconds: null }))) }),
                person({
                    member_id: 'm-2',
                    name: 'Bo',
                    months: months(MONTHS.map(() => ({ available_seconds: null }))),
                }),
            ],
            { available_seconds: 0, assigned_seconds: 0, free_seconds: 0, over_count: 0 }
        );
        mountView();
        await settle();

        const empty = query('profitability-occupancy-empty') as HTMLElement;
        expect(empty.className).toContain('py-12');
        expect(clean(empty.querySelector('p')?.textContent)).toBe('No one to show yet');
        expect(text('profitability-occupancy-empty-body')).toBe(
            'Set each person’s working week in Settings to see their available hours.'
        );
        const link = query('profitability-occupancy-go-to-settings');
        expect(link?.textContent?.trim()).toBe('Go to Settings');
        const href = new URL(link?.getAttribute('href') ?? '', 'https://app.example.test');
        expect(href.searchParams.get('view')).toBe('settings');
        expect(href.searchParams.get('member')).toBeNull();
        expect(query('profitability-occupancy-table')).toBeNull();
    });

    it('empty for a project manager: the PM body and no link', async () => {
        share('pm');
        respond([person({ months: months(MONTHS.map(() => ({ available_seconds: null }))) })], {
            over_count: 0,
        });
        mountView();
        await settle();

        expect(query('profitability-occupancy-empty')).not.toBeNull();
        expect(text('profitability-occupancy-empty-body')).toBe(
            'An Admin sets each person’s working week.'
        );
        expect(query('profitability-occupancy-go-to-settings')).toBeNull();
    });

    it('populated with nobody over: the over tile shows 0 without the icon', async () => {
        share();
        respond([person()], { over_count: 0 });
        mountView();
        await settle();

        expect(text('profitability-occupancy-kpi-over')).toBe('0');
        expect(query('profitability-occupancy-kpi-over-icon')).toBeNull();
        expect(all('profitability-occupancy-row-flag')).toHaveLength(0);
        expect(all('profitability-occupancy-row')).toHaveLength(1);
    });

    it('moves by the window length (3 by default), keeps the rows while refetching and writes ?from=', async () => {
        share();
        respond([person()]);
        mountView();
        await settle();

        let resolveNext: (value: unknown) => void = () => {};
        axiosGet.mockReturnValueOnce(new Promise((resolve) => (resolveNext = resolve)));
        (query('profitability-occupancy-next') as HTMLElement).click();
        await settle();

        expect(axiosGet).toHaveBeenLastCalledWith(`${ORG_URL}/views/occupancy`, {
            params: { from: '2027-06', months: 3 },
        });
        expect(new URL(window.location.href).searchParams.get('from')).toBe('2027-06');
        // Refetch: the previous window stays, the toolbar spinner shows, no loading card
        expect(all('profitability-occupancy-row')).toHaveLength(1);
        expect(query('profitability-occupancy-refreshing')).not.toBeNull();
        expect(query('profitability-occupancy-loading')).toBeNull();

        const next = ['2027-06-01', '2027-07-01', '2027-08-01'];
        resolveNext({
            data: {
                data: [
                    person({
                        months: next.map((month) => ({
                            month,
                            available_seconds: 120 * H,
                            assigned_seconds: 0,
                            logged_seconds: null,
                        })),
                    }),
                ],
                meta: {
                    from: '2027-06',
                    months: next,
                    window_months: 3,
                    current_month: '2027-03-01',
                    today: '2027-03-15',
                    kpi: {
                        available_seconds: 120 * H,
                        assigned_seconds: 0,
                        free_seconds: 120 * H,
                        over_count: 0,
                    },
                },
            },
        });
        await settle();

        expect(query('profitability-occupancy-refreshing')).toBeNull();
        expect(text('profitability-occupancy-window')).toBe('Jun – Aug 2027');
        expect(text('profitability-occupancy-kpi-caption')).toBe('Figures for Jun 2027.');
        expect(all('profitability-occupancy-logged')).toHaveLength(0);
        // Off-window: "This month" goes back to the server's current month
        const thisMonth = query('profitability-occupancy-this-month') as HTMLElement;
        expect(thisMonth.textContent?.trim()).toBe('This month');
        respond([person()]);
        thisMonth.click();
        await settle();
        expect(axiosGet).toHaveBeenLastCalledWith(`${ORG_URL}/views/occupancy`, {
            params: { from: '2027-03', months: 3 },
        });
        expect(query('profitability-occupancy-this-month')).toBeNull();
    });

    it('starts from a valid ?from= and ignores a malformed one', async () => {
        window.history.replaceState(null, '', '/profitability?view=occupancy&from=2026-12');
        share();
        respond([person()]);
        mountView();
        await settle();
        expect(axiosGet).toHaveBeenCalledWith(`${ORG_URL}/views/occupancy`, {
            params: { from: '2026-12', months: 3 },
        });

        wrapper?.unmount();
        axiosGet.mockReset();
        window.history.replaceState(null, '', '/profitability?view=occupancy&from=2026-13');
        respond([person()]);
        mountView();
        await settle();
        expect(axiosGet).toHaveBeenCalledWith(`${ORG_URL}/views/occupancy`, {
            params: { months: 3 },
        });
    });

    describe('window length', () => {
        const STORAGE_KEY = 'profitability.occupancy.months';

        function lengthSelect() {
            return wrapper!.findComponent(Select);
        }

        async function pickLength(value: string) {
            lengthSelect().vm.$emit('update:modelValue', value);
            await settle();
        }

        it('shows 3 months by default behind a "Months" select with 1, 3, 6 and 12', async () => {
            share();
            respond([person()]);
            mountView();
            await settle();

            expect(axiosGet).toHaveBeenCalledWith(`${ORG_URL}/views/occupancy`, {
                params: { months: 3 },
            });
            expect(lengthSelect().props('modelValue')).toBe('3');
            const trigger = query('profitability-occupancy-window-length');
            expect(trigger?.getAttribute('aria-label')).toBe('Months');
            expect(query('profitability-occupancy-toolbar')?.contains(trigger as Node)).toBe(true);

            (trigger as HTMLElement).dispatchEvent(
                new KeyboardEvent('keydown', { key: 'Enter', bubbles: true })
            );
            await settle();
            const items = wrapper!.findAllComponents(SelectItem);
            expect(items.map((item) => item.props('value'))).toEqual(['1', '3', '6', '12']);
            expect(items.map((item) => clean(item.text()))).toEqual([
                '1 month',
                '3 months',
                '6 months',
                '12 months',
            ]);
        });

        it('re-queries with months=6, remembers the choice and writes ?months=', async () => {
            share();
            respond([person()]);
            mountView();
            await settle();

            await pickLength('6');

            // Same start (the server's month while no ?from= is set), six months
            expect(axiosGet).toHaveBeenLastCalledWith(`${ORG_URL}/views/occupancy`, {
                params: { months: 6 },
            });
            expect(window.localStorage.getItem(STORAGE_KEY)).toBe('6');
            expect(new URL(window.location.href).searchParams.get('months')).toBe('6');
            expect(lengthSelect().props('modelValue')).toBe('6');
        });

        it('ignores a value outside 1, 3, 6 and 12 from the select', async () => {
            share();
            respond([person()]);
            mountView();
            await settle();
            const calls = axiosGet.mock.calls.length;

            await pickLength('5');

            expect(axiosGet.mock.calls.length).toBe(calls);
            expect(window.localStorage.getItem(STORAGE_KEY)).toBeNull();
            expect(lengthSelect().props('modelValue')).toBe('3');
        });

        it('restores the stored length', async () => {
            window.localStorage.setItem(STORAGE_KEY, '12');
            share();
            respond([person()]);
            mountView();
            await settle();

            expect(axiosGet).toHaveBeenCalledWith(`${ORG_URL}/views/occupancy`, {
                params: { months: 12 },
            });
            expect(lengthSelect().props('modelValue')).toBe('12');
        });

        it.each(['5', '0', 'many', '6.5', ''])(
            'falls back to 3 for the stored value "%s"',
            async (stored) => {
                window.localStorage.setItem(STORAGE_KEY, stored);
                share();
                respond([person()]);
                mountView();
                await settle();

                expect(axiosGet).toHaveBeenCalledWith(`${ORG_URL}/views/occupancy`, {
                    params: { months: 3 },
                });
            }
        );

        it('falls back to 3 when storage cannot be read', async () => {
            const getItem = vi.spyOn(Storage.prototype, 'getItem').mockImplementation(() => {
                throw new Error('blocked');
            });
            try {
                share();
                respond([person()]);
                mountView();
                await settle();

                expect(axiosGet).toHaveBeenCalledWith(`${ORG_URL}/views/occupancy`, {
                    params: { months: 3 },
                });
            } finally {
                getItem.mockRestore();
            }
        });

        it('a valid ?months= wins over the stored length; an invalid one is ignored', async () => {
            window.localStorage.setItem(STORAGE_KEY, '12');
            window.history.replaceState(null, '', '/profitability?view=occupancy&months=6');
            share();
            respond([person()]);
            mountView();
            await settle();
            expect(axiosGet).toHaveBeenCalledWith(`${ORG_URL}/views/occupancy`, {
                params: { months: 6 },
            });

            wrapper?.unmount();
            axiosGet.mockReset();
            window.history.replaceState(null, '', '/profitability?view=occupancy&months=7');
            respond([person()]);
            mountView();
            await settle();
            expect(axiosGet).toHaveBeenCalledWith(`${ORG_URL}/views/occupancy`, {
                params: { months: 12 },
            });
        });

        it('the arrows step by the chosen length', async () => {
            window.localStorage.setItem(STORAGE_KEY, '6');
            share();
            respond([person()]);
            mountView();
            await settle();

            (query('profitability-occupancy-next') as HTMLElement).click();
            await settle();
            expect(axiosGet).toHaveBeenLastCalledWith(`${ORG_URL}/views/occupancy`, {
                params: { from: '2027-09', months: 6 },
            });

            await pickLength('12');
            (query('profitability-occupancy-previous') as HTMLElement).click();
            await settle();
            expect(axiosGet).toHaveBeenLastCalledWith(`${ORG_URL}/views/occupancy`, {
                params: { from: '2026-03', months: 12 },
            });
        });

        it('lays out one grid column per month the server sent', async () => {
            share();
            respond([person()]);
            mountView();
            await settle();

            expect(query('profitability-occupancy-table')?.getAttribute('style')).toContain(
                'repeat(6, minmax(136px, 1fr))'
            );
        });
    });

    // UI-D38: a past month says what happened. The window starts in January; March is running
    describe('past months', () => {
        const PAST_WINDOW = ['2027-01-01', '2027-02-01', '2027-03-01'];

        function pastMonths(january: Partial<Cell> = {}, february: Partial<Cell> = {}): Cell[] {
            return PAST_WINDOW.map((month, index) => ({
                month,
                available_seconds: 160 * H,
                assigned_seconds: 160 * H,
                logged_seconds: index === 2 ? 10 * H : 160 * H,
                missing_seconds: null,
                ...(index === 0 ? january : index === 1 ? february : {}),
            }));
        }

        const PAST_META = {
            from: '2027-01',
            months: PAST_WINDOW,
            month_states: {
                '2027-01-01': 'final',
                '2027-02-01': 'review',
                '2027-03-01': 'open',
            },
        };

        async function show(rows: unknown[], meta: Record<string, unknown> = {}) {
            share();
            respond(rows, {}, { ...PAST_META, ...meta });
            mountView();
            await settle();
        }

        function lines(month: string, row = 0): string[] {
            const past = query(
                'profitability-occupancy-past',
                cell(all('profitability-occupancy-row')[row] as HTMLElement, month)
            ) as HTMLElement;
            return Array.from(past.children).map((line) => clean(line.textContent));
        }

        it('shows logged of assigned, the deviation and amber missing hours, without a meter', async () => {
            await show([
                person({
                    months: pastMonths(
                        { logged_seconds: 172 * H, missing_seconds: 0 },
                        { logged_seconds: 152 * H, missing_seconds: 8 * H }
                    ),
                }),
            ]);

            expect(lines('2027-01-01')).toEqual(['172 h of 160 h', '12 h above plan']);
            expect(lines('2027-02-01')).toEqual([
                '152 h of 160 h',
                '8 h below plan',
                'Missing 8 h',
            ]);
            const row = all('profitability-occupancy-row')[0] as HTMLElement;
            const february = cell(row, '2027-02-01');
            expect(february.getAttribute('data-status')).toBe('past');
            expect(february.querySelector('[role="meter"]')).toBeNull();
            expect(february.innerHTML).not.toContain('text-red');
            const missing = query('profitability-occupancy-missing', february) as HTMLElement;
            expect(missing.className).toContain('text-amber-800');
            expect(missing.className).toContain('font-semibold');
            expect(missing.querySelector('svg')).not.toBeNull();
            expect(query('profitability-occupancy-deviation', february)?.className).toContain(
                'text-text-secondary'
            );
            // The month still running keeps the planning lines and never shows missing hours
            const march = cell(row, '2027-03-01');
            expect(query('profitability-occupancy-past', march)).toBeNull();
            expect(query('profitability-occupancy-missing', march)).toBeNull();
            expect(text('profitability-occupancy-logged', march)).toBe('Logged 10 h');
        });

        it('says "No minimum hours" where missing hours would be', async () => {
            share();
            const free = { available_seconds: null, no_minimum: true };
            respond(
                [
                    person({
                        months: pastMonths(
                            { ...free, assigned_seconds: 60 * H, logged_seconds: 48 * H },
                            { available_seconds: 80 * H, no_minimum: true, missing_seconds: 8 * H }
                        ),
                    }),
                ],
                {},
                PAST_META
            );
            mountView();
            await settle();

            const row = query('profitability-occupancy-row') as HTMLElement;
            expect(cellLines(cell(row, '2027-01-01'))).toEqual([
                '48 h of 60 h',
                '12 h below plan',
                'No minimum hours',
            ]);
            // A mixed month keeps the missing hours of its ordinary days
            const mixed = cell(row, '2027-02-01');
            expect(text('profitability-occupancy-missing', mixed)).toBe('Missing 8 h');
            expect(query('profitability-occupancy-no-minimum', mixed)).toBeNull();
        });

        it('says "As planned" and "No plan", and keeps both lines without a working week', async () => {
            await show([
                person({
                    months: pastMonths(
                        { assigned_seconds: 0, logged_seconds: 152 * H },
                        { available_seconds: null }
                    ),
                }),
            ]);

            expect(lines('2027-01-01')).toEqual(['Logged 152 h', 'No plan']);
            expect(lines('2027-02-01')).toEqual(['160 h of 160 h', 'As planned']);
            expect(query('profitability-occupancy-no-working-week')).toBeNull();
        });

        it('labels the past months that can still change, and nothing for final or unlocked ones', async () => {
            await show([person({ months: pastMonths() })]);
            const headers = () =>
                all('profitability-occupancy-month-header').map((header) =>
                    text('profitability-occupancy-month-state', header)
                );
            expect(headers()).toEqual(['', 'In review', '']);

            wrapper?.unmount();
            await show([person({ months: pastMonths() })], {
                month_states: { '2027-01-01': null, '2027-02-01': 'open', '2027-03-01': 'open' },
            });
            expect(headers()).toEqual(['', 'Provisional', '']);
        });

        it('sorts a past month header by deviation and says so in its tooltip', async () => {
            const logged = (seconds: number) => pastMonths({}, { logged_seconds: seconds });
            await show([
                person({ months: logged(150 * H) }),
                person({ member_id: 'm-2', name: 'Bo', months: logged(170 * H) }),
                person({ member_id: 'm-3', name: 'Carla', months: logged(160 * H) }),
            ]);

            const february = all('profitability-occupancy-month-header')[1] as HTMLElement;
            const button = query('profitability-occupancy-sort-month', february) as HTMLElement;
            button.click();
            await settle();
            expect(rowNames()).toEqual(['Bo', 'Carla', 'Ana']);
            expect(february.getAttribute('aria-sort')).toBe('descending');

            button.dispatchEvent(new FocusEvent('focus'));
            await settle();
            expect(document.body.textContent).toContain('Sort by deviation from the plan');
        });

        it('flags only over-allocation of the current and coming months', async () => {
            await show([
                person({
                    months: pastMonths(
                        { assigned_seconds: 200 * H },
                        { assigned_seconds: 200 * H }
                    ),
                }),
            ]);

            expect(query('profitability-occupancy-row-flag')).toBeNull();
            expect(query('profitability-occupancy-over')).toBeNull();
        });
    });

    // UI-D38 and UI-D39: how full each person and the team are
    describe('assigned share and Team row', () => {
        function teamCell(month = '2027-03-01'): HTMLElement {
            const row = query('profitability-occupancy-team') as HTMLElement;
            return row.querySelector<HTMLElement>(
                `[data-testid="profitability-occupancy-team-cell"][data-month="${month}"]`
            ) as HTMLElement;
        }

        function tile(): string {
            return clean(document.body.querySelectorAll('dd')[1]?.textContent);
        }

        const week = (available: number | null, assigned: number) =>
            months([{ available_seconds: available, assigned_seconds: assigned }]);

        const THREE = [
            person({ months: week(160 * H, 120 * H) }),
            person({ member_id: 'm-2', name: 'Bo', months: week(80 * H, 40 * H) }),
            person({ member_id: 'm-3', name: 'Carla', months: week(null, 10 * H) }),
        ];

        const THREE_TEAM = teamMonth('2027-03-01', {
            available_seconds: 240 * H,
            assigned_seconds: 160 * H,
            free_seconds: 80 * H,
        });

        it('reads share, meter, free and, in the current month only, logged hours', async () => {
            share();
            respond([
                person({
                    months: months([
                        {
                            available_seconds: 160 * H,
                            assigned_seconds: 120 * H,
                            logged_seconds: 60 * H,
                        },
                        { available_seconds: 160 * H, assigned_seconds: 120 * H },
                    ]),
                }),
            ]);
            mountView();
            await settle();

            const row = all('profitability-occupancy-row')[0] as HTMLElement;
            const march = cell(row, '2027-03-01');
            expect(text('profitability-occupancy-share', march)).toBe('75 % of 160 h');
            expect(march.querySelector('[role="meter"]')?.getAttribute('aria-valuetext')).toBe(
                '120 h of 160 h assigned, 40 h free'
            );
            expect(text('profitability-occupancy-status', march)).toBe('40 h free');
            expect(text('profitability-occupancy-logged', march)).toBe('Logged 60 h');
            const april = cell(row, '2027-04-01');
            expect(text('profitability-occupancy-share', april)).toBe('75 % of 160 h');
            expect(query('profitability-occupancy-logged', april)).toBeNull();
        });

        it('shows hours, not a percent, when nothing is available', async () => {
            share();
            respond([
                person({
                    months: months([
                        { available_seconds: 0, assigned_seconds: 20 * H },
                        { available_seconds: 0, assigned_seconds: 0 },
                    ]),
                }),
            ]);
            mountView();
            await settle();

            const row = all('profitability-occupancy-row')[0] as HTMLElement;
            expect(text('profitability-occupancy-share', cell(row, '2027-03-01'))).toBe(
                '20 h of 0 h'
            );
            const april = cell(row, '2027-04-01');
            expect(query('profitability-occupancy-share', april)).toBeNull();
            expect(text('profitability-occupancy-status', april)).toBe('No available hours');
        });

        it('puts the weighted team figures first, without a meter and not clickable', async () => {
            share();
            respond(THREE, {}, { team: [THREE_TEAM] });
            mountView();
            await settle();

            const team = query('profitability-occupancy-team') as HTMLElement;
            expect(clean(team.firstElementChild?.textContent)).toBe('Team');
            expect(team.firstElementChild?.className).toContain('sticky');
            expect(team.firstElementChild?.className).toContain('font-semibold');
            // 160 of 240 h: not the 62.5 % mean of 75 % and 50 %
            expect(text('profitability-occupancy-share', teamCell())).toBe('67 % of 240 h');
            expect(text('profitability-occupancy-status', teamCell())).toBe('80 h free');
            expect(team.querySelector('[role="meter"], button, a')).toBeNull();
            expect(query('profitability-occupancy-logged', team)).toBeNull();
            // First row under the header
            const table = query('profitability-occupancy-table') as HTMLElement;
            const testids = Array.from(table.querySelectorAll('[role="row"]')).map((row) =>
                row.getAttribute('data-testid')
            );
            expect(testids[0]).toBe('profitability-occupancy-team');
            expect(tile()).toBe('67 %');
        });

        it('shows a past month of the team as logged of assigned, deviation and missing', async () => {
            share();
            respond(
                [person()],
                {},
                {
                    current_month: '2027-04-01',
                    team: [
                        teamMonth('2027-03-01', {
                            total_assigned_seconds: 2400 * H,
                            total_logged_seconds: 2280 * H,
                            missing_seconds: 90 * H,
                        }),
                    ],
                }
            );
            mountView();
            await settle();

            const past = query('profitability-occupancy-past', teamCell()) as HTMLElement;
            expect(Array.from(past.children).map((line) => clean(line.textContent))).toEqual([
                '2,280 h of 2,400 h',
                '120 h below plan',
                'Missing 90 h',
            ]);
        });

        it('leaves the tile unknown and the Team row in words without anybody available', async () => {
            share();
            respond(
                [person()],
                {},
                {
                    team: [
                        teamMonth('2027-03-01', {
                            available_seconds: 0,
                            assigned_seconds: 0,
                            free_seconds: 0,
                        }),
                    ],
                }
            );
            mountView();
            await settle();

            expect(tile()).toBe('--');
            expect(query('profitability-occupancy-share', teamCell())).toBeNull();
            expect(text('profitability-occupancy-status', teamCell())).toBe('No available hours');
        });

        it('keeps the Team row through filtering and sorting', async () => {
            share();
            respond(
                [
                    ...Array.from({ length: 10 }, (_, index) =>
                        person({ member_id: `m-${index}`, name: `Person ${index}` })
                    ),
                    person({ member_id: 'm-ana', name: 'Ana Lopez' }),
                ],
                {},
                { team: [THREE_TEAM] }
            );
            mountView();
            await settle();
            const before = text('profitability-occupancy-team');

            (query('profitability-occupancy-sort-month') as HTMLElement).click();
            const input = query('profitability-occupancy-filter') as HTMLInputElement;
            input.value = 'lopez';
            input.dispatchEvent(new Event('input'));
            await settle();

            expect(rowNames()).toEqual(['Ana Lopez']);
            expect(text('profitability-occupancy-team')).toBe(before);
            expect(text('profitability-occupancy-share', teamCell())).toBe('67 % of 240 h');
        });

        it.each([
            ['2027-03-01', ['Current and coming months: assigned % of available hours.']],
            [
                '2027-05-01',
                [
                    'Current and coming months: assigned % of available hours.',
                    'Past months: logged of assigned hours.',
                ],
            ],
            ['2027-09-01', ['Past months: logged of assigned hours.']],
        ])('explains the months in view when the current one is %s', async (current, lines) => {
            share();
            respond([person()], {}, { current_month: current });
            mountView();
            await settle();

            const legend = query('profitability-occupancy-legend') as HTMLElement;
            expect(Array.from(legend.children).map((line) => clean(line.textContent))).toEqual(
                lines
            );
        });
    });
});
