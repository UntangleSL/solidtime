import { beforeEach, describe, expect, it, vi } from 'vitest';
import axios from 'axios';
import {
    closeMonth,
    fetchMonthDetail,
    fetchMonthEntries,
    fetchMyMonths,
    formatDeadline,
    monthDetailQueryKey,
    monthEntriesQueryKey,
    moveHours,
    myMonthsQueryKey,
    parseMonthDetail,
    parseMonthEntries,
    parseMonthRow,
    parseMyMonths,
    reopenMonth,
    showsHours,
} from './closingApi';

vi.mock('@inertiajs/vue3', () => ({ usePage: () => ({ props: {} }) }));
vi.mock('@/utils/useUser', () => ({ getCurrentOrganizationId: () => 'org-1' }));
vi.mock('axios', () => ({
    default: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() },
}));

const H = 3600;
const URL = 'https://app.example.test/profitability/organizations/org-1/me/months';

function row(overrides: Record<string, unknown> = {}) {
    return {
        month: '2027-01-01',
        state: 'open',
        closes_on: '2027-02-07',
        review_ends_on: '2027-03-02',
        available_seconds: 160 * H,
        no_minimum: false,
        logged_seconds: 152 * H,
        missing_seconds: 8 * H,
        ...overrides,
    };
}

beforeEach(() => vi.clearAllMocks());

describe('parseMonthRow', () => {
    it('reads a month row', () => {
        expect(parseMonthRow(row())).toEqual(row());
    });

    it('reads a month without minimum hours, and a missing flag as false', () => {
        const free = row({ available_seconds: null, missing_seconds: null, no_minimum: true });
        expect(parseMonthRow(free)).toEqual(free);
        expect(parseMonthRow(row({ no_minimum: undefined }))?.no_minimum).toBe(false);
    });

    it('keeps unknown figures null instead of 0', () => {
        const parsed = parseMonthRow(row({ available_seconds: null, missing_seconds: undefined }));
        expect(parsed?.available_seconds).toBeNull();
        expect(parsed?.missing_seconds).toBeNull();
    });

    it('rejects a malformed row', () => {
        expect(parseMonthRow(null)).toBeNull();
        expect(parseMonthRow(row({ month: 'January' }))).toBeNull();
        expect(parseMonthRow(row({ state: 'locked' }))).toBeNull();
        expect(parseMonthRow(row({ closes_on: null }))).toBeNull();
        expect(parseMonthRow(row({ review_ends_on: '' }))).toBeNull();
        expect(parseMonthRow(row({ logged_seconds: '12' }))).toBeNull();
    });
});

describe('parseMyMonths', () => {
    it('keeps the server order, drops malformed and final rows and reads the meta', () => {
        const parsed = parseMyMonths({
            data: {
                ended: [
                    row(),
                    row({ month: 'x' }),
                    row({ month: '2026-12-01', state: 'review' }),
                    row({ month: '2026-11-01', state: 'final' }),
                ],
                current: row({ month: '2027-02-01' }),
            },
            meta: { current_month: '2027-02-01', today: '2027-02-03', locks_apply: false },
        });
        expect(parsed?.ended.map((month) => month.month)).toEqual(['2027-01-01', '2026-12-01']);
        expect(parsed?.current?.month).toBe('2027-02-01');
        expect(parsed?.meta).toEqual({
            current_month: '2027-02-01',
            today: '2027-02-03',
            locks_apply: false,
        });
    });

    it('has no current month when the server sends null, and locks apply unless it says no', () => {
        const parsed = parseMyMonths({ data: { ended: [], current: null } });
        expect(parsed).toEqual({
            ended: [],
            current: null,
            meta: { current_month: null, today: null, locks_apply: true },
        });
    });

    it('is null without a list', () => {
        expect(parseMyMonths({ data: {} })).toBeNull();
        expect(parseMyMonths('<html>')).toBeNull();
    });
});

describe('parseMonthDetail', () => {
    it('reads entries without a project, days left, the timer and whether locks apply', () => {
        const parsed = parseMonthDetail({
            data: {
                ...row(),
                without_project: {
                    seconds: 2 * H,
                    entries: [
                        { id: 'e-1', date: '2027-01-11', description: 'Call', seconds: 2 * H },
                        { id: 'e-2', date: '2027-01-12', seconds: 0 },
                        { date: '2027-01-13' },
                    ],
                },
                working_days_left: 3,
                timer_running: true,
            },
            meta: { locks_apply: false },
        });
        expect(parsed?.without_project).toEqual({
            seconds: 2 * H,
            entries: [
                { id: 'e-1', date: '2027-01-11', description: 'Call', seconds: 2 * H },
                { id: 'e-2', date: '2027-01-12', description: '', seconds: 0 },
            ],
        });
        expect(parsed?.working_days_left).toBe(3);
        expect(parsed?.timer_running).toBe(true);
        expect(parsed?.locks_apply).toBe(false);
    });

    it('is null for a malformed month', () => {
        expect(parseMonthDetail({ data: { month: '2027-01-01' } })).toBeNull();
    });
});

