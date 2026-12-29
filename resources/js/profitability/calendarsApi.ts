import axios from 'axios';
import { computed, type Ref } from 'vue';
import { useMutation, useQuery } from '@tanstack/vue-query';
import { getCurrentOrganizationId } from '@/utils/useUser';
import {
    useInvalidateProfitability,
    useSettingsOrganizationUrl,
    validationErrors,
} from './settingsApi';

// Client of the holiday calendar endpoints (09-06), all under `{organization_url}/settings`. Owner
// and Admin only: every other scope gets a 404, and the Settings tab only exists for them (D-05).
// One calendar per location, holding every year (D-13). Each write saves on its own (UI-D26) and
// refetches the whole `['profitability', orgId]` tree, because holidays change available hours,
// occupancy and chargeability everywhere (UI-D27).

export interface CalendarRow {
    id: string;
    name: string;
    holidays_count: number;
    people_count: number;
    /** True when the calendar is kept in the HR app: read-only here. */
    from_hr?: boolean;
}

export interface CalendarHoliday {
    id: string;
    /** Calendar date "YYYY-MM-DD" (a local date, never shifted by a time zone). */
    date: string;
    name: string;
    is_weekend: boolean;
}

export interface CalendarDetail {
    id: string;
    name: string;
    people_count: number;
    from_hr?: boolean;
    /** Ascending by date. */
    holidays: CalendarHoliday[];
}

export interface MemberCalendar {
    member_id: string;
    calendar_id: string | null;
}

export interface CalendarsIndex {
    /** Ascending by name. */
    calendars: CalendarRow[];
    /** The calendar of each person that has one (people without a link have "No calendar"). */
    member_calendars: MemberCalendar[];
}

function isRecord(value: unknown): value is Record<string, unknown> {
    return typeof value === 'object' && value !== null && !Array.isArray(value);
}

function isString(value: unknown): value is string {
    return typeof value === 'string';
}

function count(value: unknown): number {
    return typeof value === 'number' && Number.isFinite(value) && value >= 0 ? value : 0;
}

function list<T>(value: unknown, parse: (item: unknown) => T | null): T[] {
    if (!Array.isArray(value)) return [];
    return value.map(parse).filter((item): item is T => item !== null);
}

const DATE = /^\d{4}-\d{2}-\d{2}/;

export function byName(a: { name: string; id: string }, b: { name: string; id: string }): number {
    return (
        a.name.localeCompare(b.name, undefined, { sensitivity: 'base' }) || a.id.localeCompare(b.id)
    );
}

export function byDate(a: CalendarHoliday, b: CalendarHoliday): number {
    return a.date.localeCompare(b.date) || a.id.localeCompare(b.id);
}

/** One calendar row, or null without an id or name. */
export function parseCalendarRow(value: unknown): CalendarRow | null {
    if (!isRecord(value) || !isString(value.id) || !isString(value.name)) return null;
    return {
        id: value.id,
        name: value.name,
        holidays_count: count(value.holidays_count),
        people_count: count(value.people_count),
        ...(value.from_hr === true ? { from_hr: true } : {}),
    };
}

/** One holiday, or null without an id, a name or a "YYYY-MM-DD" date. */
export function parseHoliday(value: unknown): CalendarHoliday | null {
    if (
        !isRecord(value) ||
        !isString(value.id) ||
        !isString(value.name) ||
        !isString(value.date) ||
        !DATE.test(value.date)
    ) {
        return null;
    }
    return {
        id: value.id,
        date: value.date.slice(0, 10),
        name: value.name,
        is_weekend: value.is_weekend === true,
    };
}

function parseMemberCalendar(value: unknown): MemberCalendar | null {
    if (!isRecord(value) || !isString(value.member_id)) return null;
    return {
        member_id: value.member_id,
        calendar_id: isString(value.calendar_id) ? value.calendar_id : null,
    };
}

/** The index payload (`{ data: [...], meta: { member_calendars } }`), or null when malformed. */
export function parseCalendars(value: unknown): CalendarsIndex | null {
    if (!isRecord(value) || !Array.isArray(value.data)) return null;
    const meta = isRecord(value.meta) ? value.meta : {};
    return {
        calendars: list(value.data, parseCalendarRow).sort(byName),
        member_calendars: list(meta.member_calendars, parseMemberCalendar),
    };
}

/** The show payload (`{ data: { id, name, people_count, holidays } }`), or null when malformed. */
export function parseCalendarDetail(value: unknown): CalendarDetail | null {
    if (!isRecord(value) || !isRecord(value.data)) return null;
    const data = value.data;
    if (!isString(data.id) || !isString(data.name)) return null;
    return {
        id: data.id,
        name: data.name,
        people_count: count(data.people_count),
        ...(data.from_hr === true ? { from_hr: true } : {}),
        holidays: list(data.holidays, parseHoliday).sort(byDate),
    };
}

function segment(id: string): string {
    return encodeURIComponent(id);
}

export function calendarsUrl(organizationUrl: string, path = ''): string {
    return `${organizationUrl}/settings/calendars${path}`;
}

export async function fetchCalendars(organizationUrl: string): Promise<CalendarsIndex> {
    const response = await axios.get(calendarsUrl(organizationUrl));
    const calendars = parseCalendars(response.data);
    if (calendars === null) throw new Error('Malformed holiday calendars');
    return calendars;
}

