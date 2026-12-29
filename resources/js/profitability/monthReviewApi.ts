import axios from 'axios';
import { computed, toValue, type MaybeRefOrGetter } from 'vue';
import { keepPreviousData, useQuery } from '@tanstack/vue-query';
import { getCurrentOrganizationId } from '@/utils/useUser';
import { isNotFound } from './summaryApi';

// The project's month review (09.1-08, WORK-05, GET <month_review_url>?month=YYYY-MM): per person the
// assigned and logged hours of one month, how firm they are and which hours moved after the close. The
// server alone decides whether the other project of a move is named (O-03). Project managers of the project, Owner
// and Admin; a web-group fork route through the global axios, never the generated API client. The server
// picks the default month, derives the state and every date; nothing here compares a date with the
// browser clock. Hours only, never money.

export { isNotFound };

/** The closing state of the month for the organization, whatever any person closed. */
export type ReviewState = 'open' | 'review' | 'final';

export interface ReviewPerson {
    member_id: string;
    name: string;
    is_placeholder: boolean;
    /** Null when the person logged time without an assignment. */
    assigned_seconds: number | null;
    logged_seconds: number;
    /** The person closed the month early and it is still provisional. */
    closed: boolean;
    /** The person's working time, only for the current month and with a working week. */
    available_seconds: number | null;
    /** The month has days without minimum hours (Phase 10, O-02, O-03). */
    no_minimum: boolean;
    elapsed_seconds: number | null;
}

/** Hours that changed project after the person's close, on this project's side. */
export interface ReviewMove {
    member_id: string;
    name: string;
    /** `in` came to this project, `out` left it. */
    direction: 'in' | 'out';
    /** The other project; null when there was none, or when the viewer may not see it (`hidden`). */
    project_name: string | null;
    hidden: boolean;
    seconds: number;
    /** `YYYY-MM-DD`, the day of the change. */
    date: string;
}

export interface MonthReview {
    /** `YYYY-MM-01`. */
    month: string;
    /** Null when no lock applies to the month, and then so are the three dates. */
    state: ReviewState | null;
    /** `YYYY-MM-DD`, the last day on which people can change their hours. */
    closes_on: string | null;
    /** `YYYY-MM-DD`, the last day of the project review. */
    review_ends_on: string | null;
    /** `YYYY-MM-DD`, the first day on which the month is final. */
    final_from: string | null;
    /** By name. */
    people: ReviewPerson[];
    /** Latest day first. */
    moves: ReviewMove[];
}

export interface MonthReviewMeta {
    /** `YYYY-MM-01`. */
    default_month: string;
    current_month: string;
    today: string;
}

export interface MonthReviewPayload {
    data: MonthReview;
    meta: MonthReviewMeta;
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

function stringOrNull(value: unknown): string | null {
    return isString(value) ? value : null;
}

function numberOrNull(value: unknown): number | null {
    return isNumber(value) ? value : null;
}

function parsePerson(value: unknown): ReviewPerson | null {
    if (
        !isRecord(value) ||
        !isString(value.member_id) ||
        !isString(value.name) ||
        !isNumber(value.logged_seconds)
    ) {
        return null;
    }
    return {
        member_id: value.member_id,
        name: value.name,
        is_placeholder: value.is_placeholder === true,
        assigned_seconds: numberOrNull(value.assigned_seconds),
        logged_seconds: value.logged_seconds,
        closed: value.closed === true,
        available_seconds: numberOrNull(value.available_seconds),
        no_minimum: value.no_minimum === true,
        elapsed_seconds: numberOrNull(value.elapsed_seconds),
    };
}

function parseMove(value: unknown): ReviewMove | null {
    if (
        !isRecord(value) ||
        !isString(value.member_id) ||
        !isString(value.name) ||
        (value.direction !== 'in' && value.direction !== 'out') ||
        !isNumber(value.seconds) ||
        !isString(value.date)
    ) {
        return null;
    }
    return {
        member_id: value.member_id,
        name: value.name,
        direction: value.direction,
        project_name: stringOrNull(value.project_name),
        hidden: value.hidden === true,
        seconds: value.seconds,
        date: value.date,
    };
}

function parseState(value: unknown): ReviewState | null {
    return value === 'open' || value === 'review' || value === 'final' ? value : null;
}

function parseList<T>(value: unknown, parse: (entry: unknown) => T | null): T[] {
    return (Array.isArray(value) ? value : [])
        .map(parse)
        .filter((entry): entry is T => entry !== null);
}

/** The whole JSON body (`{ data, meta }`) of the month review endpoint, or null when malformed. */
export function parseMonthReview(value: unknown): MonthReviewPayload | null {
    if (!isRecord(value) || !isRecord(value.data) || !isRecord(value.meta)) return null;
    const { data, meta } = value;
    if (!isString(data.month) || !Array.isArray(data.people)) return null;
    if (!isString(meta.current_month) || !isString(meta.default_month)) return null;
    return {
        data: {
            month: data.month,
            state: parseState(data.state),
            closes_on: stringOrNull(data.closes_on),
            review_ends_on: stringOrNull(data.review_ends_on),
            final_from: stringOrNull(data.final_from),
            people: parseList(data.people, parsePerson),
            moves: parseList(data.moves, parseMove),
        },
        meta: {
            default_month: meta.default_month,
            current_month: meta.current_month,
            today: isString(meta.today) ? meta.today : meta.current_month,
        },
    };
}

/** GET <month_review_url>?month=YYYY-MM (no `month`: the server's default month). */
export async function fetchMonthReview(url: string, month?: string | null) {
    const response = await axios.get(url, { params: month ? { month } : undefined });
    const payload = parseMonthReview(response.data);
    if (payload === null) {
        throw new Error('Malformed month review payload');
    }
    return payload;
}

/**
 * One month of one project (`month` as `YYYY-MM`, null = the server's default), keyed
 * `['profitability', orgId, 'month-review', projectId, month]` so every profitability save refreshes
 * it. Disabled without a URL: the server shares it only with scopes that may edit the project's
 * allocations, so no request leaves otherwise.
 */
export function useMonthReviewQuery(
    url: MaybeRefOrGetter<string | null | undefined>,
    projectId: MaybeRefOrGetter<string>,
    month: MaybeRefOrGetter<string | null | undefined>
) {
    return useQuery({
        queryKey: computed(() => [
            'profitability',
            getCurrentOrganizationId() ?? null,
            'month-review',
            toValue(projectId),
            toValue(month) ?? null,
        ]),
        queryFn: () => fetchMonthReview(toValue(url) as string, toValue(month)),
        enabled: computed(() => Boolean(toValue(url))),
        // A 404 is an answer (nothing to show), not a failure worth retrying.
        retry: (failureCount, error) => !isNotFound(error) && failureCount < 1,
        retryDelay: 300,
        staleTime: 1000 * 30,
        // The shown month stays until the next one arrives (no layout jump).
        placeholderData: keepPreviousData,
    });
}
