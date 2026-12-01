import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils';
import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query';
import axios from 'axios';
import HolidayCalendarsCard from './HolidayCalendarsCard.vue';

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
const axiosDelete = vi.mocked(axios.delete);

const ORG_URL = 'https://app.example.test/profitability/organizations/org-1';
const BASE = `${ORG_URL}/settings/calendars`;
const DUPLICATE = 'There is already a calendar with this name.';

const labels = {
    common: {
        save_error: 'Couldn’t save your changes.',
        load_error: 'Couldn’t load profitability figures.',
        try_again: 'Try again',
        discard_changes: 'Discard changes',
    },
    admin: {
        settings: { edit_aria: 'Edit :name' },
        calendars: {
            title: 'Holiday calendars',
            add: 'Add holiday calendar',
            helper: 'Each person follows one holiday calendar.',
            columns: { calendar: 'Calendar', holidays: 'Holidays', people: 'People' },
            delete_aria: 'Delete :name',
            empty_title: 'No holiday calendars yet',
            empty_body: 'Create one calendar per location, such as "Madrid".',
            create_title: 'New holiday calendar',
            name: 'Calendar name',
            name_placeholder: 'For example: Madrid',
            create: 'Create calendar',
            used_by: 'People using this calendar: :n',
            close: 'Close holiday calendar',
            toasts: { created: 'Holiday calendar created.', deleted: 'Holiday calendar deleted.' },
            delete_calendar: {
                title: 'Delete this holiday calendar?',
                body: 'People on :name will have no holidays until you assign another calendar.',
                keep: 'Keep calendar',
                confirm: 'Delete calendar',
            },
        },
    },
};

const INDEX = {
    data: {
        data: [
            { id: 'c-2', name: 'Valencia', holidays_count: 3, people_count: 1 },
            { id: 'c-1', name: 'Madrid', holidays_count: 14, people_count: 5 },
        ],
        meta: { member_calendars: [] },
    },
};

function detail(id: string, name: string, peopleCount = 0) {
    return { data: { data: { id, name, people_count: peopleCount, holidays: [] } } };
}

// GET router: the index, or one calendar by id.
function routeGets(index: unknown = INDEX, details: Record<string, unknown> = {}) {
    axiosGet.mockImplementation((url: string) => {
        if (url === BASE) return Promise.resolve(index);
        const id = url.slice(BASE.length + 1);
        const found = details[id];
        return found ? Promise.resolve(found) : Promise.reject({ response: { status: 404 } });
    });
}

let wrapper: VueWrapper | null = null;

