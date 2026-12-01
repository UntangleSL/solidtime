import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils';
import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query';
import axios from 'axios';
import {
    addHoliday,
    assignPersonCalendar,
    calendarQueryKey,
    calendarsQueryKey,
    createCalendar,
    deleteCalendar,
    deleteHoliday,
    fetchCalendar,
    fetchCalendars,
    fieldError,
    parseCalendarDetail,
    parseCalendars,
    parseHoliday,
    renameCalendar,
    useAddHoliday,
    useAssignPersonCalendar,
    useCreateCalendar,
    useDeleteCalendar,
    useDeleteHoliday,
    useRenameCalendar,
} from './calendarsApi';

const { pageProps } = vi.hoisted(() => ({ pageProps: {} as Record<string, unknown> }));

vi.mock('@inertiajs/vue3', () => ({ usePage: () => ({ props: pageProps }) }));
vi.mock('@/utils/useUser', () => ({ getCurrentOrganizationId: () => 'org-1' }));
vi.mock('axios', () => ({
    default: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() },
}));

const axiosGet = vi.mocked(axios.get);
const axiosPost = vi.mocked(axios.post);
const axiosPut = vi.mocked(axios.put);
const axiosDelete = vi.mocked(axios.delete);

const ORG_URL = 'https://app.example.test/profitability/organizations/org-1';
const BASE = `${ORG_URL}/settings/calendars`;

let wrapper: VueWrapper | null = null;

beforeEach(() => {
    vi.clearAllMocks();
    pageProps.profitability = { enabled: true, views: ['settings'], organization_url: ORG_URL };
    axiosPost.mockResolvedValue({ status: 201, data: {} });
    axiosPut.mockResolvedValue({ status: 200, data: {} });
    axiosDelete.mockResolvedValue({ status: 204, data: '' });
});

afterEach(() => {
    wrapper?.unmount();
    wrapper = null;
});

describe('calendarsApi parsers', () => {
    it('parses the index sorted by name with the member links', () => {
        const parsed = parseCalendars({
            data: [
                { id: 'c-2', name: 'valencia', holidays_count: 3, people_count: 1 },
                { id: 'c-1', name: 'Madrid', holidays_count: 14, people_count: 'x' },
                { id: 3, name: 'Broken' },
            ],
            meta: {
                member_calendars: [
                    { member_id: 'm-1', calendar_id: 'c-1' },
                    { member_id: 'm-2', calendar_id: null },
                    { calendar_id: 'c-1' },
                ],
            },
        });
        expect(parsed).toEqual({
            calendars: [
                { id: 'c-1', name: 'Madrid', holidays_count: 14, people_count: 0 },
                { id: 'c-2', name: 'valencia', holidays_count: 3, people_count: 1 },
            ],
            member_calendars: [
                { member_id: 'm-1', calendar_id: 'c-1' },
                { member_id: 'm-2', calendar_id: null },
            ],
        });
    });

    it('returns null for a malformed index and tolerates a missing meta', () => {
        expect(parseCalendars({ data: null })).toBeNull();
        expect(parseCalendars('nope')).toBeNull();
        expect(parseCalendars({ data: [] })).toEqual({ calendars: [], member_calendars: [] });
    });

    it('parses a calendar with its holidays ascending by date', () => {
        expect(
            parseCalendarDetail({
                data: {
                    id: 'c-1',
                    name: 'Madrid',
                    people_count: 2,
                    holidays: [
                        {
                            id: 'h-2',
                            date: '2027-05-01',
                            name: 'Fiesta del Trabajo',
                            is_weekend: true,
                        },
                        { id: 'h-1', date: '2027-01-01', name: 'Año Nuevo', is_weekend: false },
                        { id: 'h-x', date: 'soon', name: 'Broken' },
                    ],
                },
            })
        ).toEqual({
            id: 'c-1',
            name: 'Madrid',
            people_count: 2,
            holidays: [
                { id: 'h-1', date: '2027-01-01', name: 'Año Nuevo', is_weekend: false },
                { id: 'h-2', date: '2027-05-01', name: 'Fiesta del Trabajo', is_weekend: true },
            ],
        });
        expect(parseCalendarDetail({ data: { name: 'No id' } })).toBeNull();
    });

    it('keeps only the calendar date of a holiday', () => {
        expect(parseHoliday({ id: 'h-1', date: '2027-01-06T00:00:00Z', name: 'Reyes' })).toEqual({
            id: 'h-1',
            date: '2027-01-06',
            name: 'Reyes',
            is_weekend: false,
        });
    });

    it('builds the query keys under the profitability tree', () => {
        expect(calendarsQueryKey('org-1')).toEqual(['profitability', 'org-1', 'calendars']);
        expect(calendarQueryKey('org-1', 'c-1')).toEqual([
            'profitability',
            'org-1',
            'calendars',
            'c-1',
        ]);
    });

    it('reads the 422 message of a field and nothing for other failures', () => {
        const error = {
            response: {
                status: 422,
                data: { errors: { name: ['There is already a calendar with this name.'] } },
            },
        };
        expect(fieldError(error, 'name')).toBe('There is already a calendar with this name.');
        expect(fieldError({ response: { status: 500, data: {} } }, 'name')).toBeNull();
    });
});

