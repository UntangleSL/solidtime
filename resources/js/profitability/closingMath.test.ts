import { describe, expect, it } from 'vitest';
import {
    deviationOf,
    movePreview,
    paceOf,
    partSeconds,
    showsHours,
    type PreviewEntry,
} from './closingMath';

const H = 3600;

/** 40 h assigned with half of the month elapsed (80 of 160 h): 20 h are expected. */
function pace(logged: number, overrides: Partial<Parameters<typeof paceOf>[0]> = {}) {
    return paceOf({
        assigned: 40 * H,
        logged,
        elapsed: 80 * H,
        available: 160 * H,
        ...overrides,
    });
}

describe('paceOf', () => {
    it('says behind, on pace or ahead against the expected hours', () => {
        expect(pace(10 * H)).toEqual({ kind: 'behind', seconds: 10 * H });
        expect(pace(25 * H)).toEqual({ kind: 'ahead', seconds: 5 * H });
        expect(pace(20 * H)).toEqual({ kind: 'on', seconds: 0 });
    });

    it('is on pace up to exactly 10 % of the assigned hours, on both sides', () => {
        expect(pace(24 * H)).toEqual({ kind: 'on', seconds: 4 * H });
        expect(pace(16 * H)).toEqual({ kind: 'on', seconds: 4 * H });
        expect(pace(24 * H + 1)?.kind).toBe('ahead');
        expect(pace(16 * H - 1)?.kind).toBe('behind');
    });

    it('is on pace up to exactly 1 h when 10 % is less than that', () => {
        const small = { assigned: 5 * H };
        expect(pace(1.5 * H, small)).toEqual({ kind: 'on', seconds: H });
        expect(pace(3.5 * H, small)).toEqual({ kind: 'on', seconds: H });
        expect(pace(1.5 * H - 1, small)?.kind).toBe('behind');
        expect(pace(3.5 * H + 1, small)?.kind).toBe('ahead');
    });

    it('keeps the limits exact when the expected hours are not a whole number', () => {
        // 40 h x 1/3 of the month = 48000 s expected; 10 % of 40 h = 14400 s
        const third = { elapsed: 40 * H, available: 120 * H };
        expect(pace(48000 + 14400, third)?.kind).toBe('on');
        expect(pace(48000 + 14401, third)?.kind).toBe('ahead');
        expect(pace(48000 - 14400, third)?.kind).toBe('on');
        expect(pace(48000 - 14401, third)?.kind).toBe('behind');
    });

    it('has nothing to say without a basis', () => {
        expect(pace(10 * H, { available: null })).toBeNull();
        expect(pace(10 * H, { available: 0 })).toBeNull();
        expect(pace(10 * H, { elapsed: null })).toBeNull();
        expect(pace(10 * H, { elapsed: 0 })).toBeNull();
        expect(pace(0, { assigned: 0 })).toBeNull();
    });

    it('leaves an exceeded assignment to the over warning, not an exact one', () => {
        expect(pace(40 * H + 1)).toBeNull();
        expect(pace(40 * H)).toEqual({ kind: 'ahead', seconds: 20 * H });
    });
});

describe('deviationOf', () => {
    it('says over or under with the distance', () => {
        expect(deviationOf(40 * H, 48 * H)).toEqual({ kind: 'over', seconds: 8 * H });
        expect(deviationOf(40 * H, 32 * H)).toEqual({ kind: 'under', seconds: 8 * H });
    });

    it('reads a difference the hours format shows as 0 as a match', () => {
        expect(deviationOf(40 * H, 40 * H)).toEqual({ kind: 'match', seconds: 0 });
        expect(deviationOf(40 * H, 40 * H + 179)).toEqual({ kind: 'match', seconds: 179 });
        expect(deviationOf(40 * H, 40 * H - 179)).toEqual({ kind: 'match', seconds: 179 });
        expect(deviationOf(40 * H, 40 * H + 180).kind).toBe('over');
        expect(deviationOf(40 * H, 40 * H - 180).kind).toBe('under');
    });
});

describe('showsHours', () => {
    it('is true only for a figure the hours format shows above 0', () => {
        expect(showsHours(null)).toBe(false);
        expect(showsHours(0)).toBe(false);
        expect(showsHours(179)).toBe(false);
        expect(showsHours(180)).toBe(true);
    });
});

describe('movePreview', () => {
    const x = { id: 'p-x' };
    const entries: PreviewEntry[] = [
        { id: 'e-1', seconds: 8 * H, project: x },
        { id: 'e-2', seconds: 12 * H, project: x },
        { id: 'e-3', seconds: 40 * H, project: x },
        { id: 'e-4', seconds: 3 * H, project: null },
    ];

    function preview(overrides: Partial<Parameters<typeof movePreview>[0]> = {}) {
        return movePreview({
            entries,
            selectedIds: ['e-1', 'e-2'],
            seconds: null,
            targetId: 'p-y',
            recorded: 152 * H,
            available: 160 * H,
            logged: 152 * H,
            ...overrides,
        });
    }

    it('moves whole entries from one project to the other, with the same total', () => {
        expect(preview()).toEqual({
            projects: [
                { id: 'p-x', before: 60 * H, after: 40 * H },
                { id: 'p-y', before: 0, after: 20 * H },
            ],
            total: 152 * H,
            missing: null,
        });
    });

    it('moves only the part of a single entry, and ignores it with several', () => {
        expect(preview({ selectedIds: ['e-1'], seconds: 2 * H }).projects).toEqual([
            { id: 'p-x', before: 60 * H, after: 58 * H },
            { id: 'p-y', before: 0, after: 2 * H },
        ]);
        expect(preview({ seconds: 2 * H }).projects[1]?.after).toBe(20 * H);
    });

    it('counts time without a project as logged once it moves', () => {
        const result = preview({ selectedIds: ['e-4'], logged: 152 * H });
        expect(result.projects).toEqual([{ id: 'p-y', before: 0, after: 3 * H }]);
        expect(result.missing).toEqual({ before: 8 * H, after: 5 * H });
    });

    it('never shows missing hours below 0, or any without available hours', () => {
        expect(preview({ selectedIds: ['e-4'], logged: 159 * H }).missing).toEqual({
            before: H,
            after: 0,
        });
        expect(preview({ selectedIds: ['e-4'], available: null }).missing).toBeNull();
    });

    it('leaves time already on the target where it is', () => {
        expect(preview({ selectedIds: ['e-1', 'e-4'], targetId: 'p-x' }).projects).toEqual([
            { id: 'p-x', before: 60 * H, after: 63 * H },
        ]);
    });
});

describe('partSeconds', () => {
    it('moves the whole entry for an untouched or whole value', () => {
        expect(partSeconds(null, 8 * H)).toBeNull();
        expect(partSeconds(8, 8 * H)).toBeNull();
        // 7 h 50 min reads back from the field as 7.83
        expect(partSeconds(7.83, 7 * H + 50 * 60)).toBeNull();
        expect(partSeconds(7 + 50 / 60, 7 * H + 50 * 60)).toBeNull();
        // Half a hundredth rounds up, as the field shows it
        expect(partSeconds(8.01, 8 * H + 18)).toBeNull();
    });

    it('gives the seconds of anything else, also out of range', () => {
        expect(partSeconds(2, 8 * H)).toBe(2 * H);
        expect(partSeconds(7.82, 7 * H + 50 * 60)).toBe(28152);
        expect(partSeconds(20, 8 * H)).toBe(20 * H);
        expect(partSeconds(0, 8 * H)).toBe(0);
    });
});
