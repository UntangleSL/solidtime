// Pure pace and deviation rules of month closing (UI-SPEC Surface 1b and "Formats added to UI-D1").
// All figures are seconds and come from the server, which also says how much of the month has
// elapsed: nothing here reads a clock.

export type PaceKind = 'on' | 'behind' | 'ahead';

export interface Pace {
    kind: PaceKind;
    /** Distance between logged and expected, never negative. */
    seconds: number;
}

export type DeviationKind = 'over' | 'under' | 'match';

export interface Deviation {
    kind: DeviationKind;
    /** Distance between logged and assigned, never negative. */
    seconds: number;
}

/** Whether the hours format shows the figure as more than 0 (one decimal of an hour). */
export function showsHours(seconds: number | null): boolean {
    return seconds !== null && Math.round(seconds / 360) > 0;
}

/**
 * Where a person stands on one project against `assigned x elapsed available / month available`.
 * Within 10 % of the assigned hours or within 1 h, both inclusive, is on pace. Null when there is
 * nothing to compare with (no working week, no available hours, nothing assigned, no working day
 * completed) or the assignment is already exceeded, which has its own warning.
 */
export function paceOf({
    assigned,
    logged,
    elapsed,
    available,
}: {
    assigned: number;
    logged: number;
    elapsed: number | null;
    available: number | null;
}): Pace | null {
    if (available === null || available <= 0 || elapsed === null || elapsed <= 0) return null;
    if (assigned <= 0 || logged > assigned) return null;
    // Both sides scaled by `10 x available`, so the inclusive limits are compared without rounding.
    const scaled = 10 * (logged * available - assigned * elapsed);
    const tolerance = Math.max(assigned, 10 * 3600) * available;
    const seconds = Math.abs(logged - (assigned * elapsed) / available);
    if (Math.abs(scaled) <= tolerance) return { kind: 'on', seconds };
    return { kind: scaled < 0 ? 'behind' : 'ahead', seconds };
}

/** Logged against assigned. A difference the hours format shows as 0 is a match. */
export function deviationOf(assigned: number, logged: number): Deviation {
    const difference = logged - assigned;
    const seconds = Math.abs(difference);
    if (!showsHours(seconds)) return { kind: 'match', seconds };
    return { kind: difference > 0 ? 'over' : 'under', seconds };
}