describe('calendarsApi requests', () => {
    it('reads the index and one calendar', async () => {
        axiosGet.mockResolvedValueOnce({ data: { data: [], meta: { member_calendars: [] } } });
        await fetchCalendars(ORG_URL);
        expect(axiosGet).toHaveBeenLastCalledWith(BASE);

        axiosGet.mockResolvedValueOnce({
            data: { data: { id: 'c-1', name: 'Madrid', people_count: 0, holidays: [] } },
        });
        await fetchCalendar(ORG_URL, 'c-1');
        expect(axiosGet).toHaveBeenLastCalledWith(`${BASE}/c-1`);
    });

    it('rejects a malformed index', async () => {
        axiosGet.mockResolvedValueOnce({ data: { data: 'nope' } });
        await expect(fetchCalendars(ORG_URL)).rejects.toThrow();
    });

    it('creates, renames and deletes a calendar', async () => {
        axiosPost.mockResolvedValueOnce({
            status: 201,
            data: { data: { id: 'c-9', name: 'Sevilla', holidays_count: 0, people_count: 0 } },
        });
        await expect(createCalendar(ORG_URL, 'Sevilla')).resolves.toEqual({
            id: 'c-9',
            name: 'Sevilla',
            holidays_count: 0,
            people_count: 0,
        });
        expect(axiosPost).toHaveBeenCalledWith(BASE, { name: 'Sevilla' });

        await renameCalendar(ORG_URL, 'c-9', 'Sevilla capital');
        expect(axiosPut).toHaveBeenCalledWith(`${BASE}/c-9`, { name: 'Sevilla capital' });

        await deleteCalendar(ORG_URL, 'c-9');
        expect(axiosDelete).toHaveBeenCalledWith(`${BASE}/c-9`);
    });

    it('adds and deletes a holiday', async () => {
        axiosPost.mockResolvedValueOnce({
            status: 201,
            data: { data: { id: 'h-1', date: '2027-01-06', name: 'Reyes', is_weekend: false } },
        });
        await expect(
            addHoliday(ORG_URL, 'c-1', { date: '2027-01-06', name: 'Reyes' })
        ).resolves.toEqual({ id: 'h-1', date: '2027-01-06', name: 'Reyes', is_weekend: false });
        expect(axiosPost).toHaveBeenCalledWith(`${BASE}/c-1/holidays`, {
            date: '2027-01-06',
            name: 'Reyes',
        });

        await deleteHoliday(ORG_URL, 'c-1', 'h-1');
        expect(axiosDelete).toHaveBeenCalledWith(`${BASE}/c-1/holidays/h-1`);
    });

    it('sets and clears the calendar of a person', async () => {
        axiosPut.mockResolvedValueOnce({
            status: 200,
            data: { data: { member_id: 'm-1', calendar_id: 'c-1' } },
        });
        await expect(assignPersonCalendar(ORG_URL, 'm-1', 'c-1')).resolves.toEqual({
            member_id: 'm-1',
            calendar_id: 'c-1',
        });
        expect(axiosPut).toHaveBeenCalledWith(`${ORG_URL}/settings/people/m-1/calendar`, {
            calendar_id: 'c-1',
        });

        await assignPersonCalendar(ORG_URL, 'm-1', null);
        expect(axiosPut).toHaveBeenLastCalledWith(`${ORG_URL}/settings/people/m-1/calendar`, {
            calendar_id: null,
        });
    });
});

