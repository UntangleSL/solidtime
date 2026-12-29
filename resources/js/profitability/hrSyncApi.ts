import axios from 'axios';
import { computed } from 'vue';
import { useQuery } from '@tanstack/vue-query';
import { getCurrentOrganizationId } from '@/utils/useUser';
import { useSettingsOrganizationUrl } from './settingsApi';

// Client of the HR app connection (10-04, `{organization_url}/settings/hr`), Owner and Admin only: its
// state, a preview that writes nothing and the sync. A failed read answers 503 with a fixed reason.

export type HrReason = 'key' | 'unavailable' | 'malformed' | 'empty' | 'conflict';

export interface HrStatus {
    configured: boolean;
    host: string | null;
    /** True once the first preview was applied: the server then reads the HR app every hour. */
    enabled: boolean;
    /** ISO 8601, UTC. */
    last_success_at: string | null;
    last_failure: { at: string; reason: HrReason } | null;
}

export type HrSkipReason = 'domain' | 'no_address' | 'former' | 'ambiguous';

export interface HrPreview {
    new: { name: string; email: string | null }[];
    matched: { name: string; member_name: string; member_email: string }[];
    skipped: { name: string; reason: HrSkipReason }[];
    linked: number;
    without_hours: string[];
    absences: number;
    holidays: number;
}

const REASONS: readonly HrReason[] = ['key', 'unavailable', 'malformed', 'empty', 'conflict'];
const SKIP_REASONS: readonly HrSkipReason[] = ['domain', 'no_address', 'former', 'ambiguous'];

function isRecord(value: unknown): value is Record<string, unknown> {
    return typeof value === 'object' && value !== null && !Array.isArray(value);
}

function text(value: unknown): string {
    return typeof value === 'string' ? value : '';
}

function textOrNull(value: unknown): string | null {
    return typeof value === 'string' && value !== '' ? value : null;
}

function count(value: unknown): number {
    return typeof value === 'number' && Number.isFinite(value) ? value : 0;
}

function records(value: unknown): Record<string, unknown>[] {
    return Array.isArray(value) ? value.filter(isRecord) : [];
}

function parseReason(value: unknown): HrReason {
    return REASONS.find((reason) => reason === value) ?? 'unavailable';
}

/** The state (`{ data }`), or null when malformed. */
export function parseHrStatus(value: unknown): HrStatus | null {
    if (!isRecord(value) || !isRecord(value.data)) return null;
    const data = value.data;
    const failure = isRecord(data.last_failure) ? data.last_failure : null;
    return {
        configured: data.configured === true,
        host: textOrNull(data.host),
        enabled: data.enabled === true,
        last_success_at: textOrNull(data.last_success_at),
        last_failure:
            failure === null ? null : { at: text(failure.at), reason: parseReason(failure.reason) },
    };
}

/** What a sync does (`{ data }`), or null when malformed. */
export function parseHrPreview(value: unknown): HrPreview | null {
    if (!isRecord(value) || !isRecord(value.data)) return null;
    const data = value.data;
    return {
        new: records(data.new).map((row) => ({
            name: text(row.name),
            email: textOrNull(row.email),
        })),
        matched: records(data.matched).map((row) => ({
            name: text(row.name),
            member_name: text(row.member_name),
            member_email: text(row.member_email),
        })),
        skipped: records(data.skipped).map((row) => ({
            name: text(row.name),
            reason: SKIP_REASONS.find((reason) => reason === row.reason) ?? 'ambiguous',
        })),
        linked: count(data.linked),
        without_hours: Array.isArray(data.without_hours)
            ? data.without_hours.filter((name): name is string => typeof name === 'string')
            : [],
        absences: count(data.absences),
        holidays: count(data.holidays),
    };
}

/** The reason of a failed preview or sync; anything without one (no network) is "unavailable". */
export function hrFailureReason(error: unknown): HrReason {
    const response = isRecord(error) && isRecord(error.response) ? error.response : null;
    return parseReason(response !== null && isRecord(response.data) ? response.data.reason : null);
}

async function post(organizationUrl: string, action: 'preview' | 'sync'): Promise<HrPreview> {
    const response = await axios.post(`${organizationUrl}/settings/hr/${action}`);
    const parsed = parseHrPreview(response.data);
    if (parsed === null) throw new Error('Malformed HR answer');
    return parsed;
}

export function previewHr(organizationUrl: string): Promise<HrPreview> {
    return post(organizationUrl, 'preview');
}

export function syncHr(organizationUrl: string): Promise<HrPreview> {
    return post(organizationUrl, 'sync');
}

export async function fetchHrStatus(organizationUrl: string): Promise<HrStatus> {
    const response = await axios.get(`${organizationUrl}/settings/hr`);
    const parsed = parseHrStatus(response.data);
    if (parsed === null) throw new Error('Malformed HR status');
    return parsed;
}

/** Under `['profitability', orgId]`, so every profitability save refetches it. */
export function useHrStatusQuery() {
    const organizationUrl = useSettingsOrganizationUrl();
    return useQuery({
        queryKey: computed(
            () => ['profitability', getCurrentOrganizationId() ?? null, 'hr'] as const
        ),
        queryFn: () => fetchHrStatus(organizationUrl.value as string),
        enabled: computed(() => organizationUrl.value !== null),
        retry: 1,
        retryDelay: 300,
        staleTime: 1000 * 30,
    });
}
