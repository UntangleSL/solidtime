import { describe, expect, it } from 'vitest';
import {
    cellStatus,
    freeForSort,
    overMonthCount,
    parseOccupancy,
    parseOccupancyRow,
    sortRows,
    type OccupancyRow,
} from './occupancyApi';

const H = 3600;

function month(overrides: Record<string, unknown> = {}) {
    return {
        month: '2027-03-01',
        available_seconds: 120 * H,
        assigned_seconds: 32 * H,
        logged_seconds: 10 * H,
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
                current_month: '2027-03-01',
                today: '2027-03-15',
                kpi: {
                    available_seconds: 368 * H,
                    assigned_seconds: 310 * H,
                    free_seconds: 84 * H,
                    over_count: 1,
                },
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
                            assigned_seconds: 32 * H,
                            logged_seconds: null,
                        },
                    ],
                },
            ],
            meta: {
                from: '2027-03',
                months: ['2027-03-01', '2027-04-01'],
                current_month: '2027-03-01',
                today: '2027-03-15',
                kpi: {
                    available_seconds: 368 * H,
                    assigned_seconds: 310 * H,
                    free_seconds: 84 * H,
                    over_count: 1,
                },
            },
        });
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
                        assigned_seconds: 0,
                        logged_seconds: null,
                    },
                ],
            },
        ]);
        expect(parsed?.meta).toEqual({
            from: null,
            months: [],
            current_month: null,
            today: null,
            kpi: null,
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
