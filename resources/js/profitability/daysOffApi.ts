import axios from 'axios';
import dayjs from 'dayjs';
import { computed, toValue, type MaybeRefOrGetter } from 'vue';
import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/vue-query';
import { getLocalizedDayJsFromMinutes } from '@/packages/ui/src/utils/time';
import { getCurrentOrganizationId } from '@/utils/useUser';
import { formatHours, formatMonth } from './format';

// Client of the days-off dialog (09-09): the member's own `/me/days-off` (URL from the workPlanning
// prop, every member) and, for Owner/Admin, `<organization_url>/settings/people/<memberId>/days-off`
// and `/overrides`. Web-group routes (session + XSRF) through the global axios, never the generated
// API client. Every add and delete saves on its own (UI-D26) and refreshes the whole
// `['profitability', orgId]` tree, which also holds `my-assignments` (UI-D27).

export interface DaysOffRange {
    id: string;
    starts_on: string;
    ends_on: string;
    working_days: number;
    /** A closed month fixes the range; the server never says so to an Owner or Admin. */
    locked: boolean;
    /** True when it came from the HR app: it can't be removed here. */
    from_hr?: boolean;
}

/** An Admin's "Extra days off" override as the employee sees it: no id, never the note. */
export interface AdminDaysOffRange {
    starts_on: string;
    ends_on: string;
    working_days: number;
}

export interface DaysOffHoliday {
    date: string;
    name: string;
    /** True when an override makes this holiday a working day for the person. */
    works: boolean;
}

export interface DaysOffPayload {
    calendar: { id: string; name: string } | null;
    days_off: DaysOffRange[];
    /** Self mode only; the admin payload has none (the Admin sees them as overrides). */
    admin_days_off: AdminDaysOffRange[];
    holidays: DaysOffHoliday[];
    /** Where this person's days off are kept when it is not here; absent otherwise. */
    hr_url?: string;
    meta: { year: number; today: string; current_month: string };
}

export type OverrideKind = 'works' | 'day_off';

export interface AbsenceOverride {
    id: string;
    kind: OverrideKind;
    starts_on: string;
    ends_on: string;
    note: string | null;
}

export interface OverridesPayload {
    overrides: AbsenceOverride[];
    meta: { year: number };
}

export interface OverAllocatedMonth {
    month: string;
    assigned_seconds: number;
    available_seconds: number;
}

