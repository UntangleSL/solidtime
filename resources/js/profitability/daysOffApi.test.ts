import { beforeEach, describe, expect, it, vi } from 'vitest';
import axios from 'axios';
import {
    addDaysOff,
    addOverride,
    daysOffQueryKey,
    fetchDaysOff,
    fetchOverrides,
    formatDayDate,
    formatDayRange,
    nextWorkingDay,
    overAllocatedLines,
    overridesQueryKey,
    parseDaysOff,
    parseOverAllocated,
    parseOverrides,
    pickerValue,
    removeDaysOff,
    removeOverride,
} from './daysOffApi';
import { pickerDate } from './settingsApi';

vi.mock('@inertiajs/vue3', () => ({ usePage: () => ({ props: {} }) }));

vi.mock('axios', () => ({
    default: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() },
}));

const axiosGet = vi.mocked(axios.get);
const axiosPost = vi.mocked(axios.post);
const axiosDelete = vi.mocked(axios.delete);

const SELF_URL = 'https://app.example.test/profitability/organizations/org-1/me/days-off';
const OVERRIDES_URL =
    'https://app.example.test/profitability/organizations/org-1/settings/people/m-1/overrides';

function daysOffBody(overrides: Record<string, unknown> = {}) {
    return {
        data: {
            calendar: { id: 'c-1', name: 'Madrid' },
            days_off: [
                { id: 'd-2', starts_on: '2027-08-02', ends_on: '2027-08-13', working_days: 10 },
                { id: 'd-1', starts_on: '2027-03-29', ends_on: '2027-04-02', working_days: 4 },
                { id: 'bad', starts_on: 'soon' },
            ],
            admin_days_off: [{ starts_on: '2027-05-03', ends_on: '2027-05-04', working_days: 2 }],
            holidays: [
                { date: '2027-12-25', name: 'Christmas', works: false },
                { date: '2027-01-01', name: 'New Year', works: true },
            ],
            ...overrides,
        },
        meta: { year: 2027, today: '2027-02-12', current_month: '2027-02-01' },
    };
}

beforeEach(() => {
    vi.clearAllMocks();
    axiosPost.mockResolvedValue({ status: 201, data: {} });
    axiosDelete.mockResolvedValue({ status: 204, data: {} });
});

