import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import axios from 'axios';
import {
    assignedShare,
    cellStatus,
    DEFAULT_OCCUPANCY_WINDOW_LENGTH,
    fetchOccupancy,
    freeForSort,
    OCCUPANCY_WINDOW_LENGTHS,
    OCCUPANCY_WINDOW_STORAGE_KEY,
    occupancyParams,
    overMonthCount,
    parseOccupancy,
    parseOccupancyRow,
    parseWindowLength,
    pastDeviation,
    readStoredWindowLength,
    sortRows,
    storeWindowLength,
    type OccupancyRow,
} from './occupancyApi';

vi.mock('axios', () => ({
    default: { get: vi.fn() },
}));

const axiosGet = vi.mocked(axios.get);

const H = 3600;

describe('window length', () => {
    beforeEach(() => {
        window.localStorage.clear();
    });

    afterEach(() => {
        vi.restoreAllMocks();
    });

    it('offers 1, 3, 6 and 12 months with 3 by default', () => {
        expect(OCCUPANCY_WINDOW_LENGTHS).toEqual([1, 3, 6, 12]);
        expect(DEFAULT_OCCUPANCY_WINDOW_LENGTH).toBe(3);
        expect(OCCUPANCY_WINDOW_STORAGE_KEY).toBe('profitability.occupancy.months');
    });

    it('parses only 1, 3, 6 and 12, as numbers or decimal text', () => {
        expect(parseWindowLength('1')).toBe(1);
        expect(parseWindowLength('12')).toBe(12);
        expect(parseWindowLength(6)).toBe(6);
        for (const value of ['5', '0', '24', '06', '6.5', ' 6', 'six', '', null, undefined, 6.5]) {
            expect(parseWindowLength(value)).toBeNull();
        }
    });

    it('stores and reads the length, null for anything else or a blocked storage', () => {
        expect(readStoredWindowLength()).toBeNull();
        storeWindowLength(12);
        expect(window.localStorage.getItem('profitability.occupancy.months')).toBe('12');
        expect(readStoredWindowLength()).toBe(12);
        window.localStorage.setItem('profitability.occupancy.months', '7');
        expect(readStoredWindowLength()).toBeNull();

        vi.spyOn(Storage.prototype, 'getItem').mockImplementation(() => {
            throw new Error('blocked');
        });
        vi.spyOn(Storage.prototype, 'setItem').mockImplementation(() => {
            throw new Error('full');
        });
        expect(readStoredWindowLength()).toBeNull();
        expect(() => storeWindowLength(6)).not.toThrow();
    });
});

describe('fetchOccupancy', () => {
    const ORG_URL = 'https://app.example.test/profitability/organizations/org-1';

    beforeEach(() => {
        axiosGet.mockReset();
        axiosGet.mockResolvedValue({ data: { data: [], meta: {} } });
    });

    it('always sends months, and from only when set', async () => {
        expect(occupancyParams(null, 3)).toEqual({ months: 3 });
        expect(occupancyParams('2027-03', 12)).toEqual({ from: '2027-03', months: 12 });

        await fetchOccupancy(ORG_URL, null);
        expect(axiosGet).toHaveBeenLastCalledWith(`${ORG_URL}/views/occupancy`, {
            params: { months: 3 },
        });
        await fetchOccupancy(ORG_URL, '2027-03', 6);
        expect(axiosGet).toHaveBeenLastCalledWith(`${ORG_URL}/views/occupancy`, {
            params: { from: '2027-03', months: 6 },
        });
    });

    it('rejects a malformed body', async () => {
        axiosGet.mockResolvedValue({ data: { data: 'nope' } });
        await expect(fetchOccupancy(ORG_URL, null, 1)).rejects.toThrow('Malformed occupancy view');
    });
});

function month(overrides: Record<string, unknown> = {}) {
    return {
        month: '2027-03-01',
        available_seconds: 120 * H,
        no_minimum: false,
        assigned_seconds: 32 * H,
        logged_seconds: 10 * H,
        missing_seconds: null,
        ...overrides,
    };
}