/** What a save answers: the stored row (when parseable) and the months it left over-allocated. */
export interface SaveResult<T> {
    row: T | null;
    overAllocated: OverAllocatedMonth[];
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

const DATE = /^\d{4}-\d{2}-\d{2}/;

function isDate(value: unknown): value is string {
    return isString(value) && DATE.test(value);
}

function list<T>(value: unknown, parse: (item: unknown) => T | null): T[] {
    if (!Array.isArray(value)) return [];
    return value.map(parse).filter((item): item is T => item !== null);
}

function ascending<T extends { starts_on: string; ends_on: string }>(rows: T[]): T[] {
    return [...rows].sort(
        (a, b) => a.starts_on.localeCompare(b.starts_on) || a.ends_on.localeCompare(b.ends_on)
    );
}

function workingDays(value: unknown): number {
    return isNumber(value) ? value : 0;
}

/** One own day-off range, or null without an id or dates. */
export function parseDaysOffRange(value: unknown): DaysOffRange | null {
    if (
        !isRecord(value) ||
        !isString(value.id) ||
        !isDate(value.starts_on) ||
        !isDate(value.ends_on)
    ) {
        return null;
    }
    return {
        id: value.id,
        starts_on: value.starts_on.slice(0, 10),
        ends_on: value.ends_on.slice(0, 10),
        working_days: workingDays(value.working_days),
        locked: value.locked === true,
        ...(value.from_hr === true ? { from_hr: true } : {}),
    };
}

function parseAdminRange(value: unknown): AdminDaysOffRange | null {
    if (!isRecord(value) || !isDate(value.starts_on) || !isDate(value.ends_on)) return null;
    return {
        starts_on: value.starts_on.slice(0, 10),
        ends_on: value.ends_on.slice(0, 10),
        working_days: workingDays(value.working_days),
    };
}

function parseHoliday(value: unknown): DaysOffHoliday | null {
    if (!isRecord(value) || !isDate(value.date) || !isString(value.name)) return null;
    return { date: value.date.slice(0, 10), name: value.name, works: value.works === true };
}

function parseCalendar(value: unknown): DaysOffPayload['calendar'] {
    if (!isRecord(value) || !isString(value.id) || !isString(value.name)) return null;
    return { id: value.id, name: value.name };
}

function yearOf(value: unknown, fallback: number): number {
    return isNumber(value) && Number.isInteger(value) ? value : fallback;
}

/**
 * The days-off payload (`{ data: {...}, meta: { year, today, current_month } }`), or null when it is
 * not the expected shape. Lists come back ascending; unknown rows are dropped.
 */
export function parseDaysOff(value: unknown): DaysOffPayload | null {
    if (!isRecord(value) || !isRecord(value.data) || !isRecord(value.meta)) return null;
    const meta = value.meta;
    if (!isDate(meta.today)) return null;
    const today = meta.today.slice(0, 10);
    const data = value.data;
    return {
        calendar: parseCalendar(data.calendar),
        days_off: ascending(list(data.days_off, parseDaysOffRange)),
        admin_days_off: ascending(list(data.admin_days_off, parseAdminRange)),
        holidays: list(data.holidays, parseHoliday).sort((a, b) => a.date.localeCompare(b.date)),
        ...(isString(data.hr_url) && data.hr_url.startsWith('https://')
            ? { hr_url: data.hr_url }
            : {}),
        meta: {
            year: yearOf(meta.year, Number(today.slice(0, 4))),
            today,
            current_month: isDate(meta.current_month)
                ? meta.current_month.slice(0, 10)
                : `${today.slice(0, 8)}01`,
        },
    };
}

/** One override, or null without an id, a known kind or dates. */
export function parseOverride(value: unknown): AbsenceOverride | null {
    if (
        !isRecord(value) ||
        !isString(value.id) ||
        (value.kind !== 'works' && value.kind !== 'day_off') ||
        !isDate(value.starts_on) ||
        !isDate(value.ends_on)
    ) {
        return null;
    }
    return {
        id: value.id,
        kind: value.kind,
        starts_on: value.starts_on.slice(0, 10),
        ends_on: value.ends_on.slice(0, 10),
        note: isString(value.note) && value.note.trim() !== '' ? value.note : null,
    };
}

/** The overrides payload (`{ data: [...], meta: { year } }`), or null when `data` is not a list. */
export function parseOverrides(value: unknown): OverridesPayload | null {
    if (!isRecord(value) || !Array.isArray(value.data)) return null;
    const meta = isRecord(value.meta) ? value.meta : {};
    return {
        overrides: ascending(list(value.data, parseOverride)),
        meta: { year: yearOf(meta.year, 0) },
    };
}

function parseOverAllocatedMonth(value: unknown): OverAllocatedMonth | null {
    if (
        !isRecord(value) ||
        !isDate(value.month) ||
        !isNumber(value.assigned_seconds) ||
        !isNumber(value.available_seconds)
    ) {
        return null;
    }
    return {
        month: value.month.slice(0, 10),
        assigned_seconds: value.assigned_seconds,
        available_seconds: value.available_seconds,
    };
}

/** `meta.over_allocated` of a save response, ascending by month; anything else is []. */
export function parseOverAllocated(meta: unknown): OverAllocatedMonth[] {
    if (!isRecord(meta)) return [];
    return list(meta.over_allocated, parseOverAllocatedMonth).sort((a, b) =>
        a.month.localeCompare(b.month)
    );
}

/**
 * The lines of the non-blocking availability notice (D-04): one per month the save left
 * over-allocated, with the month as `MMM YYYY` and both figures as decimal hours. `format` fills the
 * server copy (`days_off.over_allocated_notice`). `meta` is a save response's `meta` or the already
 * parsed list of a SaveResult.
 */
export function overAllocatedLines(
    meta: unknown,
    format: (params: { month: string; assigned: string; available: string }) => string,
    numberFormat?: string | null
): string[] {
    const months = Array.isArray(meta)
        ? parseOverAllocated({ over_allocated: meta })
        : parseOverAllocated(meta);
    return months.map((month) =>
        format({
            month: formatMonth(month.month),
            assigned: formatHours(month.assigned_seconds, numberFormat),
            available: formatHours(month.available_seconds, numberFormat),
        })
    );
}

const EN_DASH = '–';

// Calendar dates are read as local dates so no time zone moves them a day.
function day(isoDate: string): dayjs.Dayjs {
    return dayjs(isoDate.slice(0, 10));
}

/**
 * A day-off range (UI-SPEC "Number and date formats"): `ddd D MMM – ddd D MMM YYYY`, the year once at
 * the end; a single day `ddd D MMM YYYY`; a range across New Year writes both years.
 */
export function formatDayRange(startsOn: string, endsOn: string): string {
    const start = day(startsOn);
    const end = day(endsOn);
    if (start.isSame(end, 'day')) return end.format('ddd D MMM YYYY');
    const startFormat = start.year() === end.year() ? 'ddd D MMM' : 'ddd D MMM YYYY';
    return `${start.format(startFormat)} ${EN_DASH} ${end.format('ddd D MMM YYYY')}`;
}

/** A holiday date: `ddd D MMM YYYY`. */
export function formatDayDate(isoDate: string): string {
    return day(isoDate).format('ddd D MMM YYYY');
}

/** The first Monday-Friday after `today` (the server's `meta.today`, never the browser clock). */
export function nextWorkingDay(today: string): string {
    let next = day(today).add(1, 'day');
    while (next.day() === 0 || next.day() === 6) next = next.add(1, 'day');
    return next.format('YYYY-MM-DD');
}

/**
 * The DatePicker value (a timestamp localized to the user's time zone) of a calendar date. Noon, so
 * `pickerDate()` reads the same date back whatever the offset.
 */
export function pickerValue(isoDate: string): string {
    return getLocalizedDayJsFromMinutes(isoDate.slice(0, 10), 12 * 60).format();
}

/** The member key of the query cache: `'me'` in self mode, the member id in admin mode. */
export function daysOffQueryKey(
    organizationId: string | null,
    memberKey: string,
    year: number | null
) {
    return ['profitability', organizationId, 'days-off', memberKey, year] as const;
}

export function overridesQueryKey(
    organizationId: string | null,
    memberKey: string,
    year: number | null
) {
    return ['profitability', organizationId, 'days-off', memberKey, 'overrides', year] as const;
}

function withYear(url: string, year: number | null): string {
    if (year === null) return url;
    return `${url}${url.includes('?') ? '&' : '?'}year=${year}`;
}

export async function fetchDaysOff(url: string, year: number | null): Promise<DaysOffPayload> {
    const response = await axios.get(withYear(url, year));
    const payload = parseDaysOff(response.data);
    if (payload === null) throw new Error('Malformed days off');
    return payload;
}

export async function fetchOverrides(url: string, year: number | null): Promise<OverridesPayload> {
    const response = await axios.get(withYear(url, year));
    const payload = parseOverrides(response.data);
    if (payload === null) throw new Error('Malformed overrides');
    return payload;
}

/**
 * The days off of one person for a year. `year` null asks the server for its current year (the
 * answer's `meta.year`); `url` null (no URL in the shared props) keeps the query idle.
 */
export function useDaysOffQuery(
    url: MaybeRefOrGetter<string | null>,
    year: MaybeRefOrGetter<number | null>,
    memberKey: MaybeRefOrGetter<string>
) {
    return useQuery({
        queryKey: computed(() =>
            daysOffQueryKey(getCurrentOrganizationId() ?? null, toValue(memberKey), toValue(year))
        ),
        queryFn: () => fetchDaysOff(toValue(url) as string, toValue(year)),
        enabled: computed(() => toValue(url) !== null),
        placeholderData: keepPreviousData,
        retry: 1,
        retryDelay: 300,
        staleTime: 1000 * 30,
    });
}

/** The overrides of one person for a year (Owner/Admin only; `url` null in self mode). */
export function useOverridesQuery(
    url: MaybeRefOrGetter<string | null>,
    year: MaybeRefOrGetter<number | null>,
    memberKey: MaybeRefOrGetter<string>
) {
    return useQuery({
        queryKey: computed(() =>
            overridesQueryKey(getCurrentOrganizationId() ?? null, toValue(memberKey), toValue(year))
        ),
        queryFn: () => fetchOverrides(toValue(url) as string, toValue(year)),
        enabled: computed(() => toValue(url) !== null),
        placeholderData: keepPreviousData,
        retry: 1,
        retryDelay: 300,
        staleTime: 1000 * 30,
    });
}

export interface DaysOffInput {
    starts_on: string;
    ends_on: string;
}

export interface OverrideInput {
    kind: OverrideKind;
    starts_on: string;
    ends_on: string;
    note: string | null;
}

function segment(id: string): string {
    return encodeURIComponent(id);
}

function requireUrl(url: string | null): string {
    if (url === null) throw new Error('No days-off URL');
    return url;
}

function saveResult<T>(data: unknown, parse: (value: unknown) => T | null): SaveResult<T> {
    const body = isRecord(data) ? data : {};
    return { row: parse(body.data), overAllocated: parseOverAllocated(body.meta) };
}

export async function addDaysOff(
    url: string,
    input: DaysOffInput
): Promise<SaveResult<DaysOffRange>> {
    const response = await axios.post(url, input);
    return saveResult(response.data, parseDaysOffRange);
}

export async function removeDaysOff(url: string, id: string): Promise<void> {
    await axios.delete(`${url}/${segment(id)}`);
}

export async function addOverride(
    url: string,
    input: OverrideInput
): Promise<SaveResult<AbsenceOverride>> {
    const response = await axios.post(url, input);
    return saveResult(response.data, parseOverride);
}

export async function removeOverride(url: string, id: string): Promise<void> {
    await axios.delete(`${url}/${segment(id)}`);
}

function useInvalidateOnSuccess() {
    const queryClient = useQueryClient();
    return () =>
        queryClient.invalidateQueries({
            queryKey: ['profitability', getCurrentOrganizationId() ?? null],
        });
}

export function useAddDaysOff(url: MaybeRefOrGetter<string | null>) {
    const invalidate = useInvalidateOnSuccess();
    return useMutation({
        mutationFn: (input: DaysOffInput) => addDaysOff(requireUrl(toValue(url)), input),
        onSuccess: invalidate,
    });
}

export function useRemoveDaysOff(url: MaybeRefOrGetter<string | null>) {
    const invalidate = useInvalidateOnSuccess();
    return useMutation({
        mutationFn: (id: string) => removeDaysOff(requireUrl(toValue(url)), id),
        onSuccess: invalidate,
    });
}

export function useAddOverride(url: MaybeRefOrGetter<string | null>) {
    const invalidate = useInvalidateOnSuccess();
    return useMutation({
        mutationFn: (input: OverrideInput) => addOverride(requireUrl(toValue(url)), input),
        onSuccess: invalidate,
    });
}

export function useRemoveOverride(url: MaybeRefOrGetter<string | null>) {
    const invalidate = useInvalidateOnSuccess();
    return useMutation({
        mutationFn: (id: string) => removeOverride(requireUrl(toValue(url)), id),
        onSuccess: invalidate,
    });
}
