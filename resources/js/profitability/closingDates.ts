// Pure date rules of the "Month closing" preview (UI-SPEC Surface 5, P-07, P-08): the same calendar
// arithmetic as the server's ClosingCalendar, on calendar strings ("YYYY-MM-DD"). The server says which
// day today is: nothing here reads a clock.

import dayjs from 'dayjs';

const DAY = 'YYYY-MM-DD';

export interface ClosingDates {
    /** The last day on which people can change the month. */
    closesOn: string;
    /** The last day on which hours can move between projects. */
    reviewEndsOn: string;
    finalFrom: string;
}

/** The dates of a month (`YYYY-MM-01`) with these lengths. */
export function closingDates(month: string, closeDays: number, reviewDays: number): ClosingDates {
    const closes = dayjs(month).endOf('month').add(closeDays, 'day');
    const reviewEnds = closes.add(reviewDays, 'day');
    return {
        closesOn: closes.format(DAY),
        reviewEndsOn: reviewEnds.format(DAY),
        finalFrom: reviewEnds.add(1, 'day').format(DAY),
    };
}

/** What saving does at once to one month. */
export type ClosingEffectKind = 'closes' | 'opens' | 'unlocked' | 'final';

export interface ClosingEffect {
    month: string;
    kind: ClosingEffectKind;
    /** For `opens`: the last day on which people can change the month again. */
    until?: string;
}

/** A locked month that is not final, as the saved settings see it today. */
export interface SavedClosingMonth {
    month: string;
    state: 'open' | 'review';
}

export interface ClosingEffectsInput {
    today: string;
    currentMonth: string;
    /** Ascending, from the oldest month that is not final. */
    selectableMonths: readonly string[];
    /** The server's state of every locked month that is not final; a month not listed has no lock. */
    saved: readonly SavedClosingMonth[];
    next: { closeDays: number; reviewDays: number; firstMonth: string };
}

/**
 * The months, oldest first, whose state the new values change the moment they are saved, from the oldest
 * selectable month to the current one. Earlier months are final and never change; later ones have not
 * started to close.
 */
export function closingEffects({
    today,
    currentMonth,
    selectableMonths,
    saved,
    next,
}: ClosingEffectsInput): ClosingEffect[] {
    const effects: ClosingEffect[] = [];
    for (const month of selectableMonths) {
        if (month > currentMonth) continue;
        const before = saved.find((row) => row.month === month)?.state ?? null;
        if (month < next.firstMonth) {
            if (before !== null) effects.push({ month, kind: 'unlocked' });
            continue;
        }
        const { closesOn, reviewEndsOn } = closingDates(month, next.closeDays, next.reviewDays);
        if (today > reviewEndsOn) {
            effects.push({ month, kind: 'final' });
        } else if (today > closesOn) {
            if (before !== 'review') effects.push({ month, kind: 'closes' });
        } else if (before === 'review') {
            effects.push({ month, kind: 'opens', until: closesOn });
        }
    }
    return effects;
}