function teamMonth(overrides: Record<string, unknown> = {}) {
    return {
        month: '2027-03-01',
        available_seconds: 240 * H,
        assigned_seconds: 160 * H,
        free_seconds: 80 * H,
        missing_seconds: 8 * H,
        total_assigned_seconds: 170 * H,
        total_logged_seconds: 152 * H,
        ...overrides,
    };
}

describe('parseOccupancy', () => {
    it('parses the 09-10 payload', () => {
        const parsed = parseOccupancy({
            data: [
                {
                    member_id: 'm-1',
                    name: 'Ana',
                    is_placeholder: false,
                    months: [month(), month({ month: '2027-04-01', logged_seconds: null })],
                },
            ],
            meta: {
                from: '2027-03',
                months: ['2027-03-01', '2027-04-01'],
                window_months: 3,
                current_month: '2027-03-01',
                today: '2027-03-15',
                kpi: {
                    available_seconds: 368 * H,
                    assigned_seconds: 310 * H,
                    free_seconds: 84 * H,
                    over_count: 1,
                },
                month_states: { '2027-02-01': 'review', '2027-03-01': 'open' },
                team: [teamMonth()],
            },
        });
        expect(parsed).toEqual({
            data: [
                {
                    member_id: 'm-1',
                    name: 'Ana',
                    is_placeholder: false,
                    months: [
                        month(),
                        {
                            month: '2027-04-01',
                            available_seconds: 120 * H,
                            no_minimum: false,
                            assigned_seconds: 32 * H,
                            logged_seconds: null,
                            missing_seconds: null,
                        },
                    ],
                },
            ],
            meta: {
                from: '2027-03',
                months: ['2027-03-01', '2027-04-01'],
                window_months: 3,
                current_month: '2027-03-01',
                today: '2027-03-15',
                kpi: {
                    available_seconds: 368 * H,
                    assigned_seconds: 310 * H,
                    free_seconds: 84 * H,
                    over_count: 1,
                },
                month_states: { '2027-02-01': 'review', '2027-03-01': 'open' },
                team: [teamMonth()],
            },
        });
    });

    it('keeps missing hours and reads an unknown month state as none', () => {
        const parsed = parseOccupancy({
            data: [{ member_id: 'm-1', name: 'Ana', months: [month({ missing_seconds: 8 * H })] }],
            meta: {
                month_states: { '2027-01-01': null, '2027-02-01': 'final', '2027-03-01': 'closed' },
                team: [teamMonth({ missing_seconds: 'x', total_logged_seconds: null }), 'nope', {}],
            },
        });
        expect(parsed?.data[0]?.months[0]?.missing_seconds).toBe(8 * H);
        expect(parsed?.meta.month_states).toEqual({
            '2027-01-01': null,
            '2027-02-01': 'final',
            '2027-03-01': null,
        });
        expect(parsed?.meta.team).toEqual([
            teamMonth({ missing_seconds: null, total_logged_seconds: null }),
        ]);
    });

    it('reads a month without minimum hours', () => {
        const free = month({ available_seconds: null, no_minimum: true });
        const parsed = parseOccupancy({
            data: [{ member_id: 'm-1', name: 'Ana', months: [free] }],
        });
        expect(parsed?.data[0]?.months).toEqual([free]);
    });

    it('returns null when data is not a list', () => {
        expect(parseOccupancy(null)).toBeNull();
        expect(parseOccupancy({ data: {} })).toBeNull();
        expect(parseOccupancy('nope')).toBeNull();
    });

    it('drops malformed rows and months, keeps unknown figures null and missing meta empty', () => {
        const parsed = parseOccupancy({
            data: [
                { name: 'No id' },
                {
                    member_id: 'm-2',
                    name: 'Bo',
                    is_placeholder: 'yes',
                    months: [
                        { month: 'March', available_seconds: 1 },
                        {
                            month: '2027-03-01',
                            available_seconds: 'x',
                            assigned_seconds: null,
                            logged_seconds: Number.NaN,
                        },
                    ],
                },
            ],
        });
        expect(parsed?.data).toEqual([
            {
                member_id: 'm-2',
                name: 'Bo',
                is_placeholder: false,
                months: [
                    {
                        month: '2027-03-01',
                        available_seconds: null,
                        no_minimum: false,
                        assigned_seconds: 0,
                        logged_seconds: null,
                        missing_seconds: null,
                    },
                ],
            },
        ]);
        expect(parsed?.meta).toEqual({
            from: null,
            months: [],
            window_months: null,
            current_month: null,
            today: null,
            kpi: null,
            month_states: {},
            team: [],
        });
    });

    it('a row without months gets an empty list', () => {
        expect(parseOccupancyRow({ member_id: 'm-1', name: 'Ana' })?.months).toEqual([]);
    });
});

