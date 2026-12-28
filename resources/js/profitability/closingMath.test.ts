import { describe, expect, it } from 'vitest';
import { deviationOf, paceOf, showsHours } from './closingMath';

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
