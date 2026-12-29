import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils';
import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query';
import axios from 'axios';
import DatePicker from '@/packages/ui/src/Input/DatePicker.vue';
import { Select } from '@/packages/ui/src/select';
import HolidayCalendarDialog from './HolidayCalendarDialog.vue';

const { pageProps, addNotification } = vi.hoisted(() => ({
    pageProps: {} as Record<string, unknown>,
    addNotification: vi.fn(),
}));

vi.mock('@inertiajs/vue3', () => ({ usePage: () => ({ props: pageProps }) }));
vi.mock('@/utils/useUser', () => ({ getCurrentOrganizationId: () => 'org-1' }));
vi.mock('@/utils/notification', () => ({ useNotificationsStore: () => ({ addNotification }) }));
vi.mock('axios', () => ({
    default: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() },
}));

const axiosGet = vi.mocked(axios.get);
const axiosPost = vi.mocked(axios.post);
const axiosPut = vi.mocked(axios.put);
const axiosDelete = vi.mocked(axios.delete);

const ORG_URL = 'https://app.example.test/profitability/organizations/org-1';
const BASE = `${ORG_URL}/settings/calendars`;
const DUPLICATE_DATE = 'This calendar already has a holiday on this date.';
const DUPLICATE_NAME = 'There is already a calendar with this name.';

const labels = {
    common: {
        save_error: 'Couldn’t save your changes.',
        load_error: 'Couldn’t load profitability figures.',
        try_again: 'Try again',
    },
    admin: {
        calendars: {
            name: 'Calendar name',
            rename: 'Rename calendar',
            used_by: 'People using this calendar: :n',
            holidays_legend: 'Holidays',
            year: 'Year',
            date: 'Date',
            holiday_name: 'Holiday name',
            add_holiday: 'Add holiday',
            add_helper: 'Adding a holiday lowers available hours for everyone on this calendar.',
            weekend_badge: 'Weekend',
            weekend_tooltip: 'Falls on a weekend, so it changes nothing.',
            holidays_empty: 'No holidays in :year yet.',
            delete_holiday_aria: 'Delete holiday :name on :date',
            close: 'Close holiday calendar',
            toasts: {
                renamed: 'Holiday calendar renamed.',
                holiday_added: 'Holiday added.',
                holiday_deleted: 'Holiday deleted.',
            },
            delete_holiday: {
                title: 'Delete this holiday?',
                body: ':name on :date will count as a working day again for everyone on this calendar.',
                keep: 'Keep holiday',
                confirm: 'Delete holiday',
            },
        },
    },
};

const HOLIDAYS = [
    { id: 'h-3', date: '2028-01-06', name: 'Reyes', is_weekend: false },
    { id: 'h-2', date: '2027-05-01', name: 'Fiesta del Trabajo', is_weekend: true },
    { id: 'h-1', date: '2027-01-01', name: 'Año Nuevo', is_weekend: false },
];

function detail(holidays: unknown[] = HOLIDAYS) {
    return { data: { data: { id: 'c-1', name: 'Madrid', people_count: 4, holidays } } };
}

let wrapper: VueWrapper | null = null;

async function mountDialog(holidays: unknown[] = HOLIDAYS) {
    axiosGet.mockResolvedValue(detail(holidays));
    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    wrapper = mount(HolidayCalendarDialog, {
        props: { show: true, calendarId: 'c-1' },
        attachTo: document.body,
        global: { plugins: [[VueQueryPlugin, { queryClient }]] },
    });
    await flushPromises();
    return wrapper;
}

function byTestId(testid: string): HTMLElement[] {
    return Array.from(document.body.querySelectorAll<HTMLElement>(`[data-testid="${testid}"]`));
}

function one(testid: string): HTMLElement {
    const element = byTestId(testid)[0];
    if (!element) throw new Error(`No element ${testid}`);
    return element;
}

async function click(testid: string, index = 0) {
    const element = byTestId(testid)[index];
    if (!element) throw new Error(`No element ${testid}[${index}]`);
    element.click();
    await flushPromises();
}

async function type(testid: string, value: string) {
    const input = one(testid) as HTMLInputElement;
    input.value = value;
    input.dispatchEvent(new Event('input'));
    await flushPromises();
}

async function pressEnter(testid: string) {
    one(testid).dispatchEvent(
        new KeyboardEvent('keydown', { key: 'Enter', bubbles: true, cancelable: true })
    );
    await flushPromises();
}