describe('cellStatus', () => {
    it('no working week when available is null, whatever is assigned', () => {
        expect(cellStatus(null, 0)).toEqual({ kind: 'no_week', seconds: 0 });
        expect(cellStatus(null, 40 * H)).toEqual({ kind: 'no_week', seconds: 0 });
    });

    it('none when nothing is available and nothing is assigned', () => {
        expect(cellStatus(0, 0)).toEqual({ kind: 'none', seconds: 0 });
    });

    it('free with the free seconds', () => {
        expect(cellStatus(120 * H, 32 * H)).toEqual({ kind: 'free', seconds: 88 * H });
    });

    it('full when assigned equals available exactly', () => {
        expect(cellStatus(120 * H, 120 * H)).toEqual({ kind: 'full', seconds: 0 });
    });

    it('over with the seconds over, compared on exact seconds', () => {
        expect(cellStatus(120 * H, 126 * H)).toEqual({ kind: 'over', seconds: 6 * H });
        expect(cellStatus(120 * H, 120 * H + 1)).toEqual({ kind: 'over', seconds: 1 });
        expect(cellStatus(0, 8 * H)).toEqual({ kind: 'over', seconds: 8 * H });
    });
});

describe('assignedShare', () => {
    it('is assigned over available, over 1 when over-allocated', () => {
        expect(assignedShare(240 * H, 160 * H)).toBeCloseTo(2 / 3);
        expect(assignedShare(120 * H, 126 * H)).toBeCloseTo(1.05);
        expect(assignedShare(120 * H, 0)).toBe(0);
    });

    it('is unknown without available hours', () => {
        expect(assignedShare(0, 0)).toBeNull();
        expect(assignedShare(0, 20 * H)).toBeNull();
        expect(assignedShare(null, 20 * H)).toBeNull();
    });
});

describe('cellStatus without minimum hours', () => {
    it('has no limit: never over, full, none or a missing working week', () => {
        const none = { kind: 'no_minimum', seconds: 0 };
        expect(cellStatus(null, 0, true)).toEqual(none);
        expect(cellStatus(null, 60 * H, true)).toEqual(none);
        expect(cellStatus(80 * H, 80 * H, true)).toEqual(none);
        expect(cellStatus(80 * H, 200 * H, true)).toEqual(none);
        expect(cellStatus(0, 0, true)).toEqual(none);
    });

    it('keeps the free hours of the ordinary days of a mixed month', () => {
        expect(cellStatus(80 * H, 20 * H, true)).toEqual({ kind: 'free', seconds: 60 * H });
    });
});

describe('overMonthCount and freeForSort', () => {
    const row: OccupancyRow = {
        member_id: 'm-1',
        name: 'Ana',
        is_placeholder: false,
        months: [
            month({ assigned_seconds: 130 * H }),
            month({ month: '2027-04-01', assigned_seconds: 120 * H }),
            month({ month: '2027-05-01', assigned_seconds: 200 * H }),
            month({ month: '2027-06-01', available_seconds: null, assigned_seconds: 200 * H }),
        ],
    };

    it('counts only the months over capacity', () => {
        expect(overMonthCount(row)).toBe(2);
        expect(overMonthCount({ ...row, months: [] })).toBe(0);
    });

    it('never counts a month with days without minimum hours', () => {
        const months = row.months.map((cell) => ({ ...cell, no_minimum: true }));
        expect(overMonthCount({ ...row, months })).toBe(0);
    });

    it('counts only the current and coming months once the current one is known', () => {
        expect(overMonthCount(row, '2027-03-01')).toBe(2);
        expect(overMonthCount(row, '2027-04-01')).toBe(1);
        expect(overMonthCount(row, '2027-06-01')).toBe(0);
    });

    it('free hours for sorting: negative when over, null without a working week or month', () => {
        expect(freeForSort(month())).toBe(88 * H);
        expect(freeForSort(row.months[0])).toBe(-10 * H);
        expect(freeForSort(row.months[3])).toBeNull();
        expect(freeForSort(undefined)).toBeNull();
    });
});

