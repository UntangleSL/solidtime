import { beforeEach, describe, expect, it, vi } from 'vitest';
import axios from 'axios';
import {
    closingSettingsQueryKey,
    fetchClosingSettings,
    parseClosingSettings,
    updateClosingSettings,
} from './closingSettingsApi';

vi.mock('@inertiajs/vue3', () => ({ usePage: () => ({ props: {} }) }));
vi.mock('@/utils/useUser', () => ({ getCurrentOrganizationId: () => 'org-1' }));
vi.mock('axios', () => ({ default: { get: vi.fn(), put: vi.fn() } }));

const axiosGet = vi.mocked(axios.get);
const axiosPut = vi.mocked(axios.put);

const ORG_URL = 'https://app.example.test/profitability/organizations/org-1';

const body = {
    data: {
        close_days: 7,
        review_days: 23,
        first_month: '2027-01-01',
        first_month_fixed: true,
        selectable_months: ['2027-02-01', '2027-03-01'],
        months: [
            {
                month: '2027-02-01',
                state: 'review',
                closes_on: '2027-03-07',
                review_ends_on: '2027-03-30',
            },
        ],
    },
    meta: { current_month: '2027-03-01', today: '2027-03-10' },
};

beforeEach(() => {
    vi.clearAllMocks();
});

describe('parseClosingSettings', () => {
    it('reads the lengths, the months and today', () => {
        expect(parseClosingSettings(body)).toEqual({
            close_days: 7,
            review_days: 23,
            first_month: '2027-01-01',
            first_month_fixed: true,
            selectable_months: ['2027-02-01', '2027-03-01'],
            months: [{ month: '2027-02-01', state: 'review' }],
            current_month: '2027-03-01',
            today: '2027-03-10',
        });
    });

    it('reads settings that were never saved', () => {
        const parsed = parseClosingSettings({
            ...body,
            data: { ...body.data, first_month: null, first_month_fixed: false, months: [] },
        });
        expect(parsed?.first_month).toBeNull();
        expect(parsed?.first_month_fixed).toBe(false);
        expect(parsed?.months).toEqual([]);
    });

    it('is null for a malformed body', () => {
        expect(parseClosingSettings(null)).toBeNull();
        expect(parseClosingSettings({ data: body.data })).toBeNull();
        expect(
            parseClosingSettings({ ...body, data: { ...body.data, close_days: '7' } })
        ).toBeNull();
        expect(parseClosingSettings({ ...body, meta: { current_month: '2027-03-01' } })).toBeNull();
    });
});

describe('closing settings requests', () => {
    it('gets the settings of the organization', async () => {
        axiosGet.mockResolvedValue({ data: body });
        const settings = await fetchClosingSettings(ORG_URL);
        expect(axiosGet).toHaveBeenCalledWith(`${ORG_URL}/settings/closing`);
        expect(settings.close_days).toBe(7);
    });

    it('fails on a malformed answer', async () => {
        axiosGet.mockResolvedValue({ data: {} });
        await expect(fetchClosingSettings(ORG_URL)).rejects.toThrow('Malformed closing settings');
    });

    it('puts both lengths and the first month', async () => {
        axiosPut.mockResolvedValue({ status: 204 });
        await updateClosingSettings(ORG_URL, {
            close_days: 5,
            review_days: 10,
            first_month: '2027-02',
        });
        expect(axiosPut).toHaveBeenCalledWith(`${ORG_URL}/settings/closing`, {
            close_days: 5,
            review_days: 10,
            first_month: '2027-02',
        });
    });

    it('keys the query under the organization profitability tree', () => {
        expect(closingSettingsQueryKey('org-1')).toEqual([
            'profitability',
            'org-1',
            'closing-settings',
        ]);
    });
});