describe('calendarsApi mutations', () => {
    function setup() {
        const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
        const invalidate = vi.spyOn(queryClient, 'invalidateQueries');
        let mutations: Record<string, { mutateAsync: (input: never) => Promise<unknown> }> = {};
        const Harness = defineComponent({
            setup() {
                mutations = {
                    create: useCreateCalendar(),
                    rename: useRenameCalendar(),
                    remove: useDeleteCalendar(),
                    addHoliday: useAddHoliday(),
                    deleteHoliday: useDeleteHoliday(),
                    assign: useAssignPersonCalendar(),
                } as unknown as typeof mutations;
                return () => h('div');
            },
        });
        wrapper = mount(Harness, { global: { plugins: [[VueQueryPlugin, { queryClient }]] } });
        return { mutations, invalidate };
    }

    it('calls each endpoint and refetches the whole profitability tree after each write', async () => {
        axiosPost.mockResolvedValue({
            status: 201,
            data: { data: { id: 'c-1', name: 'Madrid', holidays_count: 0, people_count: 0 } },
        });
        const { mutations, invalidate } = setup();
        const run = async (name: string, input: unknown) => {
            await mutations[name]?.mutateAsync(input as never);
            await flushPromises();
        };

        await run('create', 'Madrid');
        await run('rename', { calendarId: 'c-1', name: 'Madrid centro' });
        await run('addHoliday', { calendarId: 'c-1', date: '2027-01-06', name: 'Reyes' });
        await run('deleteHoliday', { calendarId: 'c-1', holidayId: 'h-1' });
        await run('assign', { memberId: 'm-1', calendarId: null });
        await run('remove', 'c-1');

        expect(axiosPost).toHaveBeenCalledWith(BASE, { name: 'Madrid' });
        expect(axiosPut).toHaveBeenCalledWith(`${BASE}/c-1`, { name: 'Madrid centro' });
        expect(axiosPost).toHaveBeenCalledWith(`${BASE}/c-1/holidays`, {
            date: '2027-01-06',
            name: 'Reyes',
        });
        expect(axiosDelete).toHaveBeenCalledWith(`${BASE}/c-1/holidays/h-1`);
        expect(axiosPut).toHaveBeenCalledWith(`${ORG_URL}/settings/people/m-1/calendar`, {
            calendar_id: null,
        });
        expect(axiosDelete).toHaveBeenCalledWith(`${BASE}/c-1`);
        expect(invalidate).toHaveBeenCalledTimes(6);
        for (const call of invalidate.mock.calls) {
            expect(call[0]).toEqual({ queryKey: ['profitability', 'org-1'] });
        }
    });

    it('does not refetch after a failed write', async () => {
        axiosPost.mockRejectedValueOnce({ response: { status: 422, data: {} } });
        const { mutations, invalidate } = setup();
        await expect(mutations.create?.mutateAsync('Madrid' as never)).rejects.toBeTruthy();
        expect(invalidate).not.toHaveBeenCalled();
    });
});
