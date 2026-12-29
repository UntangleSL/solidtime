import { afterEach, describe, expect, it, vi } from 'vitest';
import { mount, type VueWrapper } from '@vue/test-utils';
import type { MonthRow, MonthState } from './closingApi';
import MyMonthLine from './MyMonthLine.vue';

const { pageProps } = vi.hoisted(() => ({ pageProps: {} as Record<string, unknown> }));

vi.mock('@inertiajs/vue3', () => ({ usePage: () => ({ props: pageProps }) }));
vi.mock('@/utils/useUser', () => ({ getCurrentOrganizationId: () => 'org-1' }));

pageProps.workPlanning = {
    enabled: true,
    labels: {
        my_assignments: {
            month: {
                open_ended: 'Close it by :date. After that it closes by itself.',
                open_current: 'Closes by itself on :date.',
                closed: 'Closed by you. You can reopen it until :date.',
                closed_current:
                    'Closed by you: no new time until you reopen it, by :date at the latest.',
                review: 'Closed. You can move hours between projects until :date.',
                closed_exempt: 'Closed by you. As an Owner or Admin you can still change its time.',
                review_exempt:
                    'In review until :date. As an Owner or Admin you can still change its time.',
                missing: 'Missing hours: :h',
                close: 'Close month',
                close_early: 'Close month early',
                reopen: 'Reopen month',
                move: 'Move hours',
                close_aria: 'Close month: :month',
                close_early_aria: 'Close month early: :month',
                reopen_aria: 'Reopen month: :month',
                move_aria: 'Move hours: :month',
            },
        },
    },
};

const H = 3600;

function row(state: MonthState, overrides: Partial<MonthRow> = {}): MonthRow {
    return {
        month: '2027-01-01',
        state,
        closes_on: '2027-02-07',
        review_ends_on: '2027-03-02',
        available_seconds: 160 * H,
        no_minimum: false,
        logged_seconds: 152 * H,
        missing_seconds: 8 * H,
        ...overrides,
    };
}

let wrapper: VueWrapper | null = null;

function mountLine(props: {
    row: MonthRow | null;
    month?: string;
    current?: boolean;
    locksApply?: boolean;
    loading?: boolean;
    disabled?: boolean;
    progress?: string | null;
    movable?: boolean;
}) {
    const mounted = mount(MyMonthLine, {
        props: { locksApply: true, numberFormat: 'comma-point', ...props },
    });
    wrapper = mounted;
    return mounted;
}

function sentence(): string {
    const line = wrapper!.find('[data-testid="profitability-my-month-text"]').text();
    const state = wrapper!.find('[data-testid="profitability-my-month-state"]');
    return state.exists() ? `${line} | ${state.text()}` : line;
}

function missing() {
    return wrapper!.find('[data-testid="profitability-my-month-missing"]');
}

function buttons() {
    return wrapper!.findAll('button');
}

afterEach(() => {
    wrapper?.unmount();
    wrapper = null;
});

