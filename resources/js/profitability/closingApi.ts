import axios from 'axios';
import { computed, toValue, type MaybeRefOrGetter } from 'vue';
import { useMutation, useQuery, useQueryClient } from '@tanstack/vue-query';
import dayjs from 'dayjs';
import { getCurrentOrganizationId } from '@/utils/useUser';
import { useWorkPlanningProps } from './labels';
import { isNotFound } from './summaryApi';

// Client of the caller's own months (09.1-02, under GET workPlanning.urls.my_months): the ended
// months that are not final and the current one, one month with what to check before closing it,
// closing and reopening, and the month's entries with moving them to another project (09.1-03). The
// server derives every state and deadline and re-checks every write; the client only displays them
// and never compares a date with its own clock. Hours only, never money.

export { showsHours } from './closingMath';

export type MonthState = 'open' | 'closed' | 'review' | 'final';

export interface MonthRow {
    /** `YYYY-MM-01`. */
    month: string;
    state: MonthState;
    /** `YYYY-MM-DD`, the last day on which the person can close or reopen the month. */
    closes_on: string;
    /** `YYYY-MM-DD`, the last day on which hours can move between projects. */
    review_ends_on: string;
    /** Null without a working week, or without minimum hours the whole month. */
    available_seconds: number | null;
    /** The month has days without minimum hours (Phase 10, O-02, O-03). */
    no_minimum: boolean;
    logged_seconds: number;
    /** Null without a working week, or without minimum hours the whole month. */
    missing_seconds: number | null;
}

export interface MonthsMeta {
    current_month: string | null;
    today: string | null;
    /** False for Owner and Admin: closing locks nothing for them. */
    locks_apply: boolean;
}

export interface MyMonths {
    /** In the server's display order; never a final month. */
    ended: MonthRow[];
    /** Null when no lock applies to the current month. */
    current: MonthRow | null;
    meta: MonthsMeta;
}

/** A finished entry of the month without a project. */
export interface MonthEntry {
    id: string;
    date: string;
    description: string;
    seconds: number;
}

export interface MonthDetail extends MonthRow {
    without_project: { seconds: number; entries: MonthEntry[] };
    working_days_left: number;
    timer_running: boolean;
    locks_apply: boolean;
}

export interface MoveProject {
    id: string;
    name: string;
    color: string | null;
}

/** A finished entry of the month that can move to another project. */
export interface MoveEntry {
    id: string;
    date: string;
    description: string;
    project: MoveProject | null;
    seconds: number;
}

export interface MoveTask {
    id: string;
    name: string;
}

/** A project the server allows to move time to, with its open tasks. */
export interface MoveTarget extends MoveProject {
    tasks: MoveTask[];
}

export interface MonthEntries {
    /** `YYYY-MM-01`. */
    month: string;
    state: MonthState;
    review_ends_on: string;
    /** All finished time of the month, with or without a project. */
    recorded_seconds: number;
    /** Null without a working week. */
    available_seconds: number | null;
    logged_seconds: number;
    /** Oldest first. */
    entries: MoveEntry[];
    targets: MoveTarget[];
}

export interface MoveHoursBody {
    entry_ids: string[];
    project_id: string;
    task_id?: string;
    /** Only with one id: how much of that entry moves. Left out to move whole entries. */
    seconds?: number;
}

function isRecord(value: unknown): value is Record<string, unknown> {
    return typeof value === 'object' && value !== null && !Array.isArray(value);
}

function isString(value: unknown): value is string {
    return typeof value === 'string';
}

const DATE = /^\d{4}-\d{2}-\d{2}$/;

function isDate(value: unknown): value is string {
    return isString(value) && DATE.test(value);
}

function isMonthState(value: unknown): value is MonthState {
    return value === 'open' || value === 'closed' || value === 'review' || value === 'final';
}

/** A figure that may be unknown: never read as 0. */
function optionalSeconds(value: unknown): number | null {
    return typeof value === 'number' && Number.isFinite(value) ? Math.max(0, value) : null;
}

/** One month, or null without its month, state, both dates and logged time. */
export function parseMonthRow(value: unknown): MonthRow | null {
    if (!isRecord(value)) return null;
    const logged = optionalSeconds(value.logged_seconds);
    if (
        !isDate(value.month) ||
        !isMonthState(value.state) ||
        !isDate(value.closes_on) ||
        !isDate(value.review_ends_on) ||
        logged === null
    ) {
        return null;
    }
    return {
        month: value.month,
        state: value.state,
        closes_on: value.closes_on,
        review_ends_on: value.review_ends_on,
        available_seconds: optionalSeconds(value.available_seconds),
        no_minimum: value.no_minimum === true,
        logged_seconds: logged,
        missing_seconds: optionalSeconds(value.missing_seconds),
    };
}

function parseMeta(value: unknown): MonthsMeta {
    const meta = isRecord(value) ? value : {};
    return {
        current_month: isDate(meta.current_month) ? meta.current_month : null,
        today: isDate(meta.today) ? meta.today : null,
        locks_apply: meta.locks_apply !== false,
    };
}

