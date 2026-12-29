import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { computed } from 'vue';
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils';
import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query';
import axios from 'axios';
import { Select } from '@/packages/ui/src/select';
import PeopleSettingsCard from './PeopleSettingsCard.vue';

const { pageProps, addNotification } = vi.hoisted(() => ({
    pageProps: {} as Record<string, unknown>,
    addNotification: vi.fn(),
}));

vi.mock('@inertiajs/vue3', () => ({ usePage: () => ({ props: pageProps }) }));
vi.mock('@/utils/useUser', () => ({ getCurrentOrganizationId: () => 'org-1' }));
vi.mock('@/utils/useOrganizationQuery', () => ({
    useOrganizationQuery: () => ({
        organization: computed(() => ({
            number_format: 'comma-point',
            currency_format: 'symbol-before',
            currency_symbol: '€',
        })),
    }),
}));
vi.mock('@/utils/notification', () => ({ useNotificationsStore: () => ({ addNotification }) }));
vi.mock('axios', () => ({
    default: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() },
}));

const axiosGet = vi.mocked(axios.get);
const axiosPut = vi.mocked(axios.put);

const ORG_URL = 'https://app.example.test/profitability/organizations/org-1';

const labels = {
    common: {
        no_minimum: 'No minimum hours',
        former_member: 'Former member',
        load_error: 'Couldn’t load profitability figures.',
        try_again: 'Try again',
        save_error: 'Couldn’t save your changes. Nothing was changed. Try again.',
    },
    admin: {
        calendars: {
            person_column: 'Holiday calendar',
            no_calendar: 'No calendar',
            create_first: 'Create a holiday calendar first.',
            person_select_aria: 'Holiday calendar for :name',
            toasts: { person_updated: 'Holiday calendar updated.' },
        },
        days_off: {
            overrides_legend: 'Overrides',
            open_aria: 'Days off and overrides for :name',
        },
        settings: {
            people_title: 'People',
            people_columns: {
                person: 'Person',
                role: 'Role',
                hourly_cost: 'Hourly cost',
                working_week: 'Working week',
                target: 'Target',
                since: 'Since',
            },
            per_hour: ':value / h',
            edit_aria: 'Edit :name',
            not_set: 'Not set',
            not_set_tooltip: 'Margins and chargeability are incomplete without this.',
            dialog: { close: 'Close person settings', cost_legend: 'Hourly cost' },
        },
    },
};

function person(overrides: Record<string, unknown> = {}) {
    return {
        member_id: 'm-1',
        name: 'Ana',
        role: 'admin',
        is_placeholder: false,
        hourly_cost_cents: 4500,
        weekly_seconds: 144000,
        target_percent: 75,
        since: '2026-11-01',
        cost_rates: [{ id: 'r-1', effective_from: '2026-11-01', hourly_cost_cents: 4500 }],
        work_weeks: [
            { id: 'w-1', effective_from: '2026-01-01', weekly_seconds: 144000, target_percent: 75 },
        ],
        ...overrides,
    };
}

const people = [
    person(),
    person({
        member_id: 'm-2',
        name: 'Bruno',
        role: 'employee',
        hourly_cost_cents: null,
        since: '2026-01-01',
        cost_rates: [],
    }),
    person({
        member_id: 'm-3',
        name: 'Carla',
        role: 'placeholder',
        is_placeholder: true,
        hourly_cost_cents: null,
        weekly_seconds: null,
        target_percent: null,
        since: null,
        cost_rates: [],
        work_weeks: [],
    }),
];

const calendars = [
    { id: 'cal-mad', name: 'Madrid 2027', holidays_count: 12, people_count: 1 },
    { id: 'cal-bcn', name: 'Barcelona 2027', holidays_count: 13, people_count: 1 },
];

let calendarsPayload: { data: unknown[]; meta: { member_calendars: unknown[] } };

function serveCalendars(
    rows: unknown[] = calendars,
    links: unknown[] = [
        { member_id: 'm-1', calendar_id: 'cal-mad' },
        { member_id: 'm-2', calendar_id: 'cal-bcn' },
    ]
) {
    calendarsPayload = { data: rows, meta: { member_calendars: links } };
}

const daysOffPayload = {
    data: {
        calendar: { id: 'cal-bcn', name: 'Barcelona 2027' },
        days_off: [],
        holidays: [],
    },
    meta: { year: 2027, today: '2027-02-12', current_month: '2027-02-01' },
};

let wrapper: VueWrapper | null = null;

