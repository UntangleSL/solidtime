import axios from 'axios';
import { computed, toValue, type MaybeRefOrGetter } from 'vue';
import { keepPreviousData, useMutation, useQuery } from '@tanstack/vue-query';
import { getCurrentOrganizationId } from '@/utils/useUser';
import { isNotFound } from './summaryApi';
import { validationErrors } from './contractsApi';
import { cellKey, type ChangedCell } from './assignmentsMath';

// The project's team assignments (09-08, PEOP-01, PEOP-02): six months of planned hours per person,
// every candidate's availability and the project's monthly plan. A web-group fork route (session
// cookie + XSRF) reached through the global axios, never the generated API client. The server decides
// who may read or edit (404 otherwise) and re-checks every saved cell; nothing here is a boundary.

export { isNotFound };

/** One person with at least one allocation on the project: this project's seconds per window month. */
export interface AssignmentPerson {
    member_id: string;
    name: string;
    is_placeholder: boolean;
    /** `YYYY-MM-01` -> seconds; a month without a row is absent. */
    months: Record<string, number>;
}

export interface CandidateMonth {
    /** null = no working week in force (counts as 0 available, D-12). */
    available_seconds: number | null;
    /** The month has days without minimum hours: no ceiling, never over (Phase 10, O-02, O-03). */
    no_minimum: boolean;
    /** The person's allocations on every other project for the month. */
    assigned_elsewhere_seconds: number;
}

/** A member who may be assigned (never a placeholder, D-01). */
export interface AssignmentCandidate {
    member_id: string;
    name: string;
    months: Record<string, CandidateMonth>;
}

export interface AssignmentsData {
    can_edit: boolean;
    people: AssignmentPerson[];
    candidates: AssignmentCandidate[];
    /** `YYYY-MM-01` -> the project's planned seconds, null for a month without a plan. */
    planned: Record<string, number | null>;
}

export interface AssignmentsMeta {
    /** `YYYY-MM` of the window start. */
    from: string;
    /** The six window months as `YYYY-MM-01`. */
    months: string[];
    /** The server's current month (`YYYY-MM-01`): decides "this month" and "past" (never the browser). */
    current_month: string;
    today: string;
}

