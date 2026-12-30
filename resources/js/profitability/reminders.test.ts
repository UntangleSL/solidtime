import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils';
import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query';
import { defineComponent, h, type Component } from 'vue';
import axios from 'axios';
import ReminderEmailsForm from './ReminderEmailsForm.vue';
import ReminderSettingsCard from './ReminderSettingsCard.vue';
import RemindersPage from './RemindersPage.vue';
import { parseReminders, useRemindersNav, type RemindersNav } from './remindersApi';

const { pageProps, addNotification } = vi.hoisted(() => ({
    pageProps: {} as Record<string, unknown>,
    addNotification: vi.fn(),
}));

vi.mock('@inertiajs/vue3', async () => {
    const { h: create } = await import('vue');
    return {
        usePage: () => ({ props: pageProps }),
        Link: {
            props: ['href'],
            setup(props: { href: string }, { slots }: { slots: { default?: () => unknown } }) {
                return () => create('a', { href: props.href }, slots.default?.() as never);
            },
        },
    };
});
vi.mock('@/Layouts/AppLayout.vue', () => ({
    default: { template: '<div><slot /></div>' },
}));
vi.mock('@/utils/useUser', () => ({ getCurrentOrganizationId: () => 'org-1' }));
vi.mock('@/utils/notification', () => ({ useNotificationsStore: () => ({ addNotification }) }));
vi.mock('axios', () => ({ default: { get: vi.fn(), post: vi.fn(), put: vi.fn() } }));

const axiosGet = vi.mocked(axios.get);
const axiosPost = vi.mocked(axios.post);
const axiosPut = vi.mocked(axios.put);

const ORG_URL = 'https://app.example.test/profitability/organizations/org-1';
const EMAILS_URL = 'https://app.example.test/profitability/me/reminder-emails';

const ITEM = {
    kind: 'missing_hours',
    title: '10 h missing last week',
    detail: '1 Mar 2027 to 7 Mar 2027',
    action: 'Log hours',
    url: 'https://app.example.test/calendar?date=2027-03-01',
};

let wrapper: VueWrapper | null = null;

async function open(component: Component) {
    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    wrapper = mount(component, {
        attachTo: document.body,
        global: { plugins: [[VueQueryPlugin, { queryClient }]] },
    });
    await flushPromises();
    return wrapper;
}

function answer(data: unknown) {
    return { data: { data } };
}

beforeEach(() => {
    vi.clearAllMocks();
    pageProps.workPlanning = {
        enabled: true,
        nav: 'Notifications',
        urls: {
            reminders: `${ORG_URL}/me/reminders`,
            reminders_page: 'https://app.example.test/notifications',
            reminder_emails: EMAILS_URL,
        },
        labels: {
            reminders: {
                title: 'Notifications',
                empty_title: 'You are up to date',
                emails: { off: 'Not being sent yet.', save: 'Save', save_error: 'Not saved.' },
            },
        },
    };
    pageProps.profitability = {
        enabled: true,
        organization_url: ORG_URL,
        labels: {
            admin: {
                reminders: {
                    is_off: 'Emails are off.',
                    is_on: 'On since :date.',
                    turn_on: 'Turn on for everyone',
                    turn_off: 'Turn off',
                    test_sent: 'Test sent to :email.',
                    test_failed: 'It could not be sent.',
                    turned_on: 'Turned on.',
                },
            },
        },
    };
});

afterEach(() => {
    wrapper?.unmount();
    wrapper = null;
});