describe('MyMonthLine', () => {
    it('offers the primary Close month on an ended open month, with amber missing hours', async () => {
        const line = mountLine({ row: row('open') });
        expect(sentence()).toBe('Jan 2027 Close it by 7 Feb 2027. After that it closes by itself.');
        expect(missing().text()).toBe('Missing hours: 8 h');
        expect(missing().classes()).toContain('text-amber-800');
        expect(missing().find('svg').exists()).toBe(true);
        expect(buttons()).toHaveLength(1);
        const button = buttons()[0]!;
        expect(button.text()).toBe('Close month');
        expect(button.attributes('aria-label')).toBe('Close month: Jan 2027');
        expect(button.attributes('type')).toBe('button');
        expect(button.classes()).toContain('bg-button-primary-background');
        await button.trigger('click');
        expect(line.emitted('close')).toEqual([['2027-01-01']]);
        const root = line.find('[data-testid="profitability-my-month"]');
        expect(root.attributes('data-month')).toBe('2027-01-01');
        expect(root.attributes('data-state')).toBe('open');
    });

    it('offers a secondary Reopen month on a closed month, with neutral missing hours', async () => {
        const line = mountLine({ row: row('closed') });
        expect(sentence()).toBe('Jan 2027 Closed by you. You can reopen it until 7 Feb 2027.');
        expect(missing().classes()).not.toContain('text-amber-800');
        expect(missing().find('svg').exists()).toBe(false);
        const button = buttons()[0]!;
        expect(button.text()).toBe('Reopen month');
        expect(button.attributes('aria-label')).toBe('Reopen month: Jan 2027');
        expect(button.classes()).not.toContain('bg-button-primary-background');
        await button.trigger('click');
        expect(line.emitted('reopen')).toEqual([['2027-01-01']]);
    });

    it('has Move hours as the only button of a month in review, with neutral missing hours', async () => {
        const line = mountLine({ row: row('review'), movable: true });
        expect(sentence()).toBe(
            'Jan 2027 Closed. You can move hours between projects until 2 Mar 2027.'
        );
        expect(missing().classes()).not.toContain('text-amber-800');
        expect(buttons()).toHaveLength(1);
        expect(buttons()[0]!.text()).toBe('Move hours');
        expect(buttons()[0]!.attributes('aria-label')).toBe('Move hours: Jan 2027');
        await buttons()[0]!.trigger('click');
        expect(line.emitted('move')).toEqual([['2027-01-01']]);
    });

    it('shows a month in review as text only while nothing can move its hours', () => {
        mountLine({ row: row('review') });
        expect(buttons()).toHaveLength(0);
    });

    it('tells Owner and Admin that they can still change the time, with the same buttons', () => {
        mountLine({ row: row('closed'), locksApply: false });
        expect(sentence()).toBe(
            'Jan 2027 Closed by you. As an Owner or Admin you can still change its time.'
        );
        expect(buttons()[0]!.text()).toBe('Reopen month');
        wrapper!.unmount();
        mountLine({ row: row('review'), locksApply: false, movable: true });
        expect(sentence()).toBe(
            'Jan 2027 In review until 2 Mar 2027. As an Owner or Admin you can still change its time.'
        );
        expect(buttons()[0]!.text()).toBe('Move hours');
    });

    it('shows progress, deadline and Close month early on the current month, never missing hours', async () => {
        const line = mountLine({
            row: row('open', { month: '2027-02-01', closes_on: '2027-03-07' }),
            current: true,
            progress: 'Working days completed: 8 of 20',
        });
        expect(sentence()).toBe(
            'Feb 2027 · Working days completed: 8 of 20 | Closes by itself on 7 Mar 2027.'
        );
        expect(missing().exists()).toBe(false);
        const button = buttons()[0]!;
        expect(button.text()).toBe('Close month early');
        expect(button.attributes('aria-label')).toBe('Close month early: Feb 2027');
        expect(button.classes()).not.toContain('bg-button-primary-background');
        await button.trigger('click');
        expect(line.emitted('close')).toEqual([['2027-02-01']]);
    });

    it('says a closed current month takes no new time until it is reopened', () => {
        mountLine({ row: row('closed', { closes_on: '2027-03-07' }), current: true });
        expect(sentence()).toBe(
            'Jan 2027 | Closed by you: no new time until you reopen it, by 7 Mar 2027 at the latest.'
        );
        expect(missing().exists()).toBe(false);
        expect(buttons()[0]!.text()).toBe('Reopen month');
    });

    it('shows only month and progress when no lock applies', () => {
        mountLine({
            row: null,
            month: '2027-02-01',
            current: true,
            progress: 'Working days completed: 8 of 20',
        });
        expect(sentence()).toBe('Feb 2027 · Working days completed: 8 of 20');
        expect(buttons()).toHaveLength(0);
    });

    it('omits missing hours that are unknown or shown as 0', () => {
        mountLine({ row: row('open', { missing_seconds: null }) });
        expect(missing().exists()).toBe(false);
        wrapper!.unmount();
        mountLine({ row: row('open', { missing_seconds: 100 }) });
        expect(missing().exists()).toBe(false);
    });

    it('disables the button while its own or another month’s action runs', () => {
        mountLine({ row: row('closed'), loading: true });
        expect(buttons()[0]!.attributes('disabled')).toBeDefined();
        expect(buttons()[0]!.find('svg.animate-spin').exists()).toBe(true);
        wrapper!.unmount();
        mountLine({ row: row('open'), disabled: true });
        expect(buttons()[0]!.attributes('disabled')).toBeDefined();
        expect(buttons()[0]!.find('svg.animate-spin').exists()).toBe(false);
    });
});
