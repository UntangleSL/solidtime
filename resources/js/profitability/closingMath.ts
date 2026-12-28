// Pure pace, deviation and move rules of month closing (UI-SPEC Surfaces 1b and 2, "Formats added to
// UI-D1"). All figures are seconds and come from the server, which also says how much of the month has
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

/** What a move needs to know of an entry. */
export interface PreviewEntry {
    id: string;
    seconds: number;
    project: { id: string } | null;
}

export interface BeforeAfter {
    before: number;
    after: number;
}

export interface MovePreview {
    /** The projects that give or receive time, the target last. */
    projects: (BeforeAfter & { id: string })[];
    /** The person's recorded time of the month: the same before and after. */
    total: number;
    /** Set when time without a project moves and the missing hours are known. */
    missing: BeforeAfter | null;
}

/**
 * The month before and after moving the selected entries to the target. `seconds` is the part of a
 * single selected entry, null to move it whole; with several entries all move whole. Display only: the
 * server recomputes from its own rows.
 */
export function movePreview({
    entries,
    selectedIds,
    seconds,
    targetId,
    recorded,
    available,
    logged,
}: {
    entries: readonly PreviewEntry[];
    selectedIds: readonly string[];
    seconds: number | null;
    targetId: string;
    recorded: number;
    available: number | null;
    logged: number;
}): MovePreview {
    const ids = new Set(selectedIds);
    const selected = entries.filter((entry) => ids.has(entry.id));
    const part = selected.length === 1 ? seconds : null;

    const changes = new Map<string, number>();
    let incoming = 0;
    let withoutProject = 0;
    for (const entry of selected) {
        const amount = part ?? entry.seconds;
        incoming += amount;
        if (entry.project === null) withoutProject += amount;
        else changes.set(entry.project.id, (changes.get(entry.project.id) ?? 0) - amount);
    }
    // Time already on the target cancels out; the target is re-inserted to be listed last.
    const targetChange = (changes.get(targetId) ?? 0) + incoming;
    changes.delete(targetId);
    changes.set(targetId, targetChange);

    const projects = Array.from(changes, ([id, change]) => {
        const before = entries.reduce(
            (sum, entry) => (entry.project?.id === id ? sum + entry.seconds : sum),
            0
        );
        return { id, before, after: before + change };
    });
    const missing =
        available === null || withoutProject === 0
            ? null
            : {
                  before: Math.max(0, available - logged),
                  after: Math.max(0, available - logged - withoutProject),
              };
    return { projects, total: recorded, missing };
}

/**
 * The seconds to send for the hours in "Hours to move", null to move the whole entry: the field was
 * not touched (null) or holds the entry's own hours. The field shows and reads back two decimals, so
 * an entry of 7 h 50 min comes back as 7.83 and must still move whole, never as a rounded part. The
 * caller checks the range of a number.
 */
export function partSeconds(hours: number | null, entrySeconds: number): number | null {
    if (hours === null || Math.round(hours * 100) === Math.round(entrySeconds / 36)) return null;
    return Math.round(hours * 3600);
}
