import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { computed, nextTick } from 'vue';
import { mount, type VueWrapper } from '@vue/test-utils';
import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query';
import axios from 'axios';
import ProjectMonthReview from './ProjectMonthReview.vue';

const { pageProps } = vi.hoisted(() => ({
    pageProps: {} as Record<string, unknown>,
}));

vi.mock('@inertiajs/vue3', () => ({
    usePage: () => ({ props: pageProps }),
}));

vi.mock('@/utils/useUser', () => ({ getCurrentOrganizationId: () => 'org-1' }));

vi.mock('@/utils/useOrganizationQuery', () => ({
    useOrganizationQuery: () => ({
        organization: computed(() => ({ number_format: 'comma-point' })),
    }),
}));

vi.mock('axios', () => ({ default: { get: vi.fn() } }));

const axiosGet = vi.mocked(axios.get);

const REVIEW_URL =
    'https://app.example.test/profitability/organizations/org-1/projects/p-1/month-review';

const labels = {
    common: {
        load_error: 'Couldn’t load profitability figures.',
        try_again: 'Try again',
        former_member: 'Former member',
        this_month: 'This month',
    },
    assignments: {
        columns: { person: 'Person', total: 'Total' },
        rows: { assigned: 'Assigned' },
        review: {
            title: 'Month review',
            previous_month: 'Previous month',
            next_month: 'Next month',
            state: {
                provisional: 'Provisional. People can change their hours until :date.',
                review: 'In review until :date. Ask the person.',
                final: 'Final since :date.',
                none: 'This month has no closing dates.',
            },
            columns: { logged: 'Logged', deviation: 'Deviation', pace: 'Pace' },
            pace_on: 'On pace',
            pace_behind: ':n h behind',
            pace_ahead: ':n h ahead',
            over: ':n h over',
            under: ':n h under',
            match: 'As planned',
            closed_badge: 'Closed',
            moves_title: 'Moved after the close',
            moves: {
                in_from: ':h in from :project',
                out_to: ':h out to :project',
                in_other: ':h in from another project',
                out_other: ':h out to another project',
                in_none: ':h in, without a project before',
                out_none: ':h out, now without a project',
            },
            empty: 'Nobody was assigned or logged time on this project in :month.',
        },
    },
};

function share(project: Record<string, unknown> = { month_review_url: REVIEW_URL }) {
    pageProps.profitability = {
        enabled: true,
        labels,
        project,
    };
}

const H = 3600;

function person(name: string, overrides: Record<string, unknown> = {}) {
    return {
        member_id: `m-${name}`,
        name,
        is_placeholder: false,
        assigned_seconds: 40 * H,
        logged_seconds: 40 * H,
        closed: false,
        available_seconds: null,
        elapsed_seconds: null,
        ...overrides,
    };
}

// February 2027 in review, the server's current month in March.
function body(data: Record<string, unknown> = {}) {
    return {
        data: {
            data: {
                month: '2027-02-01',
                state: 'review',
                closes_on: '2027-03-07',
                review_ends_on: '2027-03-30',
                final_from: '2027-03-31',
                people: [
                    person('Ana', { logged_seconds: 32 * H }),
                    person('Ben', { assigned_seconds: null, logged_seconds: 12 * H }),
                    person('Cara', { is_placeholder: true }),
                ],
                moves: [],
                ...data,
            },
            meta: {
                default_month: '2027-02-01',
                current_month: '2027-03-01',
                today: '2027-03-10',
            },
        },
    };
}

function move(overrides: Record<string, unknown> = {}) {
    return {
        member_id: 'm-Ana',
        name: 'Ana',
        direction: 'in',
        project_name: 'Project Y',
        hidden: false,
        seconds: 20 * H,
        date: '2027-03-09',
        ...overrides,
    };
}

function currentBody(people: unknown[]) {
    return body({
        month: '2027-03-01',
        state: 'open',
        closes_on: '2027-04-07',
        review_ends_on: '2027-04-30',
        final_from: '2027-05-01',
        people,
    });
}