async function mountCard() {
    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    wrapper = mount(PeopleSettingsCard, {
        attachTo: document.body,
        global: { plugins: [[VueQueryPlugin, { queryClient }]] },
    });
    await flushPromises();
    return wrapper;
}

function rows(): HTMLElement[] {
    return Array.from(
        document.body.querySelectorAll<HTMLElement>(
            '[data-testid="profitability-settings-person-row"]'
        )
    );
}

function calendarSelect(memberId: string): HTMLElement {
    const element = row(memberId).querySelector<HTMLElement>(
        '[data-testid="profitability-settings-person-calendar"]'
    );
    if (!element) throw new Error(`No calendar select in ${memberId}`);
    return element;
}

function selectOf(memberId: string) {
    const index = rows().findIndex((element) => element.dataset.memberId === memberId);
    const select = wrapper?.findAllComponents(Select)[index];
    if (!select) throw new Error(`No Select for ${memberId}`);
    return select;
}

function row(memberId: string): HTMLElement {
    const found = rows().find((element) => element.dataset.memberId === memberId);
    if (!found) throw new Error(`No row ${memberId}`);
    return found;
}

beforeEach(() => {
    vi.clearAllMocks();
    window.history.replaceState(null, '', '/profitability?view=settings');
    pageProps.profitability = {
        enabled: true,
        views: ['projects', 'settings'],
        organization_url: ORG_URL,
        labels,
    };
    pageProps.workPlanning = {
        enabled: true,
        labels: {
            days_off: {
                title_self: 'My days off',
                title_admin: ':name: days off and overrides',
                close: 'Close days off',
            },
        },
    };
    serveCalendars();
    axiosGet.mockImplementation(async (url: string) => {
        if (url === `${ORG_URL}/settings/calendars`) return { data: calendarsPayload };
        if (url.includes('/overrides')) return { data: { data: [], meta: { year: 2027 } } };
        if (url.includes('/days-off')) return { data: daysOffPayload };
        return { data: { data: people } };
    });
});

afterEach(() => {
    wrapper?.unmount();
    wrapper = null;
    document.body.innerHTML = '';
});

