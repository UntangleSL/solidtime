import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { computed, nextTick } from 'vue';
import { mount, type VueWrapper } from '@vue/test-utils';
import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query';
import axios from 'axios';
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

vi.mock('axios', () => ({
    default: { get: vi.fn() },
}));

const axiosGet = vi.mocked(axios.get);

const ORG_URL = 'https://app.example.test/profitability/organizations/org-1';
const H = 3600;

const MONTHS = ['2027-03-01', '2027-04-01', '2027-05-01', '2027-06-01', '2027-07-01', '2027-08-01'];

const labels = {
    tabs: { occupancy: 'Occupancy' },
    common: {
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
            assigned: 'Assigned hours',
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
        },
        no_working_week: 'No working week',
        row_flag: 'Over-allocated in :n months',
        over_tooltip: 'Assigned hours are above available hours.',
        sort_tooltip: 'Sort by free hours',
        filter: 'Filter people',
        filter_empty: 'No people match this filter.',
        empty_title: 'No one to show yet',
        empty_body_admin:
            'Set each person’s working week in Settings to see their available hours.',
        empty_body_pm: 'An Admin sets each person’s working week.',
        meter_valuetext: ':assigned of :available assigned, :free',
        meter_no_free: 'no free hours',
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
    assigned_seconds: number;
    logged_seconds: number | null;
};

/** Six months; the first two (March current, so February-style past is not in view) carry logs. */
function months(overrides: Partial<Cell>[] = []): Cell[] {
    return MONTHS.map((month, index) => ({
        month,
        available_seconds: 120 * H,
        assigned_seconds: 32 * H,
        logged_seconds: index === 0 ? 10 * H : null,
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
        global: { plugins: [[VueQueryPlugin, { queryClient }]] },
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

describe('OccupancyView', () => {
    beforeEach(() => {
        for (const key of Object.keys(pageProps)) delete pageProps[key];
        axiosGet.mockReset();
        window.history.replaceState(null, '', '/profitability?view=occupancy');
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

        expect(axiosGet).toHaveBeenCalledWith(`${ORG_URL}/views/occupancy`, undefined);
        expect(query('profitability-occupancy-view')).not.toBeNull();
        const values = Array.from(document.body.querySelectorAll('dd')).map((dd) =>
            clean(dd.textContent)
        );
        expect(values).toEqual(['368 h', '310 h', '84 h', '1']);
        expect(query('profitability-occupancy-kpi-over-icon')).not.toBeNull();
        expect(text('profitability-occupancy-kpi-caption')).toBe('Figures for Mar 2027.');
        expect(text('profitability-occupancy-window')).toBe('Mar – Aug 2027');
    });

    it('renders one row per person with assigned of available, a meter, free hours and logged', async () => {
        share();
        respond([person(), person({ member_id: 'm-2', name: 'Bo' })]);
        mountView();
        await settle();

        const table = document.body.querySelector('[role="table"]');
        expect(table?.getAttribute('aria-label')).toBe('Occupancy');
        expect(rowNames()).toEqual(['Ana', 'Bo']);
        const row = all('profitability-occupancy-row')[0] as HTMLElement;
        const march = cell(row, '2027-03-01');
        expect(clean(march.textContent)).toContain('32 h of 120 h');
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
});
