import axios from 'axios';
import { computed, toValue, type MaybeRefOrGetter } from 'vue';
import { keepPreviousData, useQuery } from '@tanstack/vue-query';
import { getCurrentOrganizationId } from '@/utils/useUser';
import type { MonthState } from './closingApi';
import { deviationOf, type Deviation } from './closingMath';
import { useProfitabilityProps } from './labels';
import { isPastMonth } from './monthWindow';

// Client of the Occupancy tab (09-10, GET {organization_url}/views/occupancy?from=YYYY-MM&months=N):
// N months (1, 3, 6 or 12, default 3, owner request 2026-12-03) per person with available, assigned
// and logged hours, plus first-month KPIs. Owner, Admin
// and every project manager (D-09); everybody else gets a 404 and the page never lists the tab.
// Hours only: the payload has no money key and no project list (UI-D18). Web-group route (session +
// XSRF) through the global axios, never the generated API client.

export interface OccupancyMonth {
    /** `YYYY-MM-01`. */
    month: string;
    /** Null when the person has no working week in force in the month, or no minimum hours all of it. */
    available_seconds: number | null;
    /** The month has days without minimum hours: no ceiling, never over (Phase 10, O-02, O-03). */
    no_minimum: boolean;
    assigned_seconds: number;
    /** Null after the server's current month (future months have no logged line). */
    logged_seconds: number | null;
    /** Hours nobody reported: only in ended months the locks apply to, never for a former member. */
    missing_seconds: number | null;
}

/** The closing state of a month, whatever any person closed (so never `closed`). */
export type OccupancyMonthState = Exclude<MonthState, 'closed'>;

/** The Team row figures of one month (UI-D39). */
export interface OccupancyTeam {
    /** `YYYY-MM-01`. */
    month: string;
    /** Current members with available hours; assigned, free and missing cover the same people. */
    available_seconds: number;
    assigned_seconds: number;
    free_seconds: number;
    missing_seconds: number | null;
    /** Everybody in the table, former members included. */
    total_assigned_seconds: number;
    total_logged_seconds: number | null;
}

/** The window lengths the viewer can pick, in months (the server whitelists the same values). */
export const OCCUPANCY_WINDOW_LENGTHS = [1, 3, 6, 12] as const;

export type OccupancyWindowLength = (typeof OCCUPANCY_WINDOW_LENGTHS)[number];

export const DEFAULT_OCCUPANCY_WINDOW_LENGTH: OccupancyWindowLength = 3;

/** localStorage key of the viewer's window length. */
export const OCCUPANCY_WINDOW_STORAGE_KEY = 'profitability.occupancy.months';

/** Whether `value` (a number or its decimal text, as in `?months=` or storage) is 1, 3, 6 or 12. */
export function parseWindowLength(value: unknown): OccupancyWindowLength | null {
    const text = typeof value === 'number' ? String(value) : value;
    if (typeof text !== 'string' || !/^[1-9]\d?$/.test(text)) return null;
    const length = Number(text);
    return (OCCUPANCY_WINDOW_LENGTHS as readonly number[]).includes(length)
        ? (length as OccupancyWindowLength)
        : null;
}

/** The stored window length, or null when storage is unavailable or holds anything else. */
export function readStoredWindowLength(): OccupancyWindowLength | null {
    try {
        return parseWindowLength(window.localStorage.getItem(OCCUPANCY_WINDOW_STORAGE_KEY));
    } catch {
        return null;
    }
}

/** Remembers the viewer's window length; a blocked or full storage is ignored. */
export function storeWindowLength(length: OccupancyWindowLength): void {
    try {
        window.localStorage.setItem(OCCUPANCY_WINDOW_STORAGE_KEY, String(length));
    } catch {
        // Private mode or quota: the choice still holds for this page and in ?months=.
    }
}

export interface OccupancyRow {
    member_id: string;
    name: string;
    is_placeholder: boolean;
    months: OccupancyMonth[];
}

export interface OccupancyKpi {
    available_seconds: number;
    assigned_seconds: number;
    free_seconds: number;
    over_count: number;
}

export interface OccupancyMeta {
    /** `YYYY-MM` of the first visible month. */
    from: string | null;
    /** The visible months, `YYYY-MM-01`. */
    months: string[];
    /** How many months the server built (1, 3, 6 or 12); null when absent. */
    window_months: number | null;
    /** The server's current month (`YYYY-MM-01`); "now" never comes from the browser clock. */
    current_month: string | null;
    today: string | null;
    kpi: OccupancyKpi | null;
    /** By `YYYY-MM-01`; null when no lock applies to the month. */
    month_states: Record<string, OccupancyMonthState | null>;
    team: OccupancyTeam[];
}

export interface Occupancy {
    data: OccupancyRow[];
    meta: OccupancyMeta;
}

function isRecord(value: unknown): value is Record<string, unknown> {
    return typeof value === 'object' && value !== null && !Array.isArray(value);
}

function isString(value: unknown): value is string {
    return typeof value === 'string';
}

function isNumber(value: unknown): value is number {
    return typeof value === 'number' && Number.isFinite(value);
}

