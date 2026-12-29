import axios from 'axios';
import { computed } from 'vue';
import { useQuery } from '@tanstack/vue-query';
import { getCurrentOrganizationId } from '@/utils/useUser';
import { useWorkPlanningProps } from './labels';
import { isNotFound } from './summaryApi';

// Client of the Dashboard card "My assignments" (09-10, GET workPlanning.urls.my_assignments): the
// caller's own projects this month with assigned and logged hours, plus their days off. Every member
// gets the URL through the workPlanning prop (UI-D23); the server resolves the member from the
// session, and placeholders or non-members get a 404 (the card then renders nothing). Hours only: the
// payload has no money key (D-10). Web-group route (session + XSRF) through the global axios.

export interface MyAssignmentProject {
    project_id: string;
    name: string;
    /** The project colour, or null when the payload carries none. */
    color: string | null;
    assigned_seconds: number;
    logged_seconds: number;
}

export interface MyAssignments {
    /** `YYYY-MM-01`, the server's current month. */
    month: string;
    projects: MyAssignmentProject[];
    days_off_count: number;
    /** Hours of the month the person can work; null without a working week or minimum hours. */
    available_seconds: number | null;
    /** The month has days without minimum hours (Phase 10, O-02, O-03). */
    no_minimum: boolean;
    /** Available hours of the working days completed so far; null without a working week. */
    elapsed_seconds: number | null;
    working_days: number;
    elapsed_working_days: number;
    /** Logged this month on projects without an assignment. */
    other_logged_seconds: number | null;
    /** Available hours nobody has assigned; null without a working week. */
    unassigned_seconds: number | null;
    meta: {
        current_month: string | null;
        today: string | null;
    };
}

export interface MyAssignmentTotals {
    assigned_seconds: number;
    logged_seconds: number;
    /** Sum of each row's remaining: hours logged over one project never cover another one. */
    remaining_seconds: number;
}

function isRecord(value: unknown): value is Record<string, unknown> {
    return typeof value === 'object' && value !== null && !Array.isArray(value);
}

function isString(value: unknown): value is string {
    return typeof value === 'string';
}

function seconds(value: unknown): number {
    return typeof value === 'number' && Number.isFinite(value) ? Math.max(0, value) : 0;
}

/** A figure that may be unknown: never read as 0. */
function optionalSeconds(value: unknown): number | null {
    return typeof value === 'number' && Number.isFinite(value) ? Math.max(0, value) : null;
}

const MONTH = /^\d{4}-\d{2}-\d{2}$/;

/** One project row, or null without a project id or name. Unknown figures read as 0. */
export function parseMyAssignmentProject(value: unknown): MyAssignmentProject | null {
    if (!isRecord(value) || !isString(value.project_id) || !isString(value.name)) return null;
    return {
        project_id: value.project_id,
        name: value.name,
        color: isString(value.color) && value.color !== '' ? value.color : null,
        assigned_seconds: seconds(value.assigned_seconds),
        logged_seconds: seconds(value.logged_seconds),
    };
}

/** The whole response body, or null when `data` has no valid month or no project list. */
export function parseMyAssignments(value: unknown): MyAssignments | null {
    if (!isRecord(value) || !isRecord(value.data)) return null;
    const data = value.data;
    if (!isString(data.month) || !MONTH.test(data.month) || !Array.isArray(data.projects)) {
        return null;
    }
    const meta = isRecord(value.meta) ? value.meta : {};
    return {
        month: data.month,
        projects: sortProjects(
            data.projects
                .map(parseMyAssignmentProject)
                .filter((project): project is MyAssignmentProject => project !== null)
        ),
        days_off_count: Math.round(seconds(data.days_off_count)),
        available_seconds: optionalSeconds(data.available_seconds),
        no_minimum: data.no_minimum === true,
        elapsed_seconds: optionalSeconds(data.elapsed_seconds),
        working_days: Math.round(seconds(data.working_days)),
        elapsed_working_days: Math.round(seconds(data.elapsed_working_days)),
        other_logged_seconds: optionalSeconds(data.other_logged_seconds),
        unassigned_seconds: optionalSeconds(data.unassigned_seconds),
        meta: {
            current_month: isString(meta.current_month) ? meta.current_month : null,
            today: isString(meta.today) ? meta.today : null,
        },
    };
}

/** Assigned hours descending, ties by name (case-insensitive), then project id (UI-SPEC Surface 5). */
export function sortProjects(projects: readonly MyAssignmentProject[]): MyAssignmentProject[] {
    return [...projects].sort(
        (a, b) =>
            b.assigned_seconds - a.assigned_seconds ||
            a.name.toLocaleLowerCase().localeCompare(b.name.toLocaleLowerCase()) ||
            a.project_id.localeCompare(b.project_id)
    );
}

/** What is still to log on a project this month: `max(assigned - logged, 0)`. */
export function remainingSeconds(assigned: number, logged: number): number {
    return Math.max(Math.max(0, assigned) - Math.max(0, logged), 0);
}

/** Hours logged beyond the assignment (a soft warning, UI-D16), 0 when within it. */
export function overSeconds(assigned: number, logged: number): number {
    return Math.max(Math.max(0, logged) - Math.max(0, assigned), 0);
}

/**
 * The total row of the card. Time on projects without an assignment counts as logged only: it is
 * assigned to nobody and takes nothing from what remains.
 */
export function totals(
    projects: readonly MyAssignmentProject[],
    otherLogged = 0
): MyAssignmentTotals {
    return projects.reduce<MyAssignmentTotals>(
        (sum, project) => ({
            assigned_seconds: sum.assigned_seconds + project.assigned_seconds,
            logged_seconds: sum.logged_seconds + project.logged_seconds,
            remaining_seconds:
                sum.remaining_seconds +
                remainingSeconds(project.assigned_seconds, project.logged_seconds),
        }),
        { assigned_seconds: 0, logged_seconds: otherLogged, remaining_seconds: 0 }
    );
}

export async function fetchMyAssignments(url: string): Promise<MyAssignments> {
    const response = await axios.get(url);
    const parsed = parseMyAssignments(response.data);
    if (parsed === null) {
        throw new Error('Malformed my assignments payload');
    }
    return parsed;
}

/** Query key of the card; under `['profitability', orgId]`, so days-off saves refresh it. */
export function myAssignmentsQueryKey(organizationId: string | null) {
    return ['profitability', organizationId, 'my-assignments'] as const;
}

/**
 * The caller's assignments this month. Idle unless workPlanning is enabled and carries the URL; a 404
 * is an answer (no access), never retried.
 */
export function useMyAssignmentsQuery() {
    const workPlanning = useWorkPlanningProps();
    const url = computed(() =>
        workPlanning.value.enabled === true
            ? (workPlanning.value.urls?.my_assignments ?? null)
            : null
    );
    const query = useQuery({
        queryKey: computed(() => myAssignmentsQueryKey(getCurrentOrganizationId() ?? null)),
        queryFn: () => fetchMyAssignments(url.value as string),
        enabled: computed(() => url.value !== null),
        retry: (failureCount, error) => !isNotFound(error) && failureCount < 1,
        retryDelay: 300,
        staleTime: 1000 * 30,
    });
    return { ...query, url };
}
