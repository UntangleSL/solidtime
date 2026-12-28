import { describe, expect, it } from 'vitest';
import { closingDates, closingEffects, type SavedClosingMonth } from './closingDates';

describe('closingDates', () => {
    it('closes days after the month ends, then reviews, then is final', () => {
        expect(closingDates('2027-01-01', 7, 23)).toEqual({
            closesOn: '2027-02-07',
            reviewEndsOn: '2027-03-02',
            finalFrom: '2027-03-03',
        });
    });

    it('crosses the year in December and counts a leap February', () => {
        expect(closingDates('2027-12-01', 7, 23)).toEqual({
            closesOn: '2028-01-07',
            reviewEndsOn: '2028-01-30',
            finalFrom: '2028-01-31',
        });
        expect(closingDates('2028-02-01', 7, 23).closesOn).toBe('2028-03-07');
        // 29 February is one day of the 7
        expect(closingDates('2028-01-01', 28, 1)).toEqual({
            closesOn: '2028-02-28',
            reviewEndsOn: '2028-02-29',
            finalFrom: '2028-03-01',
        });
    });

    it('is final the day after the close with a review of 0 days', () => {
        expect(closingDates('2027-01-01', 7, 0)).toEqual({
            closesOn: '2027-02-07',
            reviewEndsOn: '2027-02-07',
            finalFrom: '2027-02-08',
        });
    });
});

describe('closingEffects', () => {
    // 10 March 2027: February is in review until 30 March, March is open
    const saved: SavedClosingMonth[] = [
        { month: '2027-02-01', state: 'review' },
        { month: '2027-03-01', state: 'open' },
    ];
    const selectableMonths = ['2027-02-01', '2027-03-01', '2027-04-01', '2027-05-01'];

    function effects(
        next: Partial<{ closeDays: number; reviewDays: number; firstMonth: string }>,
        months: SavedClosingMonth[] = saved
    ) {
        return closingEffects({
            today: '2027-03-10',
            currentMonth: '2027-03-01',
            selectableMonths,
            saved: months,
            next: { closeDays: 7, reviewDays: 23, firstMonth: '2027-01-01', ...next },
        });
    }

    it('says nothing when the values do not change a state', () => {
        expect(effects({})).toEqual([]);
    });

    it('opens a month in review again, until its new last day', () => {
        expect(effects({ closeDays: 28 })).toEqual([
            { month: '2027-02-01', kind: 'opens', until: '2027-03-28' },
        ]);
    });

    it('makes a month in review final when its review has already ended', () => {
        expect(effects({ reviewDays: 0 })).toEqual([{ month: '2027-02-01', kind: 'final' }]);
    });

    it('unlocks a month that had closing dates when the first month moves later', () => {
        expect(effects({ firstMonth: '2027-03-01' })).toEqual([
            { month: '2027-02-01', kind: 'unlocked' },
        ]);
        expect(effects({ firstMonth: '2027-04-01' })).toEqual([
            { month: '2027-02-01', kind: 'unlocked' },
            { month: '2027-03-01', kind: 'unlocked' },
        ]);
    });

    it('closes an ended month that gets closing dates', () => {
        const fromMarch: SavedClosingMonth[] = [{ month: '2027-03-01', state: 'open' }];
        expect(effects({ firstMonth: '2027-02-01' }, fromMarch)).toEqual([
            { month: '2027-02-01', kind: 'closes' },
        ]);
    });

    it('closes an open month whose new last day has passed', () => {
        const open: SavedClosingMonth[] = [
            { month: '2027-02-01', state: 'open' },
            { month: '2027-03-01', state: 'open' },
        ];
        expect(effects({ closeDays: 7 }, open)).toEqual([{ month: '2027-02-01', kind: 'closes' }]);
    });

    it('says nothing for the current month staying open or for later months', () => {
        expect(effects({ closeDays: 1, reviewDays: 90 }, saved)).toEqual([]);
        expect(effects({ firstMonth: '2027-03-01' }, [])).toEqual([]);
    });
});