// The text pieces of each holiday row, joined by one space ("Fri 1 Jan 2027 Año Nuevo").
function rowTexts(): string[] {
    return byTestId('profitability-holiday-row').map((row) => {
        const walker = document.createTreeWalker(row, NodeFilter.SHOW_TEXT);
        const parts: string[] = [];
        for (let node = walker.nextNode(); node !== null; node = walker.nextNode()) {
            const text = (node.textContent ?? '').trim();
            if (text !== '') parts.push(text);
        }
        return parts.join(' ');
    });
}

// Vue drops an event whose timestamp is not later than its listener's attach time; with Date
// frozen, the Modal's capture listener stamps the keydown first and the input listener never runs.
// Keyboard tests therefore use the real clock (they do not depend on the current year).
function useRealClock() {
    vi.useRealTimers();
}

function unprocessable(field: string, message: string) {
    return { response: { status: 422, data: { message, errors: { [field]: [message] } } } };
}

beforeEach(() => {
    vi.clearAllMocks();
    vi.useFakeTimers({ toFake: ['Date'] });
    vi.setSystemTime(new Date('2027-03-15T12:00:00Z'));
    pageProps.profitability = {
        enabled: true,
        views: ['settings'],
        organization_url: ORG_URL,
        labels,
    };
    axiosPost.mockResolvedValue({
        status: 201,
        data: { data: { id: 'h-9', date: '2027-12-08', name: 'Inmaculada', is_weekend: false } },
    });
    axiosPut.mockResolvedValue({ status: 200, data: {} });
    axiosDelete.mockResolvedValue({ status: 204, data: '' });
});

afterEach(() => {
    wrapper?.unmount();
    wrapper = null;
    vi.useRealTimers();
    document.body.innerHTML = '';
});

