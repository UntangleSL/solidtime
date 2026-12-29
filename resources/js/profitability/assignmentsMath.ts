// Client mirror of the server's allocation rule (app/Profitability/Allocation/AllocationRules.php,
// D-04, D-12) and the grid sums of the Team assignments card (09-11). The mirror only warns early:
// the server repeats the rule on every save and its 422 message wins. Pure: no Vue, no clock.

/** The input step of an allocation cell: half an hour (PeriodCalendar::HOUR_STEP_SECONDS). */
export const ALLOCATION_STEP_SECONDS = 1800;

export type PlanCheckStatus = 'match' | 'under' | 'over' | 'no_plan';

export interface PlanCheck {
    status: PlanCheckStatus;
    /** Hours left to assign (under) or above the plan (over); 0 otherwise. */
    seconds: number;
}

/** Assigned hours of a month against the project's plan (D-02: a difference is only a warning). */
export function planCheck(assignedSeconds: number, plannedSeconds: number | null): PlanCheck {
    if (plannedSeconds === null) return { status: 'no_plan', seconds: 0 };
    const delta = assignedSeconds - plannedSeconds;
    if (delta === 0) return { status: 'match', seconds: 0 };
    return delta < 0 ? { status: 'under', seconds: -delta } : { status: 'over', seconds: delta };
}

/**
 * The person's free time for the month with `typed` on this project: available minus the hours on
 * other projects minus the value typed. Negative = over. No working week (null) counts as 0 (D-12).
 * Null in a month with days without minimum hours once its available hours are used up (or it has
 * none): that month has no limit, so there is no figure to show (Phase 10, O-02, O-03).
 */
export function freeSeconds(
    availableSeconds: number | null,
    elsewhereSeconds: number,
    typedSeconds: number,
    noMinimum = false
): number | null {
    const free = (availableSeconds ?? 0) - elsewhereSeconds - typedSeconds;
    return noMinimum && free <= 0 ? null : free;
}

/** The free time offered in "Assign :free or less": never negative, floored to the input step. */
export function ceilingSeconds(availableSeconds: number | null, elsewhereSeconds: number): number {
    const free = Math.max(0, (availableSeconds ?? 0) - elsewhereSeconds);
    return Math.floor(free / ALLOCATION_STEP_SECONDS) * ALLOCATION_STEP_SECONDS;
}

/** Whether a cell went up (a new value counts from 0). */
export function isRaised(existingSeconds: number, typedSeconds: number): boolean {
    return typedSeconds > existingSeconds;
}

export interface CellRuleInput {
    /** The cell's value as loaded from the server (0 when there was none). */
    existing: number;
    typed: number;
    available: number | null;
    elsewhere: number;
    /** The person has no minimum hours on some day of the month: anything is allowed. */
    noMinimum?: boolean;
}

export interface CellError {
    kind: 'over' | 'no_free';
    ceilingSeconds: number;
}

/**
 * The over-allocation error of one cell, or null. Keeping or lowering is always allowed, even when the
 * month is already over (D-04); a raise must fit in exact seconds, as on the server. A month with days
 * without minimum hours has no ceiling. The message names the floored ceiling, or "no free hours" when
 * the ceiling is 0.
 */
export function cellError(cell: CellRuleInput): CellError | null {
    const allowed =
        cell.noMinimum ||
        !isRaised(cell.existing, cell.typed) ||
        cell.elsewhere + cell.typed <= (cell.available ?? 0);
    if (allowed) return null;
    const ceiling = ceilingSeconds(cell.available, cell.elsewhere);
    return { kind: ceiling > 0 ? 'over' : 'no_free', ceilingSeconds: ceiling };
}

/** One typed cell of the editor: the value loaded when it was first touched and the value now. */
export interface CellEdit {
    member_id: string;
    month: string;
    original: number;
    value: number;
}

/** One cell of the save body (PUT `cells[]`). */
export interface ChangedCell {
    member_id: string;
    month: string;
    planned_seconds: number;
}

/** The key of a cell in the editor's maps. */
export function cellKey(memberId: string, month: string): string {
    return `${memberId}|${month}`;
}

/**
 * The cells to send: those that differ from the loaded value, in edit order. Cells of removed people
 * are left out (the removal clears them on the server).
 */
export function changedCells(
    edits: Readonly<Record<string, CellEdit>>,
    removedMemberIds: readonly string[] = []
): ChangedCell[] {
    const removed = new Set(removedMemberIds);
    return Object.values(edits)
        .filter((edit) => edit.value !== edit.original && !removed.has(edit.member_id))
        .map((edit) => ({
            member_id: edit.member_id,
            month: edit.month,
            planned_seconds: edit.value,
        }));
}

/** The footer's "Unsaved changes: n": changed cells plus removed people. */
export function unsavedCount(
    cells: readonly ChangedCell[],
    removedMemberIds: readonly string[]
): number {
    return cells.length + removedMemberIds.length;
}

/** Sum per window month over every row (`month -> seconds`, a missing month is 0). */
export function monthTotals(
    rows: ReadonlyArray<Readonly<Record<string, number>>>,
    months: readonly string[]
): Record<string, number> {
    const totals: Record<string, number> = {};
    for (const month of months) {
        totals[month] = rows.reduce((sum, row) => sum + (row[month] ?? 0), 0);
    }
    return totals;
}

/** Sum of one row over the window months. */
export function rowTotal(row: Readonly<Record<string, number>>, months: readonly string[]): number {
    return months.reduce((sum, month) => sum + (row[month] ?? 0), 0);
}