export interface AssignmentsPayload {
    data: AssignmentsData;
    meta: AssignmentsMeta;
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

// A person with no row in the window arrives as `{}` (or `[]` from an older serializer): both are an
// empty map. Non-numeric values are dropped rather than shown as 0.
function parseSeconds(value: unknown): Record<string, number> {
    const months: Record<string, number> = {};
    if (!isRecord(value)) return months;
    for (const [month, seconds] of Object.entries(value)) {
        if (isNumber(seconds)) months[month] = seconds;
    }
    return months;
}

function parsePerson(value: unknown): AssignmentPerson | null {
    if (!isRecord(value) || !isString(value.member_id) || !isString(value.name)) return null;
    return {
        member_id: value.member_id,
        name: value.name,
        is_placeholder: value.is_placeholder === true,
        months: parseSeconds(value.months),
    };
}

function parseCandidateMonths(value: unknown): Record<string, CandidateMonth> {
    const months: Record<string, CandidateMonth> = {};
    if (!isRecord(value)) return months;
    for (const [month, entry] of Object.entries(value)) {
        if (!isRecord(entry)) continue;
        months[month] = {
            available_seconds: isNumber(entry.available_seconds) ? entry.available_seconds : null,
            no_minimum: entry.no_minimum === true,
            assigned_elsewhere_seconds: isNumber(entry.assigned_elsewhere_seconds)
                ? entry.assigned_elsewhere_seconds
                : 0,
        };
    }
    return months;
}

function parseCandidate(value: unknown): AssignmentCandidate | null {
    if (!isRecord(value) || !isString(value.member_id) || !isString(value.name)) return null;
    return {
        member_id: value.member_id,
        name: value.name,
        months: parseCandidateMonths(value.months),
    };
}

function parsePlanned(value: unknown): Record<string, number | null> {
    const planned: Record<string, number | null> = {};
    if (!isRecord(value)) return planned;
    for (const [month, seconds] of Object.entries(value)) {
        planned[month] = isNumber(seconds) ? seconds : null;
    }
    return planned;
}

function parseMeta(value: unknown): AssignmentsMeta | null {
    if (
        !isRecord(value) ||
        !isString(value.from) ||
        !isString(value.current_month) ||
        !Array.isArray(value.months)
    ) {
        return null;
    }
    return {
        from: value.from,
        months: value.months.filter(isString),
        current_month: value.current_month,
        today: isString(value.today) ? value.today : value.current_month,
    };
}

/** The whole JSON body (`{ data, meta }`) of the assignments endpoint, or null when malformed. */
export function parseAssignments(value: unknown): AssignmentsPayload | null {
    if (!isRecord(value) || !isRecord(value.data)) return null;
    const meta = parseMeta(value.meta);
    if (meta === null) return null;
    const data = value.data;
    return {
        data: {
            can_edit: data.can_edit === true,
            people: (Array.isArray(data.people) ? data.people : [])
                .map(parsePerson)
                .filter((person): person is AssignmentPerson => person !== null),
            candidates: (Array.isArray(data.candidates) ? data.candidates : [])
                .map(parseCandidate)
                .filter((candidate): candidate is AssignmentCandidate => candidate !== null),
            planned: parsePlanned(data.planned),
        },
        meta,
    };
}

/** GET <assignments_url>?from=YYYY-MM (no `from`: the server's current month). */
export async function fetchAssignments(url: string, from?: string | null) {
    const response = await axios.get(url, { params: from ? { from } : undefined });
    const payload = parseAssignments(response.data);
    if (payload === null) {
        throw new Error('Malformed assignments payload');
    }
    return payload;
}

/**
 * The assignments of one project for the window starting at `from` (UI-D27 key
 * `['profitability', orgId, 'assignments', projectId, from]`, so every profitability save refreshes
 * it). Disabled without a URL: the server shares it only with scopes that may edit the project's
 * allocations (D-03), so no request leaves otherwise.
 */
export function useProjectAssignmentsQuery(
    url: MaybeRefOrGetter<string | null | undefined>,
    projectId: MaybeRefOrGetter<string>,
    from: MaybeRefOrGetter<string | null | undefined>
) {
    return useQuery({
        queryKey: computed(() => [
            'profitability',
            getCurrentOrganizationId() ?? null,
            'assignments',
            toValue(projectId),
            toValue(from) ?? null,
        ]),
        queryFn: () => fetchAssignments(toValue(url) as string, toValue(from)),
        enabled: computed(() => Boolean(toValue(url))),
        // A 404 is an answer (nothing to show), not a failure worth retrying.
        retry: (failureCount, error) => !isNotFound(error) && failureCount < 1,
        retryDelay: 300,
        staleTime: 1000 * 30,
        // Moving the window keeps the shown months until the next ones arrive (no layout jump).
        placeholderData: keepPreviousData,
    });
}

/** The save body (PUT `<assignments_url>`): only the changed cells and the removed people. */
export interface SaveAssignmentsBody {
    cells: ChangedCell[];
    removed_member_ids: string[];
}

/** PUT <assignments_url>, 204 on success, 422 with errors keyed `cells.{i}.*` otherwise. */
export async function saveAssignments(url: string, body: SaveAssignmentsBody): Promise<void> {
    await axios.put(url, body);
}

/** The batched save of the card (UI-D26); the card refreshes the profitability queries itself. */
export function useSaveAssignments() {
    return useMutation({
        mutationFn: (input: { url: string; body: SaveAssignmentsBody }) =>
            saveAssignments(input.url, input.body),
    });
}

export interface SaveErrors {
    /** `cellKey(member_id, month)` -> the server's message for that cell. */
    cells: Record<string, string>;
    /** A message that belongs to no cell (`cells`, `removed_member_ids`, `message`), if any. */
    general: string | null;
}

const CELL_ERROR = /^cells\.(\d+)\.(planned_seconds|month|member_id)$/;

/**
 * The 422 messages of a save, mapped back to the cells that were sent (`cells.{i}.*` -> the i-th sent
 * cell), or null for any other failure (transport, 5xx, 404), which the card reports with a toast.
 */
export function cellErrorsFrom422(
    error: unknown,
    sentCells: readonly ChangedCell[]
): SaveErrors | null {
    const fields = validationErrors(error);
    if (fields === null) return null;
    const cells: Record<string, string> = {};
    let general: string | null = null;
    for (const [field, message] of Object.entries(fields)) {
        const match = CELL_ERROR.exec(field);
        const cell = match ? sentCells[Number(match[1])] : undefined;
        if (cell) {
            const key = cellKey(cell.member_id, cell.month);
            cells[key] ??= message;
        } else {
            general ??= message;
        }
    }
    return { cells, general };
}