describe('requests', () => {
    it('addresses a month as YYYY-MM under the months URL', async () => {
        vi.mocked(axios.get).mockResolvedValue({ data: { data: row(), meta: {} } });
        await fetchMonthDetail(URL, '2027-01-01');
        await closeMonth(URL, '2027-01-01');
        await reopenMonth(URL, '2027-01-01');
        expect(axios.get).toHaveBeenCalledWith(`${URL}/2027-01`);
        expect(axios.post).toHaveBeenCalledWith(`${URL}/2027-01/close`);
        expect(axios.delete).toHaveBeenCalledWith(`${URL}/2027-01/close`);
    });

    it('throws on a malformed payload and without a URL', async () => {
        vi.mocked(axios.get).mockResolvedValue({ data: {} });
        await expect(fetchMyMonths(URL)).rejects.toThrow('Malformed');
        await expect(fetchMonthDetail(URL, '2027-01-01')).rejects.toThrow('Malformed');
        await expect(closeMonth(null, '2027-01-01')).rejects.toThrow('No months URL');
        expect(axios.post).not.toHaveBeenCalled();
    });

    it('keys the queries under the organization’s profitability key', () => {
        expect(myMonthsQueryKey('org-1')).toEqual(['profitability', 'org-1', 'my-months']);
        expect(monthDetailQueryKey('org-1', '2027-01-01')).toEqual([
            'profitability',
            'org-1',
            'my-months',
            '2027-01-01',
        ]);
    });
});

describe('formats', () => {
    it('counts a figure the hours format shows as 0 as nothing', () => {
        expect(showsHours(null)).toBe(false);
        expect(showsHours(0)).toBe(false);
        expect(showsHours(179)).toBe(false);
        expect(showsHours(180)).toBe(true);
    });

    it('writes a deadline as D MMM YYYY', () => {
        expect(formatDeadline('2027-02-07')).toBe('7 Feb 2027');
    });
});

describe('move hours', () => {
    function entries(overrides: Record<string, unknown> = {}) {
        return {
            data: {
                month: '2027-01-01',
                state: 'review',
                review_ends_on: '2027-03-02',
                recorded_seconds: 11 * H,
                available_seconds: null,
                logged_seconds: 8 * H,
                entries: [
                    {
                        id: 'e-1',
                        date: '2027-01-11',
                        description: 'Workshop',
                        project: { id: 'p-x', name: 'Project X', color: '#ef5350' },
                        seconds: 8 * H,
                    },
                    {
                        id: 'e-2',
                        date: '2027-01-12',
                        description: '',
                        project: null,
                        seconds: 3 * H,
                    },
                ],
                targets: [
                    {
                        id: 'p-y',
                        name: 'Project Y',
                        color: '#42a5f5',
                        tasks: [{ id: 't-1', name: 'Design' }],
                    },
                ],
                ...overrides,
            },
            meta: { today: '2027-02-10' },
        };
    }

    it('reads entries, with and without a project, and the targets with their tasks', () => {
        const { month, ...rest } = entries().data;
        expect(parseMonthEntries(entries())).toEqual({ month, ...rest });
    });

    it('drops malformed rows and rejects a malformed month', () => {
        const parsed = parseMonthEntries(
            entries({ entries: [{ id: 'e-1' }], targets: [{ id: 'p-y' }] })
        );
        expect(parsed?.entries).toEqual([]);
        expect(parsed?.targets).toEqual([]);
        expect(parseMonthEntries(null)).toBeNull();
        expect(parseMonthEntries(entries({ recorded_seconds: null }))).toBeNull();
        expect(parseMonthEntries(entries({ entries: undefined }))).toBeNull();
        expect(parseMonthEntries(entries({ review_ends_on: '' }))).toBeNull();
    });

    it('reads the entries and posts a move on the month’s URLs', async () => {
        vi.mocked(axios.get).mockResolvedValue({ data: entries() });
        vi.mocked(axios.post).mockResolvedValue({ status: 204 });
        await fetchMonthEntries(URL, '2027-01-01');
        await moveHours(URL, '2027-01-01', { entry_ids: ['e-1'], project_id: 'p-y' });
        expect(axios.get).toHaveBeenCalledWith(`${URL}/2027-01/entries`);
        expect(axios.post).toHaveBeenCalledWith(`${URL}/2027-01/move`, {
            entry_ids: ['e-1'],
            project_id: 'p-y',
        });
    });

    it('throws on a malformed payload and without a URL', async () => {
        vi.mocked(axios.get).mockResolvedValue({ data: {} });
        await expect(fetchMonthEntries(URL, '2027-01-01')).rejects.toThrow('Malformed');
        await expect(
            moveHours(null, '2027-01-01', { entry_ids: ['e-1'], project_id: 'p-y' })
        ).rejects.toThrow('No months URL');
        expect(axios.post).not.toHaveBeenCalled();
    });

    it('keys the entries under the organization’s profitability key', () => {
        expect(monthEntriesQueryKey('org-1', '2027-01-01')).toEqual([
            'profitability',
            'org-1',
            'month-entries',
            '2027-01-01',
        ]);
    });
});