export async function fetchCalendar(
    organizationUrl: string,
    calendarId: string
): Promise<CalendarDetail> {
    const response = await axios.get(calendarsUrl(organizationUrl, `/${segment(calendarId)}`));
    const calendar = parseCalendarDetail(response.data);
    if (calendar === null) throw new Error('Malformed holiday calendar');
    return calendar;
}

export async function createCalendar(organizationUrl: string, name: string): Promise<CalendarRow> {
    const response = await axios.post(calendarsUrl(organizationUrl), { name });
    const row = isRecord(response.data) ? parseCalendarRow(response.data.data) : null;
    if (row === null) throw new Error('Malformed holiday calendar');
    return row;
}

export async function renameCalendar(
    organizationUrl: string,
    calendarId: string,
    name: string
): Promise<void> {
    await axios.put(calendarsUrl(organizationUrl, `/${segment(calendarId)}`), { name });
}

export async function deleteCalendar(organizationUrl: string, calendarId: string): Promise<void> {
    await axios.delete(calendarsUrl(organizationUrl, `/${segment(calendarId)}`));
}

export interface HolidayInput {
    date: string;
    name: string;
}

export async function addHoliday(
    organizationUrl: string,
    calendarId: string,
    input: HolidayInput
): Promise<CalendarHoliday | null> {
    const response = await axios.post(
        calendarsUrl(organizationUrl, `/${segment(calendarId)}/holidays`),
        input
    );
    return isRecord(response.data) ? parseHoliday(response.data.data) : null;
}

export async function deleteHoliday(
    organizationUrl: string,
    calendarId: string,
    holidayId: string
): Promise<void> {
    await axios.delete(
        calendarsUrl(organizationUrl, `/${segment(calendarId)}/holidays/${segment(holidayId)}`)
    );
}

/** Sets (or clears, with null) the holiday calendar of one person (UI-D20, used by 09-16). */
export async function assignPersonCalendar(
    organizationUrl: string,
    memberId: string,
    calendarId: string | null
): Promise<MemberCalendar> {
    const response = await axios.put(
        `${organizationUrl}/settings/people/${segment(memberId)}/calendar`,
        { calendar_id: calendarId }
    );
    const link = isRecord(response.data) ? parseMemberCalendar(response.data.data) : null;
    return link ?? { member_id: memberId, calendar_id: calendarId };
}

/** The 422 message of one field (`name`, `date`, `calendar_id`), or null for any other failure. */
export function fieldError(error: unknown, field: string): string | null {
    const fields = validationErrors(error);
    if (fields === null) return null;
    return fields[field] ?? fields.message ?? Object.values(fields)[0] ?? null;
}

export function calendarsQueryKey(organizationId: string | null) {
    return ['profitability', organizationId, 'calendars'] as const;
}

export function calendarQueryKey(organizationId: string | null, calendarId: string | null) {
    return ['profitability', organizationId, 'calendars', calendarId] as const;
}

export function useCalendarsQuery() {
    const organizationUrl = useSettingsOrganizationUrl();
    return useQuery({
        queryKey: computed(() => calendarsQueryKey(getCurrentOrganizationId() ?? null)),
        queryFn: () => fetchCalendars(organizationUrl.value as string),
        enabled: computed(() => organizationUrl.value !== null),
        retry: 1,
        retryDelay: 300,
        staleTime: 1000 * 30,
    });
}

export function useCalendarQuery(calendarId: Ref<string | null>) {
    const organizationUrl = useSettingsOrganizationUrl();
    return useQuery({
        queryKey: computed(() =>
            calendarQueryKey(getCurrentOrganizationId() ?? null, calendarId.value)
        ),
        queryFn: () => fetchCalendar(organizationUrl.value as string, calendarId.value as string),
        enabled: computed(() => organizationUrl.value !== null && calendarId.value !== null),
        retry: 1,
        retryDelay: 300,
        staleTime: 1000 * 30,
    });
}

/**
 * A settings write: runs against the organization URL of the shared prop and, on success, refetches
 * the whole profitability tree before the caller's toast (UI-D27).
 */
function useCalendarMutation<TInput, TResult>(
    write: (organizationUrl: string, input: TInput) => Promise<TResult>
) {
    const organizationUrl = useSettingsOrganizationUrl();
    const invalidate = useInvalidateProfitability();
    return useMutation({
        mutationFn: (input: TInput) => {
            const url = organizationUrl.value;
            if (url === null) return Promise.reject(new Error('No organization URL'));
            return write(url, input);
        },
        onSuccess: () => invalidate(),
    });
}

export function useCreateCalendar() {
    return useCalendarMutation((url, name: string) => createCalendar(url, name));
}

export function useRenameCalendar() {
    return useCalendarMutation((url, input: { calendarId: string; name: string }) =>
        renameCalendar(url, input.calendarId, input.name)
    );
}

export function useDeleteCalendar() {
    return useCalendarMutation((url, calendarId: string) => deleteCalendar(url, calendarId));
}

export function useAddHoliday() {
    return useCalendarMutation((url, input: { calendarId: string } & HolidayInput) =>
        addHoliday(url, input.calendarId, { date: input.date, name: input.name })
    );
}

export function useDeleteHoliday() {
    return useCalendarMutation((url, input: { calendarId: string; holidayId: string }) =>
        deleteHoliday(url, input.calendarId, input.holidayId)
    );
}

export function useAssignPersonCalendar() {
    return useCalendarMutation((url, input: { memberId: string; calendarId: string | null }) =>
        assignPersonCalendar(url, input.memberId, input.calendarId)
    );
}