/** The list body, or null without a list of ended months. */
export function parseMyMonths(value: unknown): MyMonths | null {
    if (!isRecord(value) || !isRecord(value.data) || !Array.isArray(value.data.ended)) return null;
    const current = parseMonthRow(value.data.current);
    return {
        ended: value.data.ended
            .map(parseMonthRow)
            .filter((row): row is MonthRow => row !== null && row.state !== 'final'),
        current: current?.state === 'final' ? null : current,
        meta: parseMeta(value.meta),
    };
}

function parseMonthEntry(value: unknown): MonthEntry | null {
    if (!isRecord(value) || !isString(value.id) || !isDate(value.date)) return null;
    return {
        id: value.id,
        date: value.date,
        description: isString(value.description) ? value.description : '',
        seconds: optionalSeconds(value.seconds) ?? 0,
    };
}

/** The body of one month, or null when the month itself is malformed. */
export function parseMonthDetail(value: unknown): MonthDetail | null {
    if (!isRecord(value) || !isRecord(value.data)) return null;
    const row = parseMonthRow(value.data);
    if (row === null) return null;
    const data = value.data;
    const withoutProject = isRecord(data.without_project) ? data.without_project : {};
    const entries = Array.isArray(withoutProject.entries) ? withoutProject.entries : [];
    return {
        ...row,
        without_project: {
            seconds: optionalSeconds(withoutProject.seconds) ?? 0,
            entries: entries
                .map(parseMonthEntry)
                .filter((entry): entry is MonthEntry => entry !== null),
        },
        working_days_left: Math.round(optionalSeconds(data.working_days_left) ?? 0),
        timer_running: data.timer_running === true,
        locks_apply: parseMeta(value.meta).locks_apply,
    };
}

function parseMoveProject(value: unknown): MoveProject | null {
    if (!isRecord(value) || !isString(value.id) || !isString(value.name)) return null;
    return { id: value.id, name: value.name, color: isString(value.color) ? value.color : null };
}

function parseMoveEntry(value: unknown): MoveEntry | null {
    const entry = parseMonthEntry(value);
    if (entry === null || !isRecord(value)) return null;
    return { ...entry, project: parseMoveProject(value.project) };
}

function parseMoveTask(value: unknown): MoveTask | null {
    if (!isRecord(value) || !isString(value.id) || !isString(value.name)) return null;
    return { id: value.id, name: value.name };
}

function parseMoveTarget(value: unknown): MoveTarget | null {
    const project = parseMoveProject(value);
    if (project === null || !isRecord(value)) return null;
    const tasks = Array.isArray(value.tasks) ? value.tasks : [];
    return {
        ...project,
        tasks: tasks.map(parseMoveTask).filter((task): task is MoveTask => task !== null),
    };
}

/** The entries of one month, or null without its month, state, deadline, totals and lists. */
export function parseMonthEntries(value: unknown): MonthEntries | null {
    if (!isRecord(value) || !isRecord(value.data)) return null;
    const data = value.data;
    const recorded = optionalSeconds(data.recorded_seconds);
    const logged = optionalSeconds(data.logged_seconds);
    if (
        !isDate(data.month) ||
        !isMonthState(data.state) ||
        !isDate(data.review_ends_on) ||
        recorded === null ||
        logged === null ||
        !Array.isArray(data.entries) ||
        !Array.isArray(data.targets)
    ) {
        return null;
    }
    return {
        month: data.month,
        state: data.state,
        review_ends_on: data.review_ends_on,
        recorded_seconds: recorded,
        available_seconds: optionalSeconds(data.available_seconds),
        logged_seconds: logged,
        entries: data.entries
            .map(parseMoveEntry)
            .filter((entry): entry is MoveEntry => entry !== null),
        targets: data.targets
            .map(parseMoveTarget)
            .filter((target): target is MoveTarget => target !== null),
    };
}

/** A deadline of the server, `D MMM YYYY`. */
export function formatDeadline(isoDate: string): string {
    return dayjs(isoDate.slice(0, 10)).format('D MMM YYYY');
}

/** `<my_months>/YYYY-MM` for a month given as `YYYY-MM-01`. */
function monthUrl(url: string | null, month: string): string {
    if (url === null) throw new Error('No months URL');
    return `${url}/${encodeURIComponent(month.slice(0, 7))}`;
}

export async function fetchMyMonths(url: string): Promise<MyMonths> {
    const response = await axios.get(url);
    const parsed = parseMyMonths(response.data);
    if (parsed === null) {
        throw new Error('Malformed my months payload');
    }
    return parsed;
}

export async function fetchMonthDetail(url: string, month: string): Promise<MonthDetail> {
    const response = await axios.get(monthUrl(url, month));
    const parsed = parseMonthDetail(response.data);
    if (parsed === null) {
        throw new Error('Malformed month payload');
    }
    return parsed;
}

