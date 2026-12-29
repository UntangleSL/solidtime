import { describe, expect, it } from 'vitest';
import {
    ALLOCATION_STEP_SECONDS,
    cellError,
    cellKey,
    ceilingSeconds,
    changedCells,
    freeSeconds,
    isRaised,
    monthTotals,
    planCheck,
    rowTotal,
    unsavedCount,
    type CellEdit,
} from './assignmentsMath';

const H = 3600;

describe('planCheck', () => {
    it('matches, reports hours left, hours above and months without a plan', () => {
        expect(planCheck(120 * H, 120 * H)).toEqual({ status: 'match', seconds: 0 });
        expect(planCheck(100 * H, 120 * H)).toEqual({ status: 'under', seconds: 20 * H });
        expect(planCheck(130 * H, 120 * H)).toEqual({ status: 'over', seconds: 10 * H });
        expect(planCheck(130 * H, null)).toEqual({ status: 'no_plan', seconds: 0 });
        expect(planCheck(0, 0)).toEqual({ status: 'match', seconds: 0 });
    });
});

describe('freeSeconds', () => {
    it('is available minus elsewhere minus typed, negative when over', () => {
        expect(freeSeconds(120 * H, 60 * H, 40 * H)).toBe(20 * H);
        expect(freeSeconds(120 * H, 60 * H, 70 * H)).toBe(-10 * H);
    });

    it('counts null availability as 0', () => {
        expect(freeSeconds(null, 0, 0)).toBe(0);
        expect(freeSeconds(null, 0, 5 * H)).toBe(-5 * H);
    });

    it('has no limit without minimum hours, and keeps the free hours of a mixed month', () => {
        expect(freeSeconds(null, 0, 0, true)).toBeNull();
        expect(freeSeconds(null, 40 * H, 60 * H, true)).toBeNull();
        expect(freeSeconds(80 * H, 20 * H, 40 * H, true)).toBe(20 * H);
        expect(freeSeconds(80 * H, 20 * H, 60 * H, true)).toBeNull();
        expect(freeSeconds(80 * H, 20 * H, 200 * H, true)).toBeNull();
    });
});

describe('ceilingSeconds', () => {
    it('floors the free time to the half-hour step and never goes below 0', () => {
        expect(ALLOCATION_STEP_SECONDS).toBe(1800);
        // 151.64 h free -> 151.5 h
        expect(ceilingSeconds(Math.round(151.64 * H), 0)).toBe(151.5 * H);
        expect(ceilingSeconds(120 * H, 40 * H)).toBe(80 * H);
        expect(ceilingSeconds(40 * H, 60 * H)).toBe(0);
        expect(ceilingSeconds(null, 0)).toBe(0);
    });
});

describe('isRaised', () => {
    it('is true only for a higher value', () => {
        expect(isRaised(20 * H, 30 * H)).toBe(true);
        expect(isRaised(0, 1800)).toBe(true);
        expect(isRaised(30 * H, 20 * H)).toBe(false);
        expect(isRaised(30 * H, 30 * H)).toBe(false);
    });
});

describe('cellError', () => {
    it('blocks a raised cell above the free hours, with the floored ceiling', () => {
        expect(
            cellError({
                existing: 0,
                typed: 160 * H,
                available: Math.round(151.64 * H),
                elsewhere: 0,
            })
        ).toEqual({ kind: 'over', ceilingSeconds: 151.5 * H });
    });

    it('accepts a raise that fits in exact seconds, even above the floored ceiling', () => {
        const available = Math.round(151.64 * H);
        expect(cellError({ existing: 0, typed: available, available, elsewhere: 0 })).toBeNull();
        expect(
            cellError({ existing: 0, typed: 40 * H, available: 120 * H, elsewhere: 80 * H })
        ).toBeNull();
    });

    it('never blocks keeping or lowering an over-allocated cell', () => {
        expect(
            cellError({ existing: 50 * H, typed: 50 * H, available: 20 * H, elsewhere: 0 })
        ).toBeNull();
        expect(
            cellError({ existing: 50 * H, typed: 30 * H, available: 20 * H, elsewhere: 0 })
        ).toBeNull();
    });

    it('reports no free hours when nothing is free, null availability counting as 0', () => {
        expect(cellError({ existing: 0, typed: 1800, available: null, elsewhere: 0 })).toEqual({
            kind: 'no_free',
            ceilingSeconds: 0,
        });
        expect(
            cellError({ existing: 10 * H, typed: 20 * H, available: 100 * H, elsewhere: 100 * H })
        ).toEqual({ kind: 'no_free', ceilingSeconds: 0 });
        // Less than one step free is still "no free hours" in the copy
        expect(
            cellError({ existing: 0, typed: H, available: 100 * H + 900, elsewhere: 100 * H })
        ).toEqual({ kind: 'no_free', ceilingSeconds: 0 });
    });

    it('never blocks a month with days without minimum hours, and only then', () => {
        const raise = { existing: 0, typed: 200 * H, elsewhere: 40 * H };
        for (const available of [null, 0, 80 * H]) {
            expect(cellError({ ...raise, available, noMinimum: true })).toBeNull();
            expect(cellError({ ...raise, available, noMinimum: false })).not.toBeNull();
        }
    });
});

function edit(memberId: string, month: string, original: number, value: number): CellEdit {
    return { member_id: memberId, month, original, value };
}

describe('changedCells and unsavedCount', () => {
    const edits: Record<string, CellEdit> = {
        [cellKey('m-1', '2027-03-01')]: edit('m-1', '2027-03-01', 10 * H, 20 * H),
        [cellKey('m-1', '2027-04-01')]: edit('m-1', '2027-04-01', 10 * H, 10 * H),
        [cellKey('m-2', '2027-03-01')]: edit('m-2', '2027-03-01', 0, 5 * H),
        [cellKey('m-3', '2027-03-01')]: edit('m-3', '2027-03-01', 8 * H, 0),
    };

    it('lists only the cells that differ from the loaded values', () => {
        expect(changedCells(edits)).toEqual([
            { member_id: 'm-1', month: '2027-03-01', planned_seconds: 20 * H },
            { member_id: 'm-2', month: '2027-03-01', planned_seconds: 5 * H },
            { member_id: 'm-3', month: '2027-03-01', planned_seconds: 0 },
        ]);
        expect(changedCells({})).toEqual([]);
    });

    it('leaves out the cells of removed people (the removal clears them)', () => {
        expect(changedCells(edits, ['m-2']).map((cell) => cell.member_id)).toEqual(['m-1', 'm-3']);
    });

    it('counts the changed cells plus the removed people', () => {
        expect(unsavedCount(changedCells(edits), [])).toBe(3);
        expect(unsavedCount(changedCells(edits, ['m-2']), ['m-2'])).toBe(3);
        expect(unsavedCount([], [])).toBe(0);
    });
});

describe('monthTotals and rowTotal', () => {
    const months = ['2027-03-01', '2027-04-01'];
    const rows: Record<string, number>[] = [
        { '2027-03-01': 10 * H, '2027-04-01': 5 * H, '2027-09-01': 99 * H },
        { '2027-03-01': 2 * H },
    ];

    it('sums the window months only', () => {
        expect(monthTotals(rows, months)).toEqual({ '2027-03-01': 12 * H, '2027-04-01': 5 * H });
        expect(rowTotal(rows[0]!, months)).toBe(15 * H);
        expect(rowTotal({}, months)).toBe(0);
        expect(monthTotals([], months)).toEqual({ '2027-03-01': 0, '2027-04-01': 0 });
    });
});
