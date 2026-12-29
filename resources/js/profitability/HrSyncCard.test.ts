import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils';
import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query';
import axios from 'axios';
import HrSyncCard from './HrSyncCard.vue';
import { hrFailureReason, parseHrPreview, parseHrStatus } from './hrSyncApi';

const { pageProps, addNotification } = vi.hoisted(() => ({
    pageProps: {} as Record<string, unknown>,
    addNotification: vi.fn(),
}));

vi.mock('@inertiajs/vue3', () => ({ usePage: () => ({ props: pageProps }) }));
vi.mock('@/utils/useUser', () => ({ getCurrentOrganizationId: () => 'org-1' }));
vi.mock('@/utils/notification', () => ({ useNotificationsStore: () => ({ addNotification }) }));
vi.mock('axios', () => ({ default: { get: vi.fn(), post: vi.fn() } }));

const axiosGet = vi.mocked(axios.get);
const axiosPost = vi.mocked(axios.post);

const ORG_URL = 'https://app.example.test/profitability/organizations/org-1';

const labels = {
    common: { load_error: 'Couldn’t load.', try_again: 'Try again' },
    admin: {
        hr: {
            title: 'HR app',
            not_connected: 'Not connected yet.',
            helper: 'Read every hour from :host.',
            helper_first: 'Nothing changes until you apply.',
            last_success: 'Last read: :date',
            last_failure: 'The read of :date failed.',
            preview_button: 'Preview',
            sync_now: 'Sync now',
            apply: 'Apply',
            synced: 'Synced.',
            reasons: { key: 'The key is wrong.', unavailable: 'It did not answer.' },
            skip: { former: 'removed here before' },
            preview: {
                new: 'Will be added: :n',
                new_help: 'As Employee.',
                matched: 'Already here: :n',
                skipped: 'Left out: :n',
                without_hours: 'Without weekly hours: :n',
                without_hours_help: 'Fill them in there.',
                totals: ':linked linked, :absences absences, :holidays holidays',
                effect: 'Applying replaces the hours.',
            },
        },
    },
};

function status(overrides: Record<string, unknown> = {}) {
    return {
        data: {
            data: {
                configured: true,
                host: 'hr.example.test',
                enabled: true,
                last_success_at: '2027-03-10T10:00:00Z',
                last_failure: null,
                ...overrides,
            },
        },
    };
}

const PREVIEW = {
    data: {
        data: {
            new: [{ name: 'Ada', email: 'ada@example.test' }],
            matched: [],
            skipped: [{ name: 'Bob', reason: 'former' }],
            linked: 2,
            without_hours: ['Ada'],
            absences: 3,
            holidays: 14,
        },
    },
};

let wrapper: VueWrapper | null = null;

async function mountCard() {
    wrapper = mount(HrSyncCard, {
        global: {
            plugins: [
                [
                    VueQueryPlugin,
                    {
                        queryClient: new QueryClient({
                            defaultOptions: { queries: { retry: false } },
                        }),
                    },
                ],
            ],
        },
    });
    await flushPromises();
    return wrapper;
}

const id = (name: string) => `[data-testid="profitability-settings-hr${name}"]`;

describe('HrSyncCard', () => {
    beforeEach(() => {
        vi.clearAllMocks();
        pageProps.profitability = { labels, organization_url: ORG_URL };
        window.getTimezoneSetting = () => 'UTC';
    });

    afterEach(() => {
        wrapper?.unmount();
        wrapper = null;
    });

    it('says it is not connected without a key on the server', async () => {
        axiosGet.mockResolvedValue(status({ configured: false, host: null, enabled: false }));
        const card = await mountCard();
        expect(card.find(id('-off')).text()).toBe('Not connected yet.');
        expect(card.find(id('-preview-button')).exists()).toBe(false);
    });

    it('asks for a preview before the first apply', async () => {
        axiosGet.mockResolvedValue(status({ enabled: false, last_success_at: null }));
        axiosPost.mockResolvedValue(PREVIEW);
        const card = await mountCard();
        expect(card.find(id('-sync')).exists()).toBe(false);

        await card.find(id('-preview-button')).trigger('click');
        await flushPromises();

        expect(axiosPost).toHaveBeenCalledWith(`${ORG_URL}/settings/hr/preview`);
        const text = card.find(id('-preview')).text();
        expect(text).toContain('Will be added: 1');
        expect(text).toContain('Ada · ada@example.test');
        expect(text).toContain('Bob: removed here before');
        expect(text).toContain('2 linked, 3 absences, 14 holidays');
        expect(card.find('[data-group="matched"]').exists()).toBe(false);

        await card.find(id('-sync')).trigger('click');
        await flushPromises();
        expect(axiosPost).toHaveBeenLastCalledWith(`${ORG_URL}/settings/hr/sync`);
        expect(addNotification).toHaveBeenCalledWith('success', 'Synced.');
        expect(card.find(id('-preview')).exists()).toBe(false);
    });

    it('shows the last read, and why the last one failed', async () => {
        axiosGet.mockResolvedValue(
            status({ last_failure: { at: '2027-03-10T11:10:00Z', reason: 'unavailable' } })
        );
        const card = await mountCard();
        expect(card.find(id('-last')).text()).toBe('Last read: 10 Mar 2027, 10:00');
        expect(card.find(id('-failure')).text()).toBe(
            'The read of 10 Mar 2027, 11:10 failed. It did not answer.'
        );
    });

    it('keeps the preview and says why when applying fails', async () => {
        axiosGet.mockResolvedValue(status());
        axiosPost.mockResolvedValueOnce(PREVIEW);
        const card = await mountCard();
        await card.find(id('-preview-button')).trigger('click');
        await flushPromises();
        axiosPost.mockRejectedValueOnce({ response: { status: 503, data: { reason: 'key' } } });
        await card.find(id('-sync')).trigger('click');
        await flushPromises();
        expect(card.find(id('-failure')).text()).toBe('The key is wrong.');
        expect(card.find(id('-preview')).exists()).toBe(true);
        expect(addNotification).not.toHaveBeenCalled();
    });

    it('rejects malformed bodies and unknown reasons', () => {
        expect(parseHrStatus(null)).toBeNull();
        expect(parseHrPreview({ data: 'x' })).toBeNull();
        expect(hrFailureReason(new Error('Network Error'))).toBe('unavailable');
        expect(hrFailureReason({ response: { data: { reason: 'other' } } })).toBe('unavailable');
    });
});