export async function closeMonth(url: string | null, month: string): Promise<void> {
    await axios.post(`${monthUrl(url, month)}/close`);
}

export async function reopenMonth(url: string | null, month: string): Promise<void> {
    await axios.delete(`${monthUrl(url, month)}/close`);
}

export async function fetchMonthEntries(url: string, month: string): Promise<MonthEntries> {
    const response = await axios.get(`${monthUrl(url, month)}/entries`);
    const parsed = parseMonthEntries(response.data);
    if (parsed === null) {
        throw new Error('Malformed month entries payload');
    }
    return parsed;
}

/** All listed entries move, or none of them. */
export async function moveHours(
    url: string | null,
    month: string,
    body: MoveHoursBody
): Promise<void> {
    await axios.post(`${monthUrl(url, month)}/move`, body);
}

/** Under `['profitability', orgId]`, so days-off saves refresh the missing hours. */
export function myMonthsQueryKey(organizationId: string | null) {
    return ['profitability', organizationId, 'my-months'] as const;
}

export function monthDetailQueryKey(organizationId: string | null, month: string | null) {
    return [...myMonthsQueryKey(organizationId), month] as const;
}

export function monthEntriesQueryKey(organizationId: string | null, month: string | null) {
    return ['profitability', organizationId, 'month-entries', month] as const;
}

function useMyMonthsUrl() {
    const workPlanning = useWorkPlanningProps();
    return computed(() =>
        workPlanning.value.enabled === true ? (workPlanning.value.urls?.my_months ?? null) : null
    );
}

function retry(failureCount: number, error: unknown): boolean {
    return !isNotFound(error) && failureCount < 1;
}

/** The caller's months. Idle without the URL; a 404 is an answer (no access), never retried. */
export function useMyMonthsQuery() {
    const url = useMyMonthsUrl();
    const query = useQuery({
        queryKey: computed(() => myMonthsQueryKey(getCurrentOrganizationId() ?? null)),
        queryFn: () => fetchMyMonths(url.value as string),
        enabled: computed(() => url.value !== null),
        retry,
        retryDelay: 300,
        staleTime: 1000 * 30,
    });
    return { ...query, url };
}

/** One month, always refetched when asked for, so it includes time logged seconds ago. */
export function useMonthDetailQuery(
    month: MaybeRefOrGetter<string | null>,
    enabled: MaybeRefOrGetter<boolean>
) {
    const url = useMyMonthsUrl();
    return useQuery({
        queryKey: computed(() =>
            monthDetailQueryKey(getCurrentOrganizationId() ?? null, toValue(month))
        ),
        queryFn: () => fetchMonthDetail(url.value as string, toValue(month) as string),
        enabled: computed(() => url.value !== null && toValue(month) !== null && toValue(enabled)),
        retry,
        retryDelay: 300,
        staleTime: 0,
    });
}

/**
 * Close and reopen. Both refetch everything under `['profitability', orgId]` when they settle: a
 * refusal means the shown month is out of date too. The mutation resolves after the refetches.
 */
function useMonthMutation(mutate: (url: string | null, month: string) => Promise<void>) {
    const url = useMyMonthsUrl();
    const queryClient = useQueryClient();
    return useMutation({
        mutationFn: (month: string) => mutate(url.value, month),
        onSettled: () =>
            queryClient.invalidateQueries({
                queryKey: ['profitability', getCurrentOrganizationId() ?? null],
            }),
    });
}

export function useCloseMonth() {
    return useMonthMutation(closeMonth);
}

export function useReopenMonth() {
    return useMonthMutation(reopenMonth);
}

/** The movable entries of one month, refetched whenever they are asked for. */
export function useMonthEntriesQuery(
    month: MaybeRefOrGetter<string | null>,
    enabled: MaybeRefOrGetter<boolean>
) {
    const url = useMyMonthsUrl();
    return useQuery({
        queryKey: computed(() =>
            monthEntriesQueryKey(getCurrentOrganizationId() ?? null, toValue(month))
        ),
        queryFn: () => fetchMonthEntries(url.value as string, toValue(month) as string),
        enabled: computed(() => url.value !== null && toValue(month) !== null && toValue(enabled)),
        retry,
        retryDelay: 300,
        staleTime: 0,
    });
}

/**
 * Move hours. The core time entries changed too, so their queries and the goals are refetched as well.
 * Like closing, a refusal refetches, and the mutation resolves only after the profitability refetches:
 * until then the shown entries are the ones from before the move.
 */
export function useMoveHours() {
    const url = useMyMonthsUrl();
    const queryClient = useQueryClient();
    return useMutation({
        mutationFn: ({ month, body }: { month: string; body: MoveHoursBody }) =>
            moveHours(url.value, month, body),
        onSettled: () => {
            void queryClient.invalidateQueries({ queryKey: ['timeEntries'] });
            void queryClient.invalidateQueries({ queryKey: ['goals'] });
            return queryClient.invalidateQueries({
                queryKey: ['profitability', getCurrentOrganizationId() ?? null],
            });
        },
    });
}
