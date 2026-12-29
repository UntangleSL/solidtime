import axios from 'axios';
import { computed, toValue, type MaybeRefOrGetter } from 'vue';
import { keepPreviousData, useMutation, useQuery } from '@tanstack/vue-query';
import { getCurrentOrganizationId } from '@/utils/useUser';
import { useProfitabilityProps } from './labels';
import { isNotFound } from './summaryApi';
import { validationErrors } from './contractsApi';
import { cellKey } from './assignmentsMath';

// One person's assignments across projects (owner request 2026-12-03, PEOP-01, PEOP-02, PEOP-05): the
// panel the Occupancy tab opens when a person's name is clicked. Six months of planned hours per
// project, the person's available and total assigned hours per month, a bare total for projects the
// caller cannot see (DC-1) and the projects the caller may add. A web-group fork route (session cookie
// + XSRF) reached through the global axios, never the generated API client. The server decides who may
// read or edit (404 otherwise) and re-checks every saved cell; nothing here is a boundary.

export { isNotFound };

/** The person's figures for one month across every project. */
export interface PersonMonth {
    /** null = no working week in force (counts as 0 available, D-12). */
    available_seconds: number | null;
    /** The month has days without minimum hours: no ceiling, never over (Phase 10, O-02, O-03). */
    no_minimum: boolean;
    /** The person's total on every project, the hidden ones included. */
    assigned_seconds: number;
}

/** One project the caller can see on which the person has hours (window or from the current month on). */
export interface PersonProjectRow {
    project_id: string;
    name: string;
    color: string;
    client_name: string | null;
    is_archived: boolean;
    /** Owner/Admin, or the project manager of this project (D-03). */
    can_edit: boolean;
    /** `YYYY-MM-01` -> seconds; a month without a row is absent. */
    months: Record<string, number>;
}

/** A project the caller may allocate that is not yet a row (archived ones included, D-15). */
export interface AssignableProject {
    project_id: string;
    name: string;
    color: string;
    client_name: string | null;
    is_archived: boolean;
}

export interface PersonAssignmentsData {
    member_id: string;
    name: string;
    months: Record<string, PersonMonth>;
    projects: PersonProjectRow[];
    /** `YYYY-MM-01` -> seconds on projects the caller cannot see, never named (DC-1). */
    other_months: Record<string, number>;
    /** Active projects first, then archived ones (the server's order). */
    assignable_projects: AssignableProject[];
}

export interface PersonAssignmentsMeta {
    /** `YYYY-MM` of the window start. */
    from: string;
    /** The six window months as `YYYY-MM-01`. */
    months: string[];
    /** The server's current month (`YYYY-MM-01`): decides "this month" and "past" (never the browser). */
    current_month: string;
    today: string;
}