describe('parsers', () => {
    it('parses the days-off payload with ascending lists and drops malformed rows', () => {
        const payload = parseDaysOff(daysOffBody());
        expect(payload?.calendar).toEqual({ id: 'c-1', name: 'Madrid' });
        expect(payload?.days_off.map((row) => row.id)).toEqual(['d-1', 'd-2']);
        expect(payload?.days_off[1]).toEqual({
            id: 'd-2',
            starts_on: '2027-08-02',
            ends_on: '2027-08-13',
            working_days: 10,
            locked: false,
        });
        expect(payload?.admin_days_off).toEqual([
            { starts_on: '2027-05-03', ends_on: '2027-05-04', working_days: 2 },
        ]);
        expect(payload?.holidays.map((holiday) => holiday.name)).toEqual(['New Year', 'Christmas']);
        expect(payload?.holidays[0]?.works).toBe(true);
        expect(payload?.meta).toEqual({
            year: 2027,
            today: '2027-02-12',
            current_month: '2027-02-01',
        });
    });

    it('reads a range as locked only when the payload says true', () => {
        const range = { starts_on: '2027-01-11', ends_on: '2027-01-12', working_days: 2 };
        const payload = parseDaysOff(
            daysOffBody({
                days_off: [
                    { id: 'd-1', ...range, locked: true },
                    { id: 'd-2', ...range, locked: false },
                    { id: 'd-3', ...range, locked: 'true' },
                    { id: 'd-4', ...range },
                ],
            })
        );
        expect(payload?.days_off.map((row) => [row.id, row.locked])).toEqual([
            ['d-1', true],
            ['d-2', false],
            ['d-3', false],
            ['d-4', false],
        ]);
    });

    it('reads a missing calendar, missing admin rows and a missing current month', () => {
        const body = daysOffBody({ calendar: null });
        delete (body.data as Record<string, unknown>).admin_days_off;
        const payload = parseDaysOff({
            data: body.data,
            meta: { year: 2027, today: '2027-02-12' },
        });
        expect(payload?.calendar).toBeNull();
        expect(payload?.admin_days_off).toEqual([]);
        expect(payload?.meta.current_month).toBe('2027-02-01');
    });

    it('rejects a body without data or without the server date', () => {
        expect(parseDaysOff(null)).toBeNull();
        expect(parseDaysOff({ data: [] })).toBeNull();
        expect(parseDaysOff({ data: {}, meta: { year: 2027 } })).toBeNull();
    });

    it('parses overrides ascending with notes and only the two kinds', () => {
        const payload = parseOverrides({
            data: [
                {
                    id: 'o-2',
                    kind: 'day_off',
                    starts_on: '2027-09-16',
                    ends_on: '2027-09-16',
                    note: 'abroad in Mexico',
                },
                { id: 'o-1', kind: 'works', starts_on: '2027-01-01', ends_on: '2027-01-06' },
                { id: 'o-3', kind: 'vacation', starts_on: '2027-02-01', ends_on: '2027-02-02' },
                {
                    id: 'o-4',
                    kind: 'works',
                    starts_on: '2027-03-01',
                    ends_on: '2027-03-01',
                    note: ' ',
                },
            ],
            meta: { year: 2027 },
        });
        expect(payload?.overrides.map((row) => row.id)).toEqual(['o-1', 'o-4', 'o-2']);
        expect(payload?.overrides[0]?.note).toBeNull();
        expect(payload?.overrides[1]?.note).toBeNull();
        expect(payload?.overrides[2]?.note).toBe('abroad in Mexico');
        expect(payload?.meta.year).toBe(2027);
        expect(parseOverrides({ data: {} })).toBeNull();
    });

    it('reads the over-allocated months of a save, ascending, and [] for anything else', () => {
        expect(
            parseOverAllocated({
                over_allocated: [
                    { month: '2027-09-01', assigned_seconds: 576000, available_seconds: 504000 },
                    { month: '2027-08-01', assigned_seconds: 432000, available_seconds: 360000 },
                    { month: '2027-10-01' },
                ],
            }).map((month) => month.month)
        ).toEqual(['2027-08-01', '2027-09-01']);
        expect(parseOverAllocated({ over_allocated: [] })).toEqual([]);
        expect(parseOverAllocated(undefined)).toEqual([]);
    });
});

describe('over-allocation notice', () => {
    const notice = (params: { month: string; assigned: string; available: string }) =>
        `${params.month} is now over-allocated: ${params.assigned} assigned, ${params.available} available.`;

    it('writes one line per month with the month and both figures in hours', () => {
        const meta = {
            over_allocated: [
                { month: '2027-09-01', assigned_seconds: 576000, available_seconds: 504000 },
                { month: '2027-08-01', assigned_seconds: 4464000, available_seconds: 45000 },
            ],
        };
        expect(overAllocatedLines(meta, notice, 'comma-point')).toEqual([
            'Aug 2027 is now over-allocated: 1,240 h assigned, 12.5 h available.',
            'Sep 2027 is now over-allocated: 160 h assigned, 140 h available.',
        ]);
    });

    it('accepts the parsed list of a save result', () => {
        expect(
            overAllocatedLines(
                [{ month: '2027-09-01', assigned_seconds: 576000, available_seconds: 0 }],
                notice
            )
        ).toEqual(['Sep 2027 is now over-allocated: 160 h assigned, 0 h available.']);
    });

    it('has no lines when nothing became over-allocated', () => {
        expect(overAllocatedLines({ over_allocated: [] }, notice)).toEqual([]);
        expect(overAllocatedLines(null, notice)).toEqual([]);
    });
});

