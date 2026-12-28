import axios from 'axios';
import { computed } from 'vue';
import { useQuery } from '@tanstack/vue-query';
import { getCurrentOrganizationId } from '@/utils/useUser';
import type { SavedClosingMonth } from './closingDates';
import { useSettingsOrganizationUrl } from './settingsApi';

// Client of the "Month closing" settings (09.1-06, `{organization_url}/settings/closing`), Owner and
// Admin only. The server says which day it is, which months can be chosen and the state of every
// locked month that is not final; it re-checks every save.

export interface ClosingSettingsData {
    /** The lengths of the current month. */
    close_days: number;
    review_days: number;
    /** `YYYY-MM-01`, or null while no month closes. */
    first_month: string | null;
    first_month_fixed: boolean;
    /** Ascending, from the oldest month that is not final to 12 months ahead. */
    selectable_months: string[];
    /** The locked months that are not final, oldest first. */
    months: SavedClosingMonth[];
    current_month: string;
    today: string;
}

export interface ClosingSettingsInput {
    close_days: number;
    review_days: number;
    /** `YYYY-MM`. */
    first_month: string;
}

function isRecord(value: unknown): value is Record<string, unknown> {
    return typeof value === 'object' && value !== null && !Array.isArray(value);
}

const DATE = /^\d{4}-\d{2}-\d{2}$/;

function isDate(value: unknown): value is string {
    return typeof value === 'string' && DATE.test(value);
}

function isNumber(value: unknown): value is number {
    return typeof value === 'number' && Number.isFinite(value);
}

function parseMonth(value: unknown): SavedClosingMonth | null {
    if (!isRecord(value) || !isDate(value.month)) return null;
    if (value.state !== 'open' && value.state !== 'review') return null;
    return { month: value.month, state: value.state };
}

/** The settings body (`{ data, meta }`), or null when malformed. */
export function parseClosingSettings(value: unknown): ClosingSettingsData | null {
    if (!isRecord(value) || !isRecord(value.data) || !isRecord(value.meta)) return null;
    const data = value.data;
    const meta = value.meta;
    if (
        !isNumber(data.close_days) ||
        !isNumber(data.review_days) ||
        !Array.isArray(data.selectable_months) ||
        !Array.isArray(data.months) ||
        !isDate(meta.current_month) ||
        !isDate(meta.today)
    ) {
        return null;
    }
    return {
        close_days: data.close_days,
        review_days: data.review_days,
        first_month: isDate(data.first_month) ? data.first_month : null,
        first_month_fixed: data.first_month_fixed === true,
        selectable_months: data.selectable_months.filter(isDate),
        months: data.months
            .map(parseMonth)
            .filter((month): month is SavedClosingMonth => month !== null),
        current_month: meta.current_month,
        today: meta.today,
    };
}

export async function fetchClosingSettings(organizationUrl: string): Promise<ClosingSettingsData> {
    const response = await axios.get(`${organizationUrl}/settings/closing`);
    const parsed = parseClosingSettings(response.data);
    if (parsed === null) throw new Error('Malformed closing settings');
    return parsed;
}

export async function updateClosingSettings(
    organizationUrl: string,
    input: ClosingSettingsInput
): Promise<void> {
    await axios.put(`${organizationUrl}/settings/closing`, input);
}

/** Under `['profitability', orgId]`, so every profitability save refetches it. */
export function closingSettingsQueryKey(organizationId: string | null) {
    return ['profitability', organizationId, 'closing-settings'] as const;
}

export function useClosingSettingsQuery() {
    const organizationUrl = useSettingsOrganizationUrl();
    return useQuery({
        queryKey: computed(() => closingSettingsQueryKey(getCurrentOrganizationId() ?? null)),
        queryFn: () => fetchClosingSettings(organizationUrl.value as string),
        enabled: computed(() => organizationUrl.value !== null),
        retry: 1,
        retryDelay: 300,
        staleTime: 1000 * 30,
    });
}