function seconds(value: unknown): number {
    return isNumber(value) ? value : 0;
}

function nullableNumber(value: unknown): number | null {
    return isNumber(value) ? value : null;
}

const MONTH = /^\d{4}-\d{2}-\d{2}$/;

function parseMonth(value: unknown): OccupancyMonth | null {
    if (!isRecord(value) || !isString(value.month) || !MONTH.test(value.month)) return null;
    return {
        month: value.month,
        available_seconds: nullableNumber(value.available_seconds),
        no_minimum: value.no_minimum === true,
        assigned_seconds: seconds(value.assigned_seconds),
        logged_seconds: nullableNumber(value.logged_seconds),
        missing_seconds: nullableNumber(value.missing_seconds),
    };
}

function parseMonthStates(value: unknown): Record<string, OccupancyMonthState | null> {
    if (!isRecord(value)) return {};
    return Object.fromEntries(
        Object.entries(value).map(([month, state]) => [
            month,
            state === 'open' || state === 'review' || state === 'final' ? state : null,
        ])
    );
}

function parseTeam(value: unknown): OccupancyTeam | null {
    if (!isRecord(value) || !isString(value.month) || !MONTH.test(value.month)) return null;
    return {
        month: value.month,
        available_seconds: seconds(value.available_seconds),
        assigned_seconds: seconds(value.assigned_seconds),
        free_seconds: seconds(value.free_seconds),
        missing_seconds: nullableNumber(value.missing_seconds),
        total_assigned_seconds: seconds(value.total_assigned_seconds),
        total_logged_seconds: nullableNumber(value.total_logged_seconds),
    };
}

/** One person, or null without a member id or name. Unknown figures stay null, never 0. */
export function parseOccupancyRow(value: unknown): OccupancyRow | null {
    if (!isRecord(value) || !isString(value.member_id) || !isString(value.name)) return null;
    const months = Array.isArray(value.months)
        ? value.months.map(parseMonth).filter((month): month is OccupancyMonth => month !== null)
        : [];
    return {
        member_id: value.member_id,
        name: value.name,
        is_placeholder: value.is_placeholder === true,
        months,
    };
}

function parseKpi(value: unknown): OccupancyKpi | null {
    if (!isRecord(value)) return null;
    return {
        available_seconds: seconds(value.available_seconds),
        assigned_seconds: seconds(value.assigned_seconds),
        free_seconds: seconds(value.free_seconds),
        over_count: seconds(value.over_count),
    };
}

/** The whole response body, or null when `data` is not a list. */
export function parseOccupancy(value: unknown): Occupancy | null {
    if (!isRecord(value) || !Array.isArray(value.data)) return null;
    const rows = value.data
        .map(parseOccupancyRow)
        .filter((row): row is OccupancyRow => row !== null);
    const meta = isRecord(value.meta) ? value.meta : {};
    return {
        data: rows,
        meta: {
            from: isString(meta.from) ? meta.from : null,
            months: Array.isArray(meta.months)
                ? meta.months.filter((month): month is string => isString(month))
                : [],
            window_months: nullableNumber(meta.window_months),
            current_month: isString(meta.current_month) ? meta.current_month : null,
            today: isString(meta.today) ? meta.today : null,
            kpi: parseKpi(meta.kpi),
            month_states: parseMonthStates(meta.month_states),
            team: Array.isArray(meta.team)
                ? meta.team.map(parseTeam).filter((team): team is OccupancyTeam => team !== null)
                : [],
        },
    };
}

/** The query string of one window: `months` always, `from` only when set (else the server's month). */
export function occupancyParams(
    from: string | null,
    months: OccupancyWindowLength
): { from?: string; months: OccupancyWindowLength } {
    return from === null ? { months } : { from, months };
}

export async function fetchOccupancy(
    organizationUrl: string,
    from: string | null,
    months: OccupancyWindowLength = DEFAULT_OCCUPANCY_WINDOW_LENGTH
): Promise<Occupancy> {
    const response = await axios.get(`${organizationUrl}/views/occupancy`, {
        params: occupancyParams(from, months),
    });
    const view = parseOccupancy(response.data);
    if (view === null) {
        throw new Error('Malformed occupancy view');
    }
    return view;
}

/**
 * The Occupancy view for one window (key `['profitability', orgId, 'occupancy', from, months]`; `from`
 * null lets the server start at its current month). The previous window stays on screen while the
 * next one loads (refetch state). Disabled until the shared prop carries the organization URL.
 */
export function useOccupancyQuery(
    from: MaybeRefOrGetter<string | null>,
    months: MaybeRefOrGetter<OccupancyWindowLength> = DEFAULT_OCCUPANCY_WINDOW_LENGTH
) {
    const profitability = useProfitabilityProps();
    const organizationUrl = computed(() => profitability.value.organization_url ?? null);
    return useQuery({
        queryKey: computed(() => [
            'profitability',
            getCurrentOrganizationId() ?? null,
            'occupancy',
            toValue(from),
            toValue(months),
        ]),
        queryFn: () =>
            fetchOccupancy(organizationUrl.value as string, toValue(from), toValue(months)),
        enabled: computed(() => organizationUrl.value !== null),
        placeholderData: keepPreviousData,
        retry: 1,
        retryDelay: 300,
        staleTime: 1000 * 30,
    });
}