describe('dates', () => {
    it('writes a range with the year once at the end', () => {
        expect(formatDayRange('2027-08-02', '2027-08-13')).toBe('Mon 2 Aug – Fri 13 Aug 2027');
    });

    it('writes a single day with its year', () => {
        expect(formatDayRange('2027-01-01', '2027-01-01')).toBe('Fri 1 Jan 2027');
        expect(formatDayDate('2027-01-01')).toBe('Fri 1 Jan 2027');
    });

    it('writes both years for a range across New Year', () => {
        expect(formatDayRange('2027-12-27', '2028-01-04')).toBe('Mon 27 Dec 2027 – Tue 4 Jan 2028');
    });

    it('finds the next working day after the server today, skipping the weekend', () => {
        expect(nextWorkingDay('2027-02-10')).toBe('2027-02-11');
        expect(nextWorkingDay('2027-02-12')).toBe('2027-02-15');
        expect(nextWorkingDay('2027-02-13')).toBe('2027-02-15');
        expect(nextWorkingDay('2027-02-14')).toBe('2027-02-15');
        expect(nextWorkingDay('2027-12-31')).toBe('2028-01-03');
    });

    it('round-trips a calendar date through the DatePicker value', () => {
        expect(pickerDate(pickerValue('2027-02-15'))).toBe('2027-02-15');
    });
});

describe('requests', () => {
    it('reads the server year by default and an explicit year on request', async () => {
        axiosGet.mockResolvedValue({ data: daysOffBody() });
        await fetchDaysOff(SELF_URL, null);
        expect(axiosGet).toHaveBeenLastCalledWith(SELF_URL);
        await fetchDaysOff(SELF_URL, 2026);
        expect(axiosGet).toHaveBeenLastCalledWith(`${SELF_URL}?year=2026`);
    });

    it('throws on a malformed body', async () => {
        axiosGet.mockResolvedValue({ data: { data: null } });
        await expect(fetchDaysOff(SELF_URL, null)).rejects.toThrow();
        await expect(fetchOverrides(OVERRIDES_URL, 2027)).rejects.toThrow();
    });

    it('posts a range and returns the row and the over-allocated months', async () => {
        axiosPost.mockResolvedValue({
            status: 201,
            data: {
                data: {
                    id: 'd-3',
                    starts_on: '2027-02-15',
                    ends_on: '2027-02-19',
                    working_days: 5,
                },
                meta: {
                    over_allocated: [
                        {
                            month: '2027-02-01',
                            assigned_seconds: 500000,
                            available_seconds: 400000,
                        },
                    ],
                },
            },
        });
        const result = await addDaysOff(SELF_URL, {
            starts_on: '2027-02-15',
            ends_on: '2027-02-19',
        });
        expect(axiosPost).toHaveBeenCalledWith(SELF_URL, {
            starts_on: '2027-02-15',
            ends_on: '2027-02-19',
        });
        expect(result.row?.working_days).toBe(5);
        expect(result.overAllocated).toHaveLength(1);
    });

    it('deletes a range and an override by id', async () => {
        await removeDaysOff(SELF_URL, 'd-1');
        expect(axiosDelete).toHaveBeenCalledWith(`${SELF_URL}/d-1`);
        await removeOverride(OVERRIDES_URL, 'o-1');
        expect(axiosDelete).toHaveBeenCalledWith(`${OVERRIDES_URL}/o-1`);
    });

    it('posts an override with its kind and note', async () => {
        const result = await addOverride(OVERRIDES_URL, {
            kind: 'works',
            starts_on: '2027-01-01',
            ends_on: '2027-01-06',
            note: 'abroad in Mexico',
        });
        expect(axiosPost).toHaveBeenCalledWith(OVERRIDES_URL, {
            kind: 'works',
            starts_on: '2027-01-01',
            ends_on: '2027-01-06',
            note: 'abroad in Mexico',
        });
        expect(result).toEqual({ row: null, overAllocated: [] });
    });

    it('keys both lists under the days-off branch of the profitability tree', () => {
        expect(daysOffQueryKey('org-1', 'me', 2027)).toEqual([
            'profitability',
            'org-1',
            'days-off',
            'me',
            2027,
        ]);
        expect(overridesQueryKey('org-1', 'm-1', null)).toEqual([
            'profitability',
            'org-1',
            'days-off',
            'm-1',
            'overrides',
            null,
        ]);
    });
});