describe('HolidayCalendarDialog', () => {
    it('shows the calendar name and how many people use it', async () => {
        await mountDialog();
        expect(axiosGet).toHaveBeenCalledWith(`${BASE}/c-1`);
        expect(document.body.textContent).toContain('Madrid');
        expect(one('profitability-calendar-used-by').textContent).toContain(
            'People using this calendar: 4'
        );
    });

    it('shows the rename button only after the name changed, then renames on its own', async () => {
        await mountDialog();
        expect(byTestId('profitability-calendar-rename')).toHaveLength(0);
        await type('profitability-calendar-rename-input', 'Madrid ');
        expect(byTestId('profitability-calendar-rename')).toHaveLength(0);
        await type('profitability-calendar-rename-input', 'Madrid capital');
        expect(byTestId('profitability-calendar-rename')).toHaveLength(1);

        await click('profitability-calendar-rename');
        expect(axiosPut).toHaveBeenCalledWith(`${BASE}/c-1`, { name: 'Madrid capital' });
        expect(addNotification).toHaveBeenCalledWith('success', 'Holiday calendar renamed.');
    });

    it('shows a duplicate name 422 under the name field', async () => {
        useRealClock();
        axiosPut.mockRejectedValueOnce(unprocessable('name', DUPLICATE_NAME));
        await mountDialog();
        await type('profitability-calendar-rename-input', 'Valencia');
        await pressEnter('profitability-calendar-rename-input');
        expect(axiosPut).toHaveBeenCalledWith(`${BASE}/c-1`, { name: 'Valencia' });
        expect(one('profitability-calendar-rename-error').textContent).toContain(DUPLICATE_NAME);
        expect(addNotification).not.toHaveBeenCalled();
    });

    it('opens on the current year, ascending, and the year select filters the list', async () => {
        const dialog = await mountDialog();
        expect(rowTexts()).toEqual([
            'Fri 1 Jan 2027 Año Nuevo',
            'Sat 1 May 2027 Fiesta del Trabajo Weekend',
        ]);

        dialog.findComponent(Select).vm.$emit('update:modelValue', '2028');
        await flushPromises();
        expect(rowTexts()).toEqual(['Thu 6 Jan 2028 Reyes']);

        dialog.findComponent(Select).vm.$emit('update:modelValue', '2029');
        await flushPromises();
        expect(byTestId('profitability-holiday-row')).toHaveLength(0);
        expect(one('profitability-holidays-empty').textContent).toContain(
            'No holidays in 2029 yet.'
        );
    });

    it('opens on the first holiday year when the current year has none', async () => {
        const dialog = await mountDialog([
            { id: 'h-0', date: '2025-12-25', name: 'Navidad', is_weekend: false },
        ]);
        expect(rowTexts()).toEqual(['Thu 25 Dec 2025 Navidad']);
        expect(dialog.findComponent(Select).props('modelValue')).toBe('2025');
    });

    it('opens on the current year when the calendar has no holidays', async () => {
        await mountDialog([]);
        expect(one('profitability-holidays-empty').textContent).toContain(
            'No holidays in 2027 yet.'
        );
    });

    it('adds a holiday with Enter in the name; the name clears and the date stays', async () => {
        useRealClock();
        const dialog = await mountDialog();
        dialog.findComponent(DatePicker).vm.$emit('update:modelValue', '2027-12-08T00:00:00Z');
        await type('profitability-holiday-name', '  Inmaculada ');
        await pressEnter('profitability-holiday-name');

        expect(axiosPost).toHaveBeenCalledWith(`${BASE}/c-1/holidays`, {
            date: '2027-12-08',
            name: 'Inmaculada',
        });
        expect(addNotification).toHaveBeenCalledWith('success', 'Holiday added.');
        expect((one('profitability-holiday-name') as HTMLInputElement).value).toBe('');
        expect(dialog.findComponent(DatePicker).props('modelValue')).toBe('2027-12-08T00:00:00Z');
    });

    it('does not add a holiday without a date or a name', async () => {
        useRealClock();
        await mountDialog();
        await type('profitability-holiday-name', 'Inmaculada');
        await pressEnter('profitability-holiday-name');
        expect(axiosPost).not.toHaveBeenCalled();
        expect(one('profitability-add-holiday').hasAttribute('disabled')).toBe(true);
    });

    it('shows a duplicate date 422 under the add row and keeps the values', async () => {
        axiosPost.mockRejectedValueOnce(unprocessable('date', DUPLICATE_DATE));
        const dialog = await mountDialog();
        dialog.findComponent(DatePicker).vm.$emit('update:modelValue', '2027-01-01T00:00:00Z');
        await type('profitability-holiday-name', 'Año Nuevo');
        await click('profitability-add-holiday');

        expect(one('profitability-holiday-error').textContent).toContain(DUPLICATE_DATE);
        expect(addNotification).not.toHaveBeenCalled();
        expect((one('profitability-holiday-name') as HTMLInputElement).value).toBe('Año Nuevo');
    });

    it('marks weekend holidays with a Weekend badge only', async () => {
        await mountDialog();
        const badges = byTestId('profitability-weekend-badge');
        expect(badges).toHaveLength(1);
        expect(badges[0]?.textContent).toContain('Weekend');
        expect(badges[0]?.closest('[data-testid="profitability-holiday-row"]')).toBe(
            byTestId('profitability-holiday-row')[1]
        );
    });

    it('asks before deleting a holiday, and deletes it only on confirm', async () => {
        await mountDialog();
        const button = byTestId('profitability-delete-holiday')[0];
        expect(button?.getAttribute('aria-label')).toBe(
            'Delete holiday Año Nuevo on Fri 1 Jan 2027'
        );
        await click('profitability-delete-holiday', 0);
        expect(axiosDelete).not.toHaveBeenCalled();
        expect(document.body.textContent).toContain('Delete this holiday?');
        expect(one('profitability-delete-holiday-confirm-body').textContent).toContain(
            'Año Nuevo on Fri 1 Jan 2027 will count as a working day again'
        );

        await click('profitability-delete-holiday-keep');
        expect(axiosDelete).not.toHaveBeenCalled();
        expect(byTestId('profitability-delete-holiday-confirm')).toHaveLength(0);

        await click('profitability-delete-holiday', 0);
        await click('profitability-delete-holiday-confirm-button');
        expect(axiosDelete).toHaveBeenCalledWith(`${BASE}/c-1/holidays/h-1`);
        expect(addNotification).toHaveBeenCalledWith('success', 'Holiday deleted.');
    });

    it('emits close from the footer button', async () => {
        const dialog = await mountDialog();
        await click('profitability-calendar-close');
        expect(dialog.emitted('close')).toHaveLength(1);
    });
});

describe('HolidayCalendarDialog of the HR app', () => {
    it('shows the holidays without any way to change them', async () => {
        axiosGet.mockResolvedValue({
            data: {
                data: {
                    id: 'c-1',
                    name: 'Madrid',
                    people_count: 4,
                    from_hr: true,
                    holidays: HOLIDAYS,
                },
            },
        });
        wrapper = mount(HolidayCalendarDialog, {
            props: { show: true, calendarId: 'c-1' },
            attachTo: document.body,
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
        expect(byTestId('profitability-calendar-dialog-from-hr')).toHaveLength(1);
        expect(byTestId('profitability-calendar-rename-input')).toHaveLength(0);
        expect(byTestId('profitability-add-holiday')).toHaveLength(0);
        expect(byTestId('profitability-delete-holiday')).toHaveLength(0);
    });
});