export type CellStatusKind = 'no_week' | 'no_minimum' | 'none' | 'full' | 'free' | 'over';

export interface CellStatus {
    kind: CellStatusKind;
    /** Free seconds for `free`, seconds over for `over`, 0 otherwise. */
    seconds: number;
}

/**
 * The status line of one cell (UI-SPEC Surface 2). Exact seconds, like the server's free-hours check:
 * no working week -> `no_week`; nothing available and nothing assigned -> `none`; assigned above
 * available -> `over`; equal -> `full`; else `free`. A month with days without minimum hours has no limit:
 * where another month would read no week, none, full or over, it reads `no_minimum` (O-02, O-03).
 */
export function cellStatus(
    available: number | null,
    assigned: number,
    noMinimum = false
): CellStatus {
    const assignedSeconds = Math.max(0, assigned);
    if (noMinimum && assignedSeconds >= (available ?? 0)) return { kind: 'no_minimum', seconds: 0 };
    if (available === null) return { kind: 'no_week', seconds: 0 };
    if (available <= 0 && assignedSeconds === 0) return { kind: 'none', seconds: 0 };
    if (assignedSeconds > available) return { kind: 'over', seconds: assignedSeconds - available };
    if (assignedSeconds === available) return { kind: 'full', seconds: 0 };
    return { kind: 'free', seconds: available - assignedSeconds };
}

/**
 * The assigned share of the available hours, or null when nothing is available. The Team row passes its
 * totals, so its share is a weighted average and never a mean of percentages (UI-D39).
 */
export function assignedShare(available: number | null, assigned: number): number | null {
    return available !== null && available > 0 ? assigned / available : null;
}

/** Whether `month` has passed; without the server's current month nothing has. */
function hasPassed(month: string, currentMonth: string | null): boolean {
    return currentMonth !== null && isPastMonth(month, currentMonth);
}

/** How a past month went against its plan: logged against assigned. */
export function pastDeviation(cell: OccupancyMonth): Deviation {
    return deviationOf(cell.assigned_seconds, cell.logged_seconds ?? 0);
}

/**
 * How many of the row's months are over capacity (the row flag's `:n`). Past months no longer count:
 * nothing can be reassigned there. Nor do months with days without minimum hours.
 */
export function overMonthCount(row: OccupancyRow, currentMonth: string | null = null): number {
    return row.months.filter(
        (month) =>
            !hasPassed(month.month, currentMonth) &&
            cellStatus(month.available_seconds, month.assigned_seconds, month.no_minimum).kind ===
                'over'
    ).length;
}

/**
 * The free-hours sort key of one cell: available minus assigned (negative when over), null without a
 * working week (or without the month), so those people sort last.
 */
export function freeForSort(cell: OccupancyMonth | null | undefined): number | null {
    if (!cell || cell.available_seconds === null) return null;
    return cell.available_seconds - cell.assigned_seconds;
}

/**
 * The deviation sort key of one past cell: positive above plan, negative below, 0 when the cell reads
 * "As planned", null without the month.
 */
function deviationForSort(cell: OccupancyMonth | undefined): number | null {
    if (!cell) return null;
    const { kind, seconds: distance } = pastDeviation(cell);
    if (kind === 'match') return 0;
    return kind === 'over' ? distance : -distance;
}

/** The table order: name ascending (default) or one visible month, the largest figure first. */
export type OccupancySort = { by: 'name' } | { by: 'month'; month: string };

function byName(a: OccupancyRow, b: OccupancyRow): number {
    const names = a.name.toLocaleLowerCase().localeCompare(b.name.toLocaleLowerCase());
    if (names !== 0) return names;
    // Same name: the member id keeps the order stable whatever order the server sent.
    return a.member_id < b.member_id ? -1 : a.member_id > b.member_id ? 1 : 0;
}

/**
 * A sorted copy of the rows. By a current or coming month: free hours descending (an over-allocated
 * person has negative free hours, so sorts after everybody with free hours), people without a working
 * week that month last. By a past month (before `currentMonth`): deviation from the plan, highest above
 * plan first. Ties by name. Never mutates the input.
 */
export function sortRows(
    rows: readonly OccupancyRow[],
    sort: OccupancySort,
    currentMonth: string | null = null
): OccupancyRow[] {
    const sorted = [...rows];
    if (sort.by === 'name') return sorted.sort(byName);
    const key = sort.month.slice(0, 7);
    const figure = hasPassed(sort.month, currentMonth) ? deviationForSort : freeForSort;
    const of = (row: OccupancyRow) =>
        figure(row.months.find((cell) => cell.month.slice(0, 7) === key));
    return sorted.sort((a, b) => {
        const figureA = of(a);
        const figureB = of(b);
        if (figureA === null && figureB !== null) return 1;
        if (figureB === null && figureA !== null) return -1;
        if (figureA !== null && figureB !== null && figureA !== figureB) return figureB - figureA;
        return byName(a, b);
    });
}