export interface PersonAssignmentsPayload {
    data: PersonAssignmentsData;
    meta: PersonAssignmentsMeta;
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

// An empty map arrives as `{}` (or `[]` from an older serializer): both read as empty. Non-numeric
// values are dropped rather than shown as 0.
function parseSeconds(value: unknown): Record<string, number> {
    const months: Record<string, number> = {};
    if (!isRecord(value)) return months;
    for (const [month, seconds] of Object.entries(value)) {
        if (isNumber(seconds)) months[month] = seconds;
    }
    return months;
}

function parsePersonMonths(value: unknown): Record<string, PersonMonth> {
    const months: Record<string, PersonMonth> = {};
    if (!isRecord(value)) return months;
    for (const [month, entry] of Object.entries(value)) {
        if (!isRecord(entry)) continue;
        months[month] = {
            available_seconds: isNumber(entry.available_seconds) ? entry.available_seconds : null,
            no_minimum: entry.no_minimum === true,
            assigned_seconds: isNumber(entry.assigned_seconds) ? entry.assigned_seconds : 0,
        };
    }
    return months;
}

function parseAssignable(value: unknown): AssignableProject | null {
    if (!isRecord(value) || !isString(value.project_id) || !isString(value.name)) return null;
    return {
        project_id: value.project_id,
        name: value.name,
        color: isString(value.color) ? value.color : '',
        client_name: isString(value.client_name) ? value.client_name : null,
        is_archived: value.is_archived === true,
    };
}

function parseProject(value: unknown): PersonProjectRow | null {
    const project = parseAssignable(value);
    if (project === null || !isRecord(value)) return null;
    return {
        ...project,
        can_edit: value.can_edit === true,
        months: parseSeconds(value.months),
    };
}

function parseMeta(value: unknown): PersonAssignmentsMeta | null {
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

/** The whole JSON body (`{ data, meta }`) of the person endpoint, or null when malformed. */
export function parsePersonAssignments(value: unknown): PersonAssignmentsPayload | null {
    if (!isRecord(value) || !isRecord(value.data)) return null;
    const meta = parseMeta(value.meta);
    if (meta === null) return null;
    const data = value.data;
    if (!isString(data.member_id) || !isString(data.name)) return null;
    return {
        data: {
            member_id: data.member_id,
            name: data.name,
            months: parsePersonMonths(data.months),
            projects: (Array.isArray(data.projects) ? data.projects : [])
                .map(parseProject)
                .filter((project): project is PersonProjectRow => project !== null),
            other_months: parseSeconds(data.other_months),
            assignable_projects: (Array.isArray(data.assignable_projects)
                ? data.assignable_projects
                : []
            )
                .map(parseAssignable)
                .filter((project): project is AssignableProject => project !== null),
        },
        meta,
    };
}

/** The person endpoint under the organization URL. */
export function personAssignmentsUrl(organizationUrl: string, memberId: string): string {
    return `${organizationUrl}/people/${memberId}/assignments`;
}

/** GET <person url>?from=YYYY-MM (no `from`: the server's current month). */
export async function fetchPersonAssignments(url: string, from?: string | null) {
    const response = await axios.get(url, { params: from ? { from } : undefined });
    const payload = parsePersonAssignments(response.data);
    if (payload === null) {
        throw new Error('Malformed person assignments payload');
    }
    return payload;
}

/**
 * One person's assignments for the window starting at `from` (key
 * `['profitability', orgId, 'person-assignments', memberId, from]`, inside the profitability prefix so
 * every profitability save refreshes it). Disabled without the organization URL or a member.
 */
export function usePersonAssignmentsQuery(
    memberId: MaybeRefOrGetter<string | null | undefined>,
    from: MaybeRefOrGetter<string | null | undefined>
) {
    const profitability = useProfitabilityProps();
    const url = computed(() => {
        const organizationUrl = profitability.value.organization_url ?? null;
        const member = toValue(memberId);
        return organizationUrl && member ? personAssignmentsUrl(organizationUrl, member) : null;
    });
    return useQuery({
        queryKey: computed(() => [
            'profitability',
            getCurrentOrganizationId() ?? null,
            'person-assignments',
            toValue(memberId) ?? null,
            toValue(from) ?? null,
        ]),
        queryFn: () => fetchPersonAssignments(url.value as string, toValue(from)),
        enabled: computed(() => url.value !== null),
        // A 404 is an answer (nothing to show), not a failure worth retrying.
        retry: (failureCount, error) => !isNotFound(error) && failureCount < 1,
        retryDelay: 300,
        staleTime: 1000 * 30,
        // Moving the window keeps the shown months until the next ones arrive (no layout jump).
        placeholderData: keepPreviousData,
    });
}

/** One typed cell of the panel: the value loaded when it was first touched and the value now. */
export interface PersonCellEdit {
    project_id: string;
    month: string;
    original: number;
    value: number;
}

/** One cell of the save body (PUT `cells[]`). */
export interface PersonChangedCell {
    project_id: string;
    month: string;
    planned_seconds: number;
}

/** The save body: only the changed cells and the removed projects. */
export interface SavePersonAssignmentsBody {
    cells: PersonChangedCell[];
    removed_project_ids: string[];
}

/**
 * The cells to send: those that differ from the loaded value, in edit order. Cells of removed projects
 * are left out (the removal clears them on the server).
 */
export function changedProjectCells(
    edits: Readonly<Record<string, PersonCellEdit>>,
    removedProjectIds: readonly string[] = []
): PersonChangedCell[] {
    const removed = new Set(removedProjectIds);
    return Object.values(edits)
        .filter((edit) => edit.value !== edit.original && !removed.has(edit.project_id))
        .map((edit) => ({
            project_id: edit.project_id,
            month: edit.month,
            planned_seconds: edit.value,
        }));
}

/** PUT <person url>, 204 on success, 422 with errors keyed `cells.{i}.*` otherwise. */
export async function savePersonAssignments(
    url: string,
    body: SavePersonAssignmentsBody
): Promise<void> {
    await axios.put(url, body);
}

/** The batched save of the panel; the panel refreshes the profitability queries itself. */
export function useSavePersonAssignments() {
    return useMutation({
        mutationFn: (input: { url: string; body: SavePersonAssignmentsBody }) =>
            savePersonAssignments(input.url, input.body),
    });
}

export interface PersonSaveErrors {
    /** `cellKey(project_id, month)` -> the server's message for that cell. */
    cells: Record<string, string>;
    /** A message that belongs to no cell (`cells`, `removed_project_ids`, `message`), if any. */
    general: string | null;
}

const CELL_ERROR = /^cells\.(\d+)\.(planned_seconds|month|project_id)$/;

/**
 * The 422 messages of a save, mapped back to the cells that were sent (`cells.{i}.*` -> the i-th sent
 * cell), or null for any other failure (transport, 5xx, 404), which the panel reports with a toast.
 */
export function personCellErrorsFrom422(
    error: unknown,
    sentCells: readonly PersonChangedCell[]
): PersonSaveErrors | null {
    const fields = validationErrors(error);
    if (fields === null) return null;
    const cells: Record<string, string> = {};
    let general: string | null = null;
    for (const [field, message] of Object.entries(fields)) {
        const match = CELL_ERROR.exec(field);
        const cell = match ? sentCells[Number(match[1])] : undefined;
        if (cell) {
            const key = cellKey(cell.project_id, cell.month);
            cells[key] ??= message;
        } else {
            general ??= message;
        }
    }
    return { cells, general };
}