async function mountCard() {
    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    wrapper = mount(HolidayCalendarsCard, {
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

async function typeName(value: string) {
    const input = one('profitability-calendar-name-input') as HTMLInputElement;
    input.value = value;
    input.dispatchEvent(new Event('input'));
    await flushPromises();
}

async function submitCreate() {
    one('profitability-create-calendar').dispatchEvent(new Event('submit'));
    await flushPromises();
}

beforeEach(() => {
    vi.clearAllMocks();
    pageProps.profitability = {
        enabled: true,
        views: ['settings'],
        organization_url: ORG_URL,
        labels,
    };
});

afterEach(() => {
    wrapper?.unmount();
    wrapper = null;
    document.body.innerHTML = '';
});

describe('HolidayCalendarsCard', () => {
    it('lists the calendars by name with their holiday and people counts', async () => {
        routeGets();
        await mountCard();
        expect(axiosGet).toHaveBeenCalledWith(BASE);
        const rows = byTestId('profitability-calendar-row');
        expect(rows.map((row) => row.dataset.calendarId)).toEqual(['c-1', 'c-2']);
        const cells = Array.from(rows[0]?.querySelectorAll('td') ?? []).map((cell) =>
            cell.textContent?.trim()
        );
        expect(cells.slice(0, 3)).toEqual(['Madrid', '14', '5']);
        expect(document.body.textContent).toContain('Each person follows one holiday calendar.');
    });

    it('creates a calendar from its name, toasts and opens its editor', async () => {
        routeGets(INDEX, { 'c-9': detail('c-9', 'Sevilla') });
        axiosPost.mockResolvedValueOnce({
            status: 201,
            data: { data: { id: 'c-9', name: 'Sevilla', holidays_count: 0, people_count: 0 } },
        });
        await mountCard();
        await click('profitability-add-calendar');
        expect(document.body.textContent).toContain('New holiday calendar');
        expect(one('profitability-calendar-name-input').getAttribute('placeholder')).toBe(
            'For example: Madrid'
        );

        await typeName('  Sevilla ');
        await submitCreate();

        expect(axiosPost).toHaveBeenCalledWith(BASE, { name: 'Sevilla' });
        expect(addNotification).toHaveBeenCalledWith('success', 'Holiday calendar created.');
        expect(byTestId('profitability-create-calendar')).toHaveLength(0);
        expect(axiosGet).toHaveBeenCalledWith(`${BASE}/c-9`);
        expect(byTestId('profitability-holiday-calendar-dialog')).toHaveLength(1);
        expect(one('profitability-calendar-used-by').textContent).toContain(
            'People using this calendar: 0'
        );
    });

    it('shows a duplicate name 422 under the field and keeps the dialog open', async () => {
        routeGets();
        axiosPost.mockRejectedValueOnce({
            response: { status: 422, data: { errors: { name: [DUPLICATE] } } },
        });
        await mountCard();
        await click('profitability-add-calendar');
        await typeName('Madrid');
        await submitCreate();

        expect(one('profitability-create-calendar-error').textContent).toContain(DUPLICATE);
        expect(addNotification).not.toHaveBeenCalled();
        expect(byTestId('profitability-create-calendar')).toHaveLength(1);
        expect((one('profitability-calendar-name-input') as HTMLInputElement).value).toBe('Madrid');
        expect(byTestId('profitability-holiday-calendar-dialog')).toHaveLength(0);
    });

    it('does not create a calendar without a name and discards without a request', async () => {
        routeGets();
        await mountCard();
        await click('profitability-add-calendar');
        await typeName('   ');
        await submitCreate();
        expect(axiosPost).not.toHaveBeenCalled();
        await click('profitability-create-calendar-discard');
        expect(byTestId('profitability-create-calendar')).toHaveLength(0);
    });

    it('opens the editor of the calendar whose pencil was clicked', async () => {
        routeGets(INDEX, { 'c-2': detail('c-2', 'Valencia', 1) });
        await mountCard();
        const pencils = byTestId('profitability-edit-calendar');
        expect(pencils.map((button) => button.getAttribute('aria-label'))).toEqual([
            'Edit Madrid',
            'Edit Valencia',
        ]);
        await click('profitability-edit-calendar', 1);

        expect(axiosGet).toHaveBeenCalledWith(`${BASE}/c-2`);
        expect(byTestId('profitability-holiday-calendar-dialog')).toHaveLength(1);
        expect(one('profitability-calendar-used-by').textContent).toContain(
            'People using this calendar: 1'
        );
        await click('profitability-calendar-close');
        expect(byTestId('profitability-holiday-calendar-dialog')).toHaveLength(0);
    });

    it('asks before deleting a calendar, naming it and its people, then deletes and refreshes', async () => {
        routeGets();
        axiosDelete.mockResolvedValueOnce({ status: 204, data: '' });
        await mountCard();
        const trash = byTestId('profitability-delete-calendar')[0];
        expect(trash?.getAttribute('aria-label')).toBe('Delete Madrid');
        await click('profitability-delete-calendar', 0);

        expect(axiosDelete).not.toHaveBeenCalled();
        expect(document.body.textContent).toContain('Delete this holiday calendar?');
        const body = one('profitability-delete-calendar-confirm-body').textContent ?? '';
        expect(body).toContain('People on Madrid will have no holidays');
        expect(body).toContain('People using this calendar: 5');

        const indexReads = axiosGet.mock.calls.filter(([url]) => url === BASE).length;
        await click('profitability-delete-calendar-confirm-button');
        expect(axiosDelete).toHaveBeenCalledWith(`${BASE}/c-1`);
        expect(addNotification).toHaveBeenCalledWith('success', 'Holiday calendar deleted.');
        expect(byTestId('profitability-delete-calendar-confirm')).toHaveLength(0);
        expect(axiosGet.mock.calls.filter(([url]) => url === BASE).length).toBeGreaterThan(
            indexReads
        );
    });

    it('keeps the calendar when the confirmation is dismissed', async () => {
        routeGets();
        await mountCard();
        await click('profitability-delete-calendar', 1);
        await click('profitability-delete-calendar-keep');
        expect(axiosDelete).not.toHaveBeenCalled();
        expect(byTestId('profitability-delete-calendar-confirm')).toHaveLength(0);
        expect(byTestId('profitability-calendar-row')).toHaveLength(2);
    });

    it('toasts the save error when a delete fails', async () => {
        routeGets();
        axiosDelete.mockRejectedValueOnce({ response: { status: 500, data: {} } });
        await mountCard();
        await click('profitability-delete-calendar', 0);
        await click('profitability-delete-calendar-confirm-button');
        expect(addNotification).toHaveBeenCalledWith('error', 'Couldn’t save your changes.');
    });

    it('shows a spinner while the calendars load', async () => {
        axiosGet.mockReturnValue(new Promise(() => {}));
        await mountCard();
        expect(byTestId('profitability-calendars-loading')).toHaveLength(1);
        expect(byTestId('profitability-calendars-table')).toHaveLength(0);
    });

    it('shows the load error and tries again', async () => {
        axiosGet.mockRejectedValue(new Error('network'));
        await mountCard();
        // The query retries once after 300 ms before it reports the error.
        await vi.waitFor(() =>
            expect(one('profitability-calendars-error').textContent).toContain(
                'Couldn’t load profitability figures.'
            )
        );
        routeGets();
        await click('profitability-calendars-retry');
        await vi.waitFor(() => expect(byTestId('profitability-calendar-row')).toHaveLength(2));
        expect(byTestId('profitability-calendars-error')).toHaveLength(0);
    });

    it('shows the empty state with its own add button', async () => {
        routeGets({ data: { data: [], meta: { member_calendars: [] } } });
        await mountCard();
        const empty = one('profitability-calendars-empty').textContent ?? '';
        expect(empty).toContain('No holiday calendars yet');
        expect(empty).toContain('Create one calendar per location, such as "Madrid".');
        expect(byTestId('profitability-calendars-table')).toHaveLength(0);
        await click('profitability-add-calendar-empty');
        expect(byTestId('profitability-create-calendar')).toHaveLength(1);
    });
});
