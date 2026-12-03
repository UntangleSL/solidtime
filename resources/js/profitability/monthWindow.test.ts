import { describe, expect, it } from 'vitest';
import {
    WINDOW_SIZE,
    isCurrentMonth,
    isPastMonth,
    monthKey,
    shiftWindow,
    windowLabel,
    windowMonths,
} from './monthWindow';

describe('shiftWindow', () => {
    it('moves by whole months, forwards and backwards', () => {
        expect(shiftWindow('2027-03', 6)).toBe('2027-09');
        expect(shiftWindow('2027-09', -6)).toBe('2027-03');
        expect(shiftWindow('2027-03', 0)).toBe('2027-03');
    });

    it('crosses year boundaries in both directions', () => {
        expect(shiftWindow('2027-11', 6)).toBe('2028-05');
        expect(shiftWindow('2027-12', 1)).toBe('2028-01');
        expect(shiftWindow('2027-02', -6)).toBe('2026-08');
        expect(shiftWindow('2027-01', -1)).toBe('2026-12');
        expect(shiftWindow('2027-01', -25)).toBe('2024-12');
    });

    it('accepts a full date and returns a malformed value unchanged', () => {
        expect(shiftWindow('2027-03-01', 6)).toBe('2027-09');
        expect(shiftWindow('nonsense', 6)).toBe('nonsense');
        expect(shiftWindow('2027-13', 1)).toBe('2027-13');
    });
});

describe('windowMonths', () => {
    it('lists six first days from the window start', () => {
        expect(WINDOW_SIZE).toBe(6);
        expect(windowMonths('2027-03')).toEqual([
            '2027-03-01',
            '2027-04-01',
            '2027-05-01',
            '2027-06-01',
            '2027-07-01',
            '2027-08-01',
        ]);
    });

    it('runs across a year boundary', () => {
        expect(windowMonths('2027-11')).toEqual([
            '2027-11-01',
            '2027-12-01',
            '2028-01-01',
            '2028-02-01',
            '2028-03-01',
            '2028-04-01',
        ]);
    });

    it('is empty for a malformed start', () => {
        expect(windowMonths('soon')).toEqual([]);
        expect(windowMonths('soon', 3)).toEqual([]);
    });

    it('takes a window length (Occupancy: 1, 3, 6 or 12)', () => {
        expect(windowMonths('2027-03', 1)).toEqual(['2027-03-01']);
        expect(windowMonths('2027-11', 3)).toEqual(['2027-11-01', '2027-12-01', '2028-01-01']);
        const year = windowMonths('2027-03', 12);
        expect(year).toHaveLength(12);
        expect(year[0]).toBe('2027-03-01');
        expect(year[11]).toBe('2028-02-01');
        expect(windowMonths('2027-03', 0)).toEqual([]);
    });
});

describe('windowLabel', () => {
    it('names the year once within one year', () => {
        expect(windowLabel(windowMonths('2027-03'))).toBe('Mar – Aug 2027');
    });

    it('names both years across a year boundary', () => {
        expect(windowLabel(windowMonths('2027-11'))).toBe('Nov 2027 – Apr 2028');
        expect(windowLabel(windowMonths('2027-08'))).toBe('Aug 2027 – Jan 2028');
    });

    it('labels windows of any length', () => {
        expect(windowLabel(windowMonths('2027-03', 3))).toBe('Mar – May 2027');
        expect(windowLabel(windowMonths('2027-03', 12))).toBe('Mar 2027 – Feb 2028');
        expect(windowLabel(windowMonths('2027-03', 1))).toBe('Mar 2027');
    });

    it('handles a single month and no months', () => {
        expect(windowLabel(['2027-03-01'])).toBe('Mar 2027');
        expect(windowLabel([])).toBe('');
    });
});

describe('month comparisons against the server month', () => {
    it('normalises to YYYY-MM', () => {
        expect(monthKey('2027-03-01')).toBe('2027-03');
        expect(monthKey('2027-03')).toBe('2027-03');
    });

    it('marks past and current months from meta.current_month', () => {
        expect(isPastMonth('2027-02-01', '2027-03-01')).toBe(true);
        expect(isPastMonth('2026-12-01', '2027-01')).toBe(true);
        expect(isPastMonth('2027-03-01', '2027-03')).toBe(false);
        expect(isPastMonth('2027-04-01', '2027-03-01')).toBe(false);
        expect(isCurrentMonth('2027-03-01', '2027-03')).toBe(true);
        expect(isCurrentMonth('2027-04-01', '2027-03-01')).toBe(false);
    });
});