describe('PeopleSettingsCard', () => {
    it('reads the people settings endpoint and lists every member', async () => {
        await mountCard();
        expect(axiosGet).toHaveBeenCalledWith(`${ORG_URL}/settings/people`);
        expect(rows()).toHaveLength(3);
        expect(document.body.textContent).toContain('People');
    });

    it('shows the current cost, working week, target, role and since date', async () => {
        await mountCard();
        const text = row('m-1').textContent ?? '';
        expect(text).toContain('Admin');
        expect(text).toContain('€45.00 / h');
        expect(text).toContain('40 h');
        expect(text).toContain('75 %');
        expect(text).toContain('1.11.2026');
        expect(row('m-1').querySelector('[data-testid="profitability-settings-not-set"]')).toBe(
            null
        );
    });

    it('flags a missing cost or working week as Not set with the amber icon and its tooltip label', async () => {
        await mountCard();
        const bruno = row('m-2').querySelectorAll('[data-testid="profitability-settings-not-set"]');
        expect(bruno).toHaveLength(1);
        expect(bruno[0]?.textContent).toContain('Not set');
        const icon = bruno[0]?.querySelector('svg');
        expect(icon?.getAttribute('class')).toContain('text-amber-800');
        expect(icon?.getAttribute('aria-label')).toBe(
            'Margins and chargeability are incomplete without this.'
        );

        const carla = row('m-3').querySelectorAll('[data-testid="profitability-settings-not-set"]');
        expect(carla).toHaveLength(2);
    });

    it('shows No minimum hours and no target, without the Not set warning', async () => {
        axiosGet.mockImplementation(async (url: string) =>
            url === `${ORG_URL}/settings/calendars`
                ? { data: calendarsPayload }
                : {
                      data: {
                          data: [
                              person({ weekly_seconds: 0, target_percent: null, no_minimum: true }),
                              person({ member_id: 'm-2', target_percent: null }),
                          ],
                      },
                  }
        );
        await mountCard();
        const cells = (memberId: string) =>
            Array.from(row(memberId).querySelectorAll('td')).map((cell) =>
                cell.textContent?.trim()
            );
        expect(cells('m-1').slice(3, 5)).toEqual(['No minimum hours', '--']);
        expect(cells('m-2').slice(3, 5)).toEqual(['40 h', '--']);
        expect(document.querySelector('[data-testid="profitability-settings-not-set"]')).toBe(null);
    });

    it('lists placeholders with the Former member badge', async () => {
        await mountCard();
        expect(
            row('m-3').querySelector('[data-testid="profitability-former-member"]')?.textContent
        ).toContain('Former member');
        expect(row('m-1').querySelector('[data-testid="profitability-former-member"]')).toBe(null);
    });

    it('opens the person dialog from the labelled edit button', async () => {
        await mountCard();
        const edit = row('m-2').querySelector<HTMLElement>(
            '[data-testid="profitability-settings-edit-person"]'
        );
        expect(edit?.getAttribute('aria-label')).toBe('Edit Bruno');
        edit?.click();
        await flushPromises();
        const dialog = document.body.querySelector('[data-testid="profitability-person-dialog"]');
        expect(dialog).not.toBe(null);
        expect(document.body.querySelector('[role="dialog"]')?.textContent).toContain('Bruno');
    });

    it('opens the dialog of the person named in ?member=', async () => {
        window.history.replaceState(null, '', '/profitability?view=settings&member=m-3');
        await mountCard();
        expect(document.body.querySelector('[role="dialog"]')?.textContent).toContain('Carla');
    });

    it('shows each person’s holiday calendar in its own column, with No calendar as a neutral value', async () => {
        await mountCard();
        expect(axiosGet).toHaveBeenCalledWith(`${ORG_URL}/settings/calendars`);
        expect(document.body.querySelector('thead')?.textContent).toContain('Holiday calendar');
        expect(selectOf('m-1').props('modelValue')).toBe('cal-mad');
        expect(selectOf('m-2').props('modelValue')).toBe('cal-bcn');
        expect(selectOf('m-3').props('modelValue')).toBe('none');
        expect(calendarSelect('m-1').getAttribute('aria-label')).toBe('Holiday calendar for Ana');
        expect(calendarSelect('m-1').textContent).toContain('Madrid 2027');

        // Carla has no calendar: secondary text, never the amber "Not set" of a missing cost.
        const carla = calendarSelect('m-3');
        expect(carla.textContent).toContain('No calendar');
        expect(carla.getAttribute('class')).toContain('text-text-secondary');
        expect(carla.querySelector('.text-amber-800')).toBe(null);
        const cell = carla.closest('td');
        expect(cell?.textContent).not.toContain('Not set');
        expect(cell?.querySelector('[data-testid="profitability-settings-not-set"]')).toBe(null);
        expect(calendarSelect('m-1').getAttribute('class')).not.toContain('text-text-secondary');
    });

    it('saves a new calendar on change with the row’s member id and toasts', async () => {
        axiosPut.mockImplementation(async () => {
            serveCalendars(calendars, [
                { member_id: 'm-1', calendar_id: 'cal-mad' },
                { member_id: 'm-2', calendar_id: 'cal-bcn' },
                { member_id: 'm-3', calendar_id: 'cal-mad' },
            ]);
            return { data: { data: { member_id: 'm-3', calendar_id: 'cal-mad' } } };
        });
        await mountCard();
        selectOf('m-3').vm.$emit('update:modelValue', 'cal-mad');
        await flushPromises();

        expect(axiosPut).toHaveBeenCalledTimes(1);
        expect(axiosPut).toHaveBeenCalledWith(`${ORG_URL}/settings/people/m-3/calendar`, {
            calendar_id: 'cal-mad',
        });
        expect(addNotification).toHaveBeenCalledWith('success', 'Holiday calendar updated.');
        expect(selectOf('m-3').props('modelValue')).toBe('cal-mad');
    });

    it('sends null when No calendar is chosen', async () => {
        axiosPut.mockImplementation(async () => {
            serveCalendars(calendars, [{ member_id: 'm-2', calendar_id: 'cal-bcn' }]);
            return { data: { data: { member_id: 'm-1', calendar_id: null } } };
        });
        await mountCard();
        selectOf('m-1').vm.$emit('update:modelValue', 'none');
        await flushPromises();

        expect(axiosPut).toHaveBeenCalledWith(`${ORG_URL}/settings/people/m-1/calendar`, {
            calendar_id: null,
        });
        expect(addNotification).toHaveBeenCalledWith('success', 'Holiday calendar updated.');
        expect(selectOf('m-1').props('modelValue')).toBe('none');
    });

    it('does not save when the same calendar is chosen again', async () => {
        await mountCard();
        selectOf('m-1').vm.$emit('update:modelValue', 'cal-mad');
        await flushPromises();
        expect(axiosPut).not.toHaveBeenCalled();
    });

    it('keeps the previous calendar and toasts the save error when the change fails', async () => {
        let reject: (error: Error) => void = () => undefined;
        axiosPut.mockImplementation(
            () =>
                new Promise((_resolve, rejectRequest) => {
                    reject = rejectRequest;
                })
        );
        await mountCard();
        selectOf('m-2').vm.$emit('update:modelValue', 'cal-mad');
        await flushPromises();
        // While the request runs the chosen value shows and the select is disabled.
        expect(selectOf('m-2').props('modelValue')).toBe('cal-mad');
        expect(selectOf('m-2').props('disabled')).toBe(true);

        reject(new Error('network'));
        await flushPromises();
        expect(addNotification).toHaveBeenCalledWith(
            'error',
            'Couldn’t save your changes. Nothing was changed. Try again.'
        );
        expect(addNotification).not.toHaveBeenCalledWith('success', expect.anything());
        expect(selectOf('m-2').props('modelValue')).toBe('cal-bcn');
        expect(selectOf('m-2').props('disabled')).toBe(false);
    });

    it('disables the select with the No calendar placeholder and a tooltip when there are no calendars', async () => {
        serveCalendars([], []);
        await mountCard();
        for (const memberId of ['m-1', 'm-2', 'm-3']) {
            expect(selectOf(memberId).props('disabled')).toBe(true);
            expect(selectOf(memberId).props('modelValue')).toBe(undefined);
            expect(calendarSelect(memberId).textContent).toContain('No calendar');
        }
        const cell = row('m-1').querySelector<HTMLElement>(
            '[data-testid="profitability-settings-calendar-cell"]'
        );
        expect(cell?.getAttribute('tabindex')).toBe('0');
        cell?.focus();
        await vi.waitFor(() =>
            expect(document.body.querySelector('[role="tooltip"]')?.textContent).toContain(
                'Create a holiday calendar first.'
            )
        );
    });

    it('opens the days off dialog in admin mode for the clicked person', async () => {
        await mountCard();
        const button = row('m-2').querySelector<HTMLElement>(
            '[data-testid="profitability-settings-days-off"]'
        );
        expect(button?.getAttribute('aria-label')).toBe('Days off and overrides for Bruno');
        expect(document.body.querySelector('[data-testid="profitability-days-off-dialog"]')).toBe(
            null
        );
        button?.click();
        await flushPromises();

        const dialog = document.body.querySelector('[role="dialog"]');
        expect(dialog?.querySelector('[data-testid="profitability-days-off-dialog"]')).not.toBe(
            null
        );
        expect(dialog?.textContent).toContain('Bruno: days off and overrides');
        // Admin mode: the person's own URLs and the Overrides section, never the self endpoint.
        const urls = axiosGet.mock.calls.map(([url]) => String(url));
        expect(urls.some((url) => url.startsWith(`${ORG_URL}/settings/people/m-2/days-off`))).toBe(
            true
        );
        expect(urls.some((url) => url.startsWith(`${ORG_URL}/settings/people/m-2/overrides`))).toBe(
            true
        );
        expect(dialog?.querySelector('[data-testid="profitability-days-off-overrides"]')).not.toBe(
            null
        );
        // The person settings dialog stays closed.
        expect(document.body.querySelector('[data-testid="profitability-person-dialog"]')).toBe(
            null
        );
    });

    it('closes the days off dialog and returns the focus to the row button', async () => {
        await mountCard();
        const button = row('m-1').querySelector<HTMLElement>(
            '[data-testid="profitability-settings-days-off"]'
        );
        button?.click();
        await flushPromises();
        document.body
            .querySelector<HTMLElement>('[data-testid="profitability-days-off-close"]')
            ?.click();
        await flushPromises();
        await vi.waitFor(() =>
            expect(
                document.body.querySelector('[data-testid="profitability-days-off-dialog"]')
            ).toBe(null)
        );
        await vi.waitFor(() =>
            expect(document.activeElement?.getAttribute('data-testid')).toBe(
                'profitability-settings-days-off'
            )
        );
        expect(document.activeElement?.closest('tr')?.dataset.memberId).toBe('m-1');
    });

    it('shows the load error with a retry', async () => {
        axiosGet.mockReset();
        axiosGet.mockRejectedValue(new Error('network'));
        await mountCard();
        // The query retries once after 300 ms before it reports the error.
        await vi.waitFor(() =>
            expect(
                document.body.querySelector('[data-testid="profitability-settings-people-error"]')
                    ?.textContent
            ).toContain('Couldn’t load profitability figures.')
        );
    });
});