describe('sortRows', () => {
    function person(id: string, name: string, available: number | null, assigned: number) {
        return {
            member_id: id,
            name,
            is_placeholder: false,
            months: [
                month({ available_seconds: available, assigned_seconds: assigned }),
                month({ month: '2027-04-01', available_seconds: 100 * H, assigned_seconds: 0 }),
            ],
        } satisfies OccupancyRow;
    }

    // Server order is not trusted (PostgreSQL orders uuids, not insertion)
    const rows: OccupancyRow[] = [
        person('m-3', 'carla', 120 * H, 20 * H),
        person('m-1', 'Bo', null, 0),
        person('m-2', 'Ana', 120 * H, 130 * H),
        person('m-4', 'Dan', 120 * H, 20 * H),
        person('m-5', 'Eve', 120 * H, 120 * H),
    ];

    it('by name, case-insensitive, by default', () => {
        expect(sortRows(rows, { by: 'name' }).map((row) => row.name)).toEqual([
            'Ana',
            'Bo',
            'carla',
            'Dan',
            'Eve',
        ]);
    });

    it('by a month: most free first, over after full, no working week last, ties by name', () => {
        expect(sortRows(rows, { by: 'month', month: '2027-03-01' }).map((row) => row.name)).toEqual(
            ['carla', 'Dan', 'Eve', 'Ana', 'Bo']
        );
    });

    it('accepts a YYYY-MM month key and leaves the input untouched', () => {
        const before = rows.map((row) => row.member_id);
        expect(sortRows(rows, { by: 'month', month: '2027-03' })[0]?.name).toBe('carla');
        expect(rows.map((row) => row.member_id)).toEqual(before);
    });

    it('same name sorts by member id', () => {
        const twins = [person('m-b', 'Ana', 1, 0), person('m-a', 'Ana', 1, 0)];
        expect(sortRows(twins, { by: 'name' }).map((row) => row.member_id)).toEqual(['m-a', 'm-b']);
    });
});

describe('past months', () => {
    function person(name: string, assigned: number, logged: number | null) {
        return {
            member_id: name,
            name,
            is_placeholder: false,
            months: [month({ assigned_seconds: assigned, logged_seconds: logged })],
        } satisfies OccupancyRow;
    }

    it('compares logged with assigned, nothing logged counting as 0', () => {
        expect(pastDeviation(month({ assigned_seconds: 40 * H, logged_seconds: 52 * H }))).toEqual({
            kind: 'over',
            seconds: 12 * H,
        });
        expect(pastDeviation(month({ assigned_seconds: 40 * H, logged_seconds: null }))).toEqual({
            kind: 'under',
            seconds: 40 * H,
        });
        expect(pastDeviation(month({ assigned_seconds: 40 * H, logged_seconds: 40 * H }))).toEqual({
            kind: 'match',
            seconds: 0,
        });
    });

    it('sorts a past month by deviation, highest above plan first, ties by name', () => {
        const rows = [
            person('Dan', 100 * H, 80 * H),
            person('Carla', 100 * H, 100 * H + 60),
            person('Bo', 100 * H, 130 * H),
            person('Eve', 0, 10 * H),
            person('Ana', 100 * H, 100 * H),
            { member_id: 'Zoe', name: 'Zoe', is_placeholder: false, months: [] },
        ];
        // Carla's one minute shows as "As planned", so she ties with Ana
        expect(
            sortRows(rows, { by: 'month', month: '2027-03-01' }, '2027-04-01').map(
                (row) => row.name
            )
        ).toEqual(['Bo', 'Eve', 'Ana', 'Carla', 'Dan', 'Zoe']);
        // The same month, still the current one, sorts by free hours
        expect(sortRows(rows, { by: 'month', month: '2027-03-01' }, '2027-03-01')[0]?.name).toBe(
            'Eve'
        );
    });
});