describe('reminders', () => {
    it('refuses a malformed answer', () => {
        expect(parseReminders({ data: [ITEM] })).toEqual([ITEM]);
        expect(parseReminders({ data: [{ ...ITEM, url: null }] })).toBeNull();
        expect(parseReminders('login page')).toBeNull();
    });

    it('lists each pending item with the link that solves it', async () => {
        axiosGet.mockResolvedValue(answer([ITEM]));
        const page = await open(RemindersPage);
        const row = page.get('[data-testid="reminder"]');
        expect(row.text()).toContain('10 h missing last week');
        expect(row.get('a').attributes('href')).toBe(ITEM.url);
        expect(row.get('a').text()).toBe('Log hours');
    });

    it('says so when nothing is pending, and never when the read failed', async () => {
        axiosGet.mockResolvedValue(answer([]));
        const page = await open(RemindersPage);
        expect(page.get('[data-testid="reminders-empty"]').text()).toContain('You are up to date');
        page.unmount();

        vi.useFakeTimers();
        axiosGet.mockRejectedValue(new Error('offline'));
        const failed = await open(RemindersPage);
        await vi.advanceTimersByTimeAsync(1000);
        vi.useRealTimers();
        expect(failed.find('[data-testid="reminders-error"]').exists()).toBe(true);
        expect(failed.find('[data-testid="reminders-empty"]').exists()).toBe(false);
    });

    it('shows the count in the sidebar, and no item without a member', async () => {
        axiosGet.mockResolvedValue(answer([ITEM, ITEM]));
        let nav: RemindersNav | null = null;
        const probe = defineComponent(() => {
            const item = useRemindersNav();
            return () => {
                nav = item.value;
                return h('i');
            };
        });
        (await open(probe)).unmount();
        expect(nav).toMatchObject({ visible: true, title: 'Notifications (2)' });

        pageProps.workPlanning = { enabled: false };
        axiosGet.mockClear();
        await open(probe);
        expect(nav).toMatchObject({ visible: false });
        expect(axiosGet).not.toHaveBeenCalled();
    });
});

describe('reminder emails of a person', () => {
    it('saves the choice', async () => {
        axiosGet.mockResolvedValue(answer({ weekly: true, closing: false, enabled: false }));
        axiosPut.mockResolvedValue(answer({ weekly: false, closing: false, enabled: false }));
        const form = await open(ReminderEmailsForm);
        expect(form.text()).toContain('Not being sent yet.');
        await form.get('#reminder_weekly_email').trigger('click');
        await form.get('form').trigger('submit');
        await flushPromises();
        expect(axiosPut).toHaveBeenCalledWith(EMAILS_URL, { weekly: false, closing: false });
    });

    it('stays hidden until the choice is known', async () => {
        axiosGet.mockReturnValue(new Promise(() => {}));
        const form = await open(ReminderEmailsForm);
        expect(form.find('form').exists()).toBe(false);
    });
});

describe('reminder emails of the organization', () => {
    it('sends a test and tells where it went or that it failed', async () => {
        axiosGet.mockResolvedValue(answer({ enabled_at: null }));
        axiosPost.mockResolvedValueOnce(answer({ email: 'ada@example.test' }));
        const card = await open(ReminderSettingsCard);
        const button = card.get('[data-testid="profitability-settings-reminders-test"]');
        await button.trigger('click');
        await flushPromises();
        expect(axiosPost).toHaveBeenCalledWith(`${ORG_URL}/settings/reminders/test`);
        expect(addNotification).toHaveBeenCalledWith('success', 'Test sent to ada@example.test.');

        axiosPost.mockRejectedValueOnce(new Error('503'));
        await button.trigger('click');
        await flushPromises();
        expect(card.text()).toContain('It could not be sent.');
    });

    it('turns the emails on', async () => {
        axiosGet.mockResolvedValueOnce(answer({ enabled_at: null }));
        axiosGet.mockResolvedValue(answer({ enabled_at: '2027-03-08T08:00:00Z' }));
        axiosPut.mockResolvedValue(answer({ enabled_at: '2027-03-08T08:00:00Z' }));
        const card = await open(ReminderSettingsCard);
        expect(card.text()).toContain('Emails are off.');
        await card.get('[data-testid="profitability-settings-reminders-switch"]').trigger('click');
        await flushPromises();
        expect(axiosPut).toHaveBeenCalledWith(`${ORG_URL}/settings/reminders`, { enabled: true });
        expect(card.text()).toContain('On since 8 Mar 2027.');
        expect(card.text()).toContain('Turn off');
    });
});
