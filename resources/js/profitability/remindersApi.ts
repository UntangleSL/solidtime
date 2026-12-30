import axios from 'axios';
import { computed, type Component, type ComputedRef } from 'vue';
import { Bell } from '@lucide/vue';
import { useQuery } from '@tanstack/vue-query';
import { getCurrentOrganizationId } from '@/utils/useUser';
import { useWorkPlanningProps } from './labels';
import { useSettingsOrganizationUrl } from './settingsApi';

// Client of the reminders (Phase 11): the caller's own pending items, which emails they want, and the
// email switch of the organization (Owner and Admin). The server writes every text of an item.

export interface Reminder {
    kind: string;
    title: string;
    detail: string;
    action: string;
    url: string;
}

export interface ReminderEmails {
    weekly: boolean;
    closing: boolean;
    /** Whether the organization sends reminder emails at all. */
    enabled: boolean;
}

export interface ReminderSettings {
    /** ISO 8601, UTC; null while no email is sent. */
    enabled_at: string | null;
}

function isRecord(value: unknown): value is Record<string, unknown> {
    return typeof value === 'object' && value !== null && !Array.isArray(value);
}

function isReminder(value: unknown): value is Reminder {
    return (
        isRecord(value) &&
        ['kind', 'title', 'detail', 'action', 'url'].every((key) => typeof value[key] === 'string')
    );
}

/** The items (`{ data }`), or null when malformed. */
export function parseReminders(value: unknown): Reminder[] | null {
    if (!isRecord(value) || !Array.isArray(value.data)) return null;
    return value.data.every(isReminder) ? value.data : null;
}

export function parseReminderEmails(value: unknown): ReminderEmails | null {
    if (!isRecord(value) || !isRecord(value.data)) return null;
    const { weekly, closing, enabled } = value.data;
    if (typeof weekly !== 'boolean' || typeof closing !== 'boolean') return null;
    return { weekly, closing, enabled: enabled === true };
}

export function parseReminderSettings(value: unknown): ReminderSettings | null {
    if (!isRecord(value) || !isRecord(value.data)) return null;
    const enabledAt = value.data.enabled_at;
    return { enabled_at: typeof enabledAt === 'string' ? enabledAt : null };
}

function required<T>(parsed: T | null): T {
    if (parsed === null) throw new Error('Malformed reminders answer');
    return parsed;
}

/**
 * Under `['profitability', orgId]`, so every profitability save refetches it. The sidebar of each page
 * reads the cached answer for a minute; the Notifications page always asks again.
 */
export function useRemindersQuery(options: { fresh?: boolean } = {}) {
    const workPlanning = useWorkPlanningProps();
    const url = computed(() => workPlanning.value.urls?.reminders ?? null);
    return useQuery({
        queryKey: computed(
            () => ['profitability', getCurrentOrganizationId() ?? null, 'reminders'] as const
        ),
        queryFn: async () => required(parseReminders((await axios.get(url.value as string)).data)),
        enabled: computed(() => url.value !== null),
        retry: 1,
        retryDelay: 300,
        staleTime: 1000 * 60,
        refetchOnMount: options.fresh ? 'always' : true,
    });
}

export interface RemindersNav {
    visible: boolean;
    title: string;
    href: string;
    current: boolean;
    icon: Component;
}

/** The sidebar item, with the number of pending items when there are any. */
export function useRemindersNav(): ComputedRef<RemindersNav> {
    const workPlanning = useWorkPlanningProps();
    const { data } = useRemindersQuery();
    return computed(() => {
        const props = workPlanning.value;
        const href = props.urls?.reminders_page ?? null;
        const count = data.value?.length ?? 0;
        const title = props.nav ?? '';
        return {
            visible: props.enabled === true && href !== null,
            title: count > 0 ? `${title} (${count})` : title,
            href: href ?? '',
            current:
                href !== null &&
                window.location.pathname === new URL(href, window.location.origin).pathname,
            icon: Bell,
        };
    });
}

export async function fetchReminderEmails(url: string): Promise<ReminderEmails> {
    return required(parseReminderEmails((await axios.get(url)).data));
}

export async function saveReminderEmails(
    url: string,
    choice: { weekly: boolean; closing: boolean }
): Promise<ReminderEmails> {
    return required(parseReminderEmails((await axios.put(url, choice)).data));
}

export function useReminderSettingsQuery() {
    const organizationUrl = useSettingsOrganizationUrl();
    return useQuery({
        queryKey: computed(
            () =>
                [
                    'profitability',
                    getCurrentOrganizationId() ?? null,
                    'settings',
                    'reminders',
                ] as const
        ),
        queryFn: async () =>
            required(
                parseReminderSettings(
                    (await axios.get(`${organizationUrl.value}/settings/reminders`)).data
                )
            ),
        enabled: computed(() => organizationUrl.value !== null),
        retry: 1,
        retryDelay: 300,
        staleTime: 1000 * 30,
    });
}

export async function updateReminderSettings(
    organizationUrl: string,
    enabled: boolean
): Promise<ReminderSettings> {
    return required(
        parseReminderSettings(
            (await axios.put(`${organizationUrl}/settings/reminders`, { enabled })).data
        )
    );
}

/** Sends the caller a test and returns the address it went to. */
export async function sendReminderTest(organizationUrl: string): Promise<string> {
    const body: unknown = (await axios.post(`${organizationUrl}/settings/reminders/test`)).data;
    const email = isRecord(body) && isRecord(body.data) ? body.data.email : null;
    return required(typeof email === 'string' ? email : null);
}