let wrapper: VueWrapper | null = null;

function mountReview() {
    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    wrapper = mount(ProjectMonthReview, {
        props: { projectId: 'p-1' },
        attachTo: document.body,
        global: { plugins: [[VueQueryPlugin, { queryClient }]] },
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

function cells(row: Element | null | undefined): string[] {
    return Array.from(row?.querySelectorAll('[role="cell"], [role="rowheader"]') ?? []).map(
        (cell) => text(cell)
    );
}

function table(): string[][] {
    return all('profitability-month-review-row').map(cells);
}

async function click(testid: string) {
    query(testid)!.click();
    await settle();
}

describe('ProjectMonthReview', () => {
    beforeEach(() => {
        share();
        axiosGet.mockReset();
        axiosGet.mockResolvedValue(body());
        window.history.replaceState({}, '', '/projects/p-1');
    });

    afterEach(() => {
        wrapper?.unmount();
        wrapper = null;
        document.body.innerHTML = '';
    });

    it('renders nothing and sends no request without a URL', async () => {
        share({});
        mountReview();
        await settle();

        expect(query('profitability-month-review')).toBeNull();
        expect(axiosGet).not.toHaveBeenCalled();
    });

    it('renders nothing when the endpoint answers 404, without retrying', async () => {
        axiosGet.mockRejectedValue({ isAxiosError: true, response: { status: 404 } });
        mountReview();
        await settle();

        expect(query('profitability-month-review')).toBeNull();
        expect(axiosGet).toHaveBeenCalledTimes(1);
    });

    it('shows a busy spinner while loading', async () => {
        axiosGet.mockReturnValue(new Promise(() => {}));
        mountReview();
        await settle();

        expect(query('profitability-month-review-loading')?.getAttribute('aria-busy')).toBe('true');
    });

    it('shows the load error and retries with Try again', async () => {
        axiosGet.mockRejectedValue(new Error('offline'));
        mountReview();
        // The query retries once after 300 ms before it reports the failure
        await vi.waitFor(() => expect(query('profitability-month-review-error')).not.toBeNull());
        expect(text(query('profitability-month-review-error'))).toContain(
            'Couldn’t load profitability figures.'
        );

        axiosGet.mockResolvedValue(body());
        await click('profitability-month-review-retry');

        await vi.waitFor(() => expect(all('profitability-month-review-row')).toHaveLength(3));
    });

    it('shows assigned, logged and deviation of an ended month with the total of the sums', async () => {
        mountReview();
        await settle();

        expect(text(query('profitability-month-review'))).toContain('Month review');
        expect(text(query('profitability-month-review-month'))).toBe('Feb 2027');
        expect(text(query('profitability-month-review-comparison-header'))).toBe('Deviation');
        expect(table()).toEqual([
            ['Ana', '40 h', '32 h', '8 h under'],
            ['Ben', '—', '12 h', '12 h over'],
            ['CaraFormer member', '40 h', '40 h', 'As planned'],
        ]);
        expect(cells(query('profitability-month-review-total'))).toEqual([
            'Total',
            '80 h',
            '84 h',
            '4 h over',
        ]);
    });

    it('marks only hours above the assignment in amber, with an icon', async () => {
        mountReview();
        await settle();

        const [under, over] = all('profitability-month-review-row').map((row) =>
            row.querySelector('[data-over]')
        );
        expect(under?.getAttribute('data-over')).toBe('false');
        expect(under?.querySelector('svg')).toBeNull();
        expect(under?.classList.contains('text-text-secondary')).toBe(true);
        expect(over?.getAttribute('data-over')).toBe('true');
        expect(over?.querySelector('svg')?.getAttribute('aria-hidden')).toBe('true');
        expect(over?.classList.contains('text-amber-800')).toBe(true);
    });

    it('compares the current month by pace with each person’s own working time', async () => {
        const working = { available_seconds: 160 * H, elapsed_seconds: 80 * H };
        axiosGet.mockResolvedValue(
            currentBody([
                person('Ana', { ...working, logged_seconds: 20 * H }),
                person('Ben', { ...working, logged_seconds: 10 * H }),
                person('Cara', { ...working, logged_seconds: 30 * H }),
                person('Dan', { ...working, logged_seconds: 46 * H }),
                // Half as much working time elapsed: the same 10 h are on pace
                person('Eve', {
                    available_seconds: 160 * H,
                    elapsed_seconds: 40 * H,
                    logged_seconds: 10 * H,
                }),
                // No working week: nothing to compare with
                person('Fay', { logged_seconds: 10 * H }),
            ])
        );
        mountReview();
        await settle();

        expect(text(query('profitability-month-review-comparison-header'))).toBe('Pace');
        expect(table().map((row) => row[3])).toEqual([
            'On pace',
            '10 h behind',
            '10 h ahead',
            '6 h over',
            'On pace',
            '—',
        ]);
        expect(cells(query('profitability-month-review-total'))).toEqual([
            'Total',
            '240 h',
            '126 h',
            '',
        ]);
    });

    it.each([
        ['open', 'provisional', 'Provisional. People can change their hours until 7 Mar 2027.'],
        ['review', 'review', 'In review until 30 Mar 2027. Ask the person.'],
        ['final', 'final', 'Final since 31 Mar 2027.'],
        [null, 'none', 'This month has no closing dates.'],
    ])('states a %s month with its icon and date', async (state, key, expected) => {
        axiosGet.mockResolvedValue(body({ state }));
        mountReview();
        await settle();

        const line = query('profitability-month-review-state');
        expect(line?.getAttribute('data-state')).toBe(key);
        expect(line?.querySelector('svg')?.getAttribute('aria-hidden')).toBe('true');
        expect(text(line)).toBe(expected);
    });

    it('badges a person who closed only while the month is provisional', async () => {
        const people = [person('Ana', { closed: true }), person('Ben')];
        axiosGet.mockResolvedValue(body({ state: 'open', people }));
        mountReview();
        await settle();
        expect(table().map((row) => row[0])).toEqual(['AnaClosed', 'Ben']);

        wrapper?.unmount();
        document.body.innerHTML = '';
        axiosGet.mockResolvedValue(body({ state: 'review', people }));
        mountReview();
        await settle();
        expect(query('profitability-month-review-closed')).toBeNull();
    });

    it('truncates a long name and keeps it in the title', async () => {
        const name = 'Ana Maria de las Mercedes Ruiz de la Torre y Fernandez';
        axiosGet.mockResolvedValue(body({ people: [person(name)] }));
        mountReview();
        await settle();

        const element = query('profitability-month-review-row')!.querySelector('[title]');
        expect(element?.getAttribute('title')).toBe(name);
        expect(element?.classList.contains('truncate')).toBe(true);
    });

    it('shows the state line and the empty text when nobody was assigned or logged', async () => {
        axiosGet.mockResolvedValue(body({ people: [] }));
        mountReview();
        await settle();

        expect(query('profitability-month-review-state')).not.toBeNull();
        expect(text(query('profitability-month-review-empty'))).toBe(
            'Nobody was assigned or logged time on this project in Feb 2027.'
        );
        expect(query('profitability-month-review-table')).toBeNull();
    });

    it('steps one month, writes review_month and keeps the shown month while loading', async () => {
        mountReview();
        await settle();
        expect(axiosGet).toHaveBeenLastCalledWith(REVIEW_URL, { params: undefined });

        let resolve: (value: unknown) => void = () => {};
        axiosGet.mockReturnValue(new Promise((done) => (resolve = done)));
        await click('profitability-month-review-previous');

        expect(axiosGet).toHaveBeenLastCalledWith(REVIEW_URL, { params: { month: '2027-01' } });
        expect(window.location.search).toBe('?review_month=2027-01');
        expect(all('profitability-month-review-row')).toHaveLength(3);
        expect(query('profitability-month-review-refetching')).not.toBeNull();
        expect(query('profitability-month-review-content')?.getAttribute('aria-busy')).toBe('true');

        resolve(body({ month: '2027-01-01', state: 'final' }));
        await settle();
        expect(text(query('profitability-month-review-month'))).toBe('Jan 2027');
        expect(query('profitability-month-review-refetching')).toBeNull();
    });

    it('starts at the month in the URL', async () => {
        window.history.replaceState({}, '', '/projects/p-1?review_month=2027-01');
        mountReview();
        await settle();

        expect(axiosGet).toHaveBeenCalledWith(REVIEW_URL, { params: { month: '2027-01' } });
    });

    it('offers This month on another month and stops the right arrow at the current one', async () => {
        mountReview();
        await settle();
        const next = () => query('profitability-month-review-next') as HTMLButtonElement;
        expect(next().disabled).toBe(false);

        axiosGet.mockResolvedValue(currentBody([person('Ana')]));
        await click('profitability-month-review-this-month');

        expect(axiosGet).toHaveBeenLastCalledWith(REVIEW_URL, { params: { month: '2027-03' } });
        expect(window.location.search).toBe('?review_month=2027-03');
        expect(next().disabled).toBe(true);
        expect(query('profitability-month-review-this-month')).toBeNull();
    });

    it('lists moved hours with person, direction, other project and day, in the server order', async () => {
        axiosGet.mockResolvedValue(
            body({
                moves: [
                    move(),
                    move({ direction: 'out', seconds: 8 * H, date: '2027-03-08' }),
                    move({ project_name: null, hidden: true }),
                    move({ direction: 'out', project_name: null, hidden: true }),
                    move({ project_name: null }),
                    move({ direction: 'out', project_name: null }),
                ],
            })
        );
        mountReview();
        await settle();

        expect(text(query('profitability-month-review-moves')?.querySelector('h3'))).toBe(
            'Moved after the close'
        );
        const lines = all('profitability-month-review-move').map((line) =>
            Array.from(line.children).map((part) => text(part))
        );
        expect(lines).toEqual([
            ['Ana', '20 h in from Project Y', '9 Mar 2027'],
            ['Ana', '8 h out to Project Y', '8 Mar 2027'],
            ['Ana', '20 h in from another project', '9 Mar 2027'],
            ['Ana', '20 h out to another project', '9 Mar 2027'],
            ['Ana', '20 h in, without a project before', '9 Mar 2027'],
            ['Ana', '20 h out, now without a project', '9 Mar 2027'],
        ]);
    });

    it('has no moves block without moves', async () => {
        mountReview();
        await settle();

        expect(query('profitability-month-review-moves')).toBeNull();
    });

    it('shows the moves of a month in which nobody is left on the project', async () => {
        axiosGet.mockResolvedValue(body({ people: [], moves: [move({ direction: 'out' })] }));
        mountReview();
        await settle();

        expect(query('profitability-month-review-empty')).not.toBeNull();
        expect(all('profitability-month-review-move')).toHaveLength(1);
    });

    it('truncates the person and project of a move and keeps them in the title', async () => {
        const project = 'Website relaunch and yearly support retainer for the whole group';
        axiosGet.mockResolvedValue(body({ moves: [move({ project_name: project })] }));
        mountReview();
        await settle();

        const [name, line] = Array.from(query('profitability-month-review-move')!.children);
        expect(name?.getAttribute('title')).toBe('Ana');
        expect(name?.classList.contains('truncate')).toBe(true);
        expect(line?.getAttribute('title')).toBe(`20 h in from ${project}`);
        expect(line?.classList.contains('truncate')).toBe(true);
    });

    it('offers no control to change or question hours', async () => {
        axiosGet.mockResolvedValue(body({ moves: [move()] }));
        mountReview();
        await settle();

        expect(
            query('profitability-month-review-content')!.querySelector('button, input')
        ).toBeNull();
    });
});
