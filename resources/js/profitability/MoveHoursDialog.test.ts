import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { computed } from 'vue';
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils';
import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query';
import axios from 'axios';
import { Combobox } from '@/packages/ui/src/combobox';
import { Select } from '@/packages/ui/src/select';
import MoveHoursDialog from './MoveHoursDialog.vue';

const { pageProps, addNotification } = vi.hoisted(() => ({
    pageProps: {} as Record<string, unknown>,
    addNotification: vi.fn(),
}));

vi.mock('@inertiajs/vue3', () => ({ usePage: () => ({ props: pageProps }) }));
vi.mock('@/utils/useUser', () => ({ getCurrentOrganizationId: () => 'org-1' }));
vi.mock('@/utils/useOrganizationQuery', () => ({
    useOrganizationQuery: () => ({
        organization: computed(() => ({ number_format: 'comma-point' })),
    }),
}));
vi.mock('@/utils/notification', () => ({ useNotificationsStore: () => ({ addNotification }) }));
vi.mock('axios', () => ({
    default: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() },
}));

const axiosGet = vi.mocked(axios.get);
const axiosPost = vi.mocked(axios.post);

const H = 3600;
const MONTHS_URL = 'https://app.example.test/profitability/organizations/org-1/me/months';
const ENTRIES_URL = `${MONTHS_URL}/2027-01/entries`;
const MOVE_URL = `${MONTHS_URL}/2027-01/move`;

pageProps.workPlanning = {
    enabled: true,
    urls: { my_months: MONTHS_URL },
    labels: {
        my_assignments: {
            try_again: 'Try again',
            close: { no_description: 'No description' },
            move: {
                title: 'Move hours: :month',
                intro: 'Your total does not change. You can move hours until :date.',
                from_project: 'From project',
                all_projects: 'All projects',
                no_project: 'No project',
                entries_aria: 'Entries of :month',
                select_all: 'Select all shown',
                selected: 'Selected: :h',
                to_project: 'Move to project',
                choose_project: 'Choose a project',
                search_projects: 'Search projects',
                picker_empty: 'No projects match this search.',
                result: 'Result',
                before: 'Before',
                after: 'After',
                total: 'Your total (unchanged)',
                missing: 'Missing hours',
                not_ready: 'Choose at least one entry and a project.',
                same_project: 'Some of these hours are already on :project.',
                back: 'Back to Dashboard',
                confirm: 'Move hours',
                moved: ':h moved to :project. Your total did not change.',
                empty_title: 'No hours to move in :month',
                empty_body: 'Time on absence projects can’t be moved.',
                load_error: 'Couldn’t load your entries.',
                save_error: 'Couldn’t move the hours. Nothing was changed. Try again.',
                task: 'Task (optional)',
                no_task: 'No task',
                part: 'Hours to move',
                part_helper: 'Whole entry: :h. Enter less to move only part.',
                errors: { part_range: 'Enter between 0.25 h and :h.' },
            },
        },
    },
};

const X = { id: 'p-x', name: 'Project X', color: '#ef5350' };
const Y = { id: 'p-y', name: 'Project Y', color: '#42a5f5' };

function entry(id: string, date: string, seconds: number, overrides = {}) {
    return { id, date, description: 'Workshop', project: X, seconds, ...overrides };
}

const ENTRIES = [
    entry('e-1', '2027-01-11', 8 * H),
    entry('e-2', '2027-01-12', 12 * H, { description: '' }),
    entry('e-3', '2027-01-13', 40 * H),
    entry('e-4', '2027-01-14', 3 * H, { description: 'Call', project: null }),
];

function body(overrides: Record<string, unknown> = {}) {
    return {
        data: {
            month: '2027-01-01',
            state: 'review',
            review_ends_on: '2027-03-02',
            recorded_seconds: 152 * H,
            available_seconds: 160 * H,
            logged_seconds: 152 * H,
            entries: ENTRIES,
            targets: [
                { ...X, tasks: [] },
                { ...Y, tasks: [] },
            ],
            ...overrides,
        },
        meta: { today: '2027-02-10' },
    };
}

/** Each GET answers with the current `state.body`, so a test changes it after a move. */
function serve(initial: unknown = body()) {
    const state = { body: initial };
    axiosGet.mockImplementation((url: string) =>
        url === ENTRIES_URL
            ? Promise.resolve({ data: state.body })
            : Promise.reject(new Error(`Unexpected GET ${url}`))
    );
    return state;
}

function refusal(field: string, message: string) {
    return Object.assign(new Error('Unprocessable'), {
        response: { status: 422, data: { message, errors: { [field]: [message] } } },
    });
}

let wrapper: VueWrapper | null = null;
let queryClient: QueryClient;

function mountDialog() {
    queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    const mounted = mount(MoveHoursDialog, {
        props: { show: true, month: '2027-01-01' },
        attachTo: document.body,
        global: {
            plugins: [[VueQueryPlugin, { queryClient }]],
            provide: { organization: computed(() => ({ number_format: 'comma-point' })) },
        },
    });
    wrapper = mounted;
    return mounted;
}

async function mountLoaded() {
    const dialog = mountDialog();
    await flushPromises();
    return dialog;
}

function byTestId(testid: string): HTMLElement[] {
    return Array.from(document.body.querySelectorAll<HTMLElement>(`[data-testid="${testid}"]`));
}

function one(testid: string): HTMLElement {
    const element = byTestId(testid)[0];
    if (!element) throw new Error(`No element ${testid}`);
    return element;
}

function textOf(testid: string): string {
    return (one(testid).textContent ?? '').replace(/\s+/g, ' ').trim();
}

function entryRows(): HTMLElement[] {
    return byTestId('profitability-move-hours-entry');
}

function box(row: HTMLElement | undefined): HTMLInputElement {
    const input = row?.querySelector<HTMLInputElement>('input[type="checkbox"]');
    if (!input) throw new Error('No checkbox');
    return input;
}

async function tick(...indexes: number[]) {
    for (const index of indexes) box(entryRows()[index]).click();
    await flushPromises();
}

function selectAll(): HTMLInputElement {
    return box(one('profitability-move-hours-select-all'));
}

function checked(): boolean[] {
    return entryRows().map((row) => box(row).checked);
}

async function from(dialog: VueWrapper, value: string) {
    dialog.findAllComponents(Select)[0]!.vm.$emit('update:modelValue', value);
    await flushPromises();
}

async function to(dialog: VueWrapper, projectId: string) {
    dialog.findComponent(Combobox).vm.$emit('update:modelValue', projectId);
    await flushPromises();
}

function confirmButton(): HTMLButtonElement {
    return one('profitability-move-hours-confirm') as HTMLButtonElement;
}

async function confirm() {
    confirmButton().click();
    await flushPromises();
}

/** The reason linked to the disabled button, as the screen reader gets it. */
function linkedReason(): string {
    const id = confirmButton().getAttribute('aria-describedby') ?? '';
    return (document.getElementById(id)?.textContent ?? '').trim();
}

function resultRows(): string[][] {
    return Array.from(one('profitability-move-hours-result').querySelectorAll('tbody tr')).map(
        (row) => Array.from(row.children).map((cell) => (cell.textContent ?? '').trim())
    );
}

beforeEach(() => {
    vi.clearAllMocks();
    serve();
    axiosPost.mockResolvedValue({ status: 204 });
});

afterEach(() => {
    wrapper?.unmount();
    wrapper = null;
    document.body.innerHTML = '';
});

describe('MoveHoursDialog', () => {
    it('lists each entry as the label of its checkbox, with date, project, text and hours', async () => {
        await mountLoaded();
        expect(axiosGet).toHaveBeenCalledWith(ENTRIES_URL);
        expect(document.body.textContent).toContain('Move hours: Jan 2027');
        expect(textOf('profitability-move-hours-intro')).toBe(
            'Your total does not change. You can move hours until 2 Mar 2027.'
        );
        const first = entryRows()[0]!;
        expect(first.tagName).toBe('LABEL');
        expect(first.contains(box(first))).toBe(true);
        // The text of each element of the row, in reading order: date, project, text, hours
        expect(
            entryRows().map((row) =>
                Array.from(row.querySelectorAll('span'))
                    .filter((span) => span.children.length === 0)
                    .map((span) => (span.textContent ?? '').trim())
                    .filter((value) => value !== '')
            )
        ).toEqual([
            ['Mon 11 Jan', 'Project X', 'Workshop', '8 h'],
            ['Tue 12 Jan', 'Project X', 'No description', '12 h'],
            ['Wed 13 Jan', 'Project X', 'Workshop', '40 h'],
            ['Thu 14 Jan', 'No project', 'Call', '3 h'],
        ]);
        expect(first.querySelector('[title="Project X"]')?.className).toContain('truncate');
        expect(first.querySelector('[title="Workshop"]')?.className).toContain('truncate');
        const list = one('profitability-move-hours-list');
        expect(list.getAttribute('role')).toBe('group');
        expect(list.getAttribute('aria-label')).toBe('Entries of Jan 2027');
        expect(list.className).toContain('max-h-[40vh]');
        expect(list.className).toContain('overflow-y-auto');
        expect(axiosPost).not.toHaveBeenCalled();
    });

    it('marks Select all shown as partial and selects or clears the shown entries', async () => {
        await mountLoaded();
        await tick(0);
        expect(selectAll().indeterminate).toBe(true);
        expect(selectAll().checked).toBe(false);
        expect(textOf('profitability-move-hours-selected')).toBe('Selected: 8 h');

        selectAll().click();
        await flushPromises();
        expect(checked()).toEqual([true, true, true, true]);
        expect(selectAll().indeterminate).toBe(false);
        expect(selectAll().checked).toBe(true);
        expect(textOf('profitability-move-hours-selected')).toBe('Selected: 63 h');

        selectAll().click();
        await flushPromises();
        expect(checked()).toEqual([false, false, false, false]);
        expect(textOf('profitability-move-hours-selected')).toBe('Selected: 0 h');
    });

    it('clears the selection when From project changes, and selects only what is shown', async () => {
        const dialog = await mountLoaded();
        await tick(0, 1);
        await from(dialog, 'none');
        expect(entryRows()).toHaveLength(1);
        expect(checked()).toEqual([false]);
        expect(textOf('profitability-move-hours-selected')).toBe('Selected: 0 h');

        selectAll().click();
        await flushPromises();
        expect(textOf('profitability-move-hours-selected')).toBe('Selected: 3 h');
        await to(dialog, 'p-y');
        await confirm();
        expect(axiosPost).toHaveBeenCalledWith(MOVE_URL, {
            entry_ids: ['e-4'],
            project_id: 'p-y',
        });
    });

    it('goes back to All projects when the filtered project has no entries left', async () => {
        const state = serve();
        const dialog = await mountLoaded();
        await from(dialog, 'none');
        await tick(0);
        await to(dialog, 'p-y');
        state.body = body({ entries: [...ENTRIES.slice(0, 3), { ...ENTRIES[3], project: Y }] });
        await confirm();
        expect(entryRows()).toHaveLength(4);
        expect(one('profitability-move-hours-from').getAttribute('title')).toBe('All projects');
    });

    it('shows before and after per project with an unchanged total before moving', async () => {
        const dialog = await mountLoaded();
        await tick(0, 1);
        expect(byTestId('profitability-move-hours-result')).toHaveLength(0);
        await to(dialog, 'p-y');
        expect(resultRows()).toEqual([
            ['Project X', '60 h', '40 h'],
            ['Project Y', '0 h', '20 h'],
            ['Your total (unchanged)', '152 h', '152 h'],
        ]);
        const result = one('profitability-move-hours-result');
        expect(
            Array.from(result.querySelectorAll('thead th')).map((cell) =>
                (cell.textContent ?? '').trim()
            )
        ).toEqual(['Result', 'Before', 'After']);
        const total = result.querySelector('tbody tr:last-child')!;
        expect(total.className).toContain('font-semibold');
        expect(total.querySelector('svg')).not.toBeNull();
        expect(result.parentElement?.getAttribute('aria-live')).toBe('polite');
        expect(textOf('profitability-move-hours-target')).toBe('Project Y');
        expect(
            one('profitability-move-hours-target').querySelector('[title="Project Y"]')
        ).not.toBe(null);
        expect(axiosPost).not.toHaveBeenCalled();
    });

    it('shows the missing hours when time without a project moves', async () => {
        const dialog = await mountLoaded();
        await tick(3);
        await to(dialog, 'p-y');
        expect(resultRows()).toEqual([
            ['Project Y', '0 h', '3 h'],
            ['Missing hours', '8 h', '5 h'],
            ['Your total (unchanged)', '152 h', '152 h'],
        ]);
    });

    it('stays disabled with a linked reason until there is a selection and a target', async () => {
        const dialog = await mountLoaded();
        expect(confirmButton().disabled).toBe(true);
        expect(linkedReason()).toBe('Choose at least one entry and a project.');
        await tick(0);
        expect(confirmButton().disabled).toBe(true);
        await to(dialog, 'p-y');
        expect(confirmButton().disabled).toBe(false);
        expect(confirmButton().hasAttribute('aria-describedby')).toBe(false);
        expect(byTestId('profitability-move-hours-reason')).toHaveLength(0);
        await tick(0);
        expect(confirmButton().disabled).toBe(true);
        expect(linkedReason()).toBe('Choose at least one entry and a project.');
    });

    it('says when a selected entry is already on the target', async () => {
        const dialog = await mountLoaded();
        await tick(0, 3);
        await to(dialog, 'p-x');
        expect(confirmButton().disabled).toBe(true);
        expect(linkedReason()).toBe('Some of these hours are already on Project X.');
        await confirm();
        expect(axiosPost).not.toHaveBeenCalled();
    });

    it('moves all selected entries in one request, then clears and focuses From project', async () => {
        const state = serve();
        const dialog = await mountLoaded();
        const invalidate = vi.spyOn(queryClient, 'invalidateQueries');
        await tick(0, 1);
        await to(dialog, 'p-y');
        state.body = body({
            entries: [{ ...ENTRIES[0], project: Y }, { ...ENTRIES[1], project: Y }, ENTRIES[2]],
        });
        await confirm();

        expect(axiosPost).toHaveBeenCalledTimes(1);
        expect(axiosPost).toHaveBeenCalledWith(MOVE_URL, {
            entry_ids: ['e-1', 'e-2'],
            project_id: 'p-y',
        });
        expect(addNotification).toHaveBeenCalledWith(
            'success',
            '20 h moved to Project Y. Your total did not change.'
        );
        expect(axiosGet).toHaveBeenCalledTimes(2);
        expect(invalidate).toHaveBeenCalledWith({ queryKey: ['profitability', 'org-1'] });
        expect(invalidate).toHaveBeenCalledWith({ queryKey: ['timeEntries'] });
        expect(invalidate).toHaveBeenCalledWith({ queryKey: ['goals'] });
        expect(checked()).toEqual([false, false, false]);
        expect(textOf('profitability-move-hours-target')).toBe('Choose a project');
        expect(byTestId('profitability-move-hours-result')).toHaveLength(0);
        expect(entryRows()[0]?.textContent).toContain('Project Y');
        expect(document.activeElement).toBe(one('profitability-move-hours-from'));
        expect(dialog.emitted('close')).toBeUndefined();
    });

    it('keeps the button and the list disabled until the refetched list has arrived', async () => {
        const dialog = await mountLoaded();
        await tick(0);
        await to(dialog, 'p-y');
        let posted: (value: unknown) => void = () => {};
        axiosPost.mockReturnValueOnce(
            new Promise((resolve) => {
                posted = resolve;
            })
        );
        let listed: (value: unknown) => void = () => {};
        axiosGet.mockReturnValueOnce(
            new Promise((resolve) => {
                listed = resolve;
            })
        );
        await confirm();
        await confirm();
        expect(confirmButton().disabled).toBe(true);
        expect(box(entryRows()[0]).disabled).toBe(true);
        expect(selectAll().disabled).toBe(true);
        expect((one('profitability-move-hours-from') as HTMLButtonElement).disabled).toBe(true);
        expect((one('profitability-move-hours-target') as HTMLButtonElement).disabled).toBe(true);
        expect((one('profitability-move-hours-back') as HTMLButtonElement).disabled).toBe(true);
        expect(checked()[0]).toBe(true);
        expect(textOf('profitability-move-hours-target')).toBe('Project Y');

        posted({ status: 204 });
        await flushPromises();
        expect(confirmButton().disabled).toBe(true);
        expect(addNotification).not.toHaveBeenCalled();

        listed({ data: body() });
        await flushPromises();
        expect(addNotification).toHaveBeenCalledTimes(1);
        expect(axiosPost).toHaveBeenCalledTimes(1);
        expect((one('profitability-move-hours-back') as HTMLButtonElement).disabled).toBe(false);
    });

    it('shows a refusal inside the dialog and keeps the selection', async () => {
        const dialog = await mountLoaded();
        await tick(0, 1);
        await to(dialog, 'p-y');
        const message = 'These entries changed meanwhile. Check the list and try again.';
        axiosPost.mockRejectedValueOnce(refusal('entry_ids', message));
        await confirm();
        const error = one('profitability-move-hours-server-error');
        expect(error.getAttribute('role')).toBe('alert');
        expect(error.textContent?.trim()).toBe(message);
        expect(checked()).toEqual([true, true, false, false]);
        expect(textOf('profitability-move-hours-target')).toBe('Project Y');
        expect(axiosGet).toHaveBeenCalledTimes(2);
        expect(addNotification).not.toHaveBeenCalled();
        expect(confirmButton().disabled).toBe(false);
        await tick(0);
        expect(byTestId('profitability-move-hours-server-error')).toHaveLength(0);
    });

    it('shows the message of a 400 refusal too', async () => {
        const dialog = await mountLoaded();
        await tick(0);
        await to(dialog, 'p-y');
        axiosPost.mockRejectedValueOnce(
            Object.assign(new Error('Bad Request'), {
                response: { status: 400, data: { message: 'The organization is blocked.' } },
            })
        );
        await confirm();
        expect(textOf('profitability-move-hours-server-error')).toBe(
            'The organization is blocked.'
        );
    });

    it('toasts a network error and keeps the selection', async () => {
        const dialog = await mountLoaded();
        await tick(0);
        await to(dialog, 'p-y');
        axiosPost.mockRejectedValueOnce(new Error('Network Error'));
        await confirm();
        expect(addNotification).toHaveBeenCalledWith(
            'error',
            'Couldn’t move the hours. Nothing was changed. Try again.'
        );
        expect(byTestId('profitability-move-hours-server-error')).toHaveLength(0);
        expect(checked()).toEqual([true, false, false, false]);
        expect(confirmButton().disabled).toBe(false);
    });

    it('shows a busy spinner and a disabled button while loading', async () => {
        axiosGet.mockReturnValue(new Promise(() => {}));
        await mountLoaded();
        expect(one('profitability-move-hours-loading').getAttribute('aria-busy')).toBe('true');
        expect(confirmButton().disabled).toBe(true);
    });

    it('shows a load error with Try again', async () => {
        axiosGet.mockRejectedValue(
            Object.assign(new Error('Server Error'), { response: { status: 500 } })
        );
        mountDialog();
        await vi.waitFor(() =>
            expect(byTestId('profitability-move-hours-load-error')).toHaveLength(1)
        );
        expect(textOf('profitability-move-hours-load-error')).toContain(
            'Couldn’t load your entries.'
        );
        expect(confirmButton().disabled).toBe(true);
        serve();
        one('profitability-move-hours-load-error').querySelector('button')?.click();
        await vi.waitFor(() => expect(entryRows()).toHaveLength(4));
    });

    it('offers only Back to Dashboard when there is nothing to move', async () => {
        serve(body({ entries: [], recorded_seconds: 0 }));
        const dialog = await mountLoaded();
        expect(
            Array.from(one('profitability-move-hours-empty').children).map((line) =>
                (line.textContent ?? '').trim()
            )
        ).toEqual(['No hours to move in Jan 2027', 'Time on absence projects can’t be moved.']);
        expect(byTestId('profitability-move-hours-confirm')).toHaveLength(0);
        expect(byTestId('profitability-move-hours-reason')).toHaveLength(0);
        expect(textOf('profitability-move-hours-back')).toBe('Back to Dashboard');
        one('profitability-move-hours-back').click();
        expect(dialog.emitted('close')).toHaveLength(1);
    });
});

describe('MoveHoursDialog part of an entry', () => {
    function partField(): HTMLInputElement {
        return one('profitability-move-hours-part') as HTMLInputElement;
    }

    /** What a person does: type and leave the field. */
    async function type(value: string) {
        const input = partField();
        input.focus();
        input.value = value;
        input.dispatchEvent(new Event('input'));
        input.blur();
        await flushPromises();
    }

    async function mountWithTarget(...indexes: number[]) {
        const dialog = await mountLoaded();
        await tick(...indexes);
        await to(dialog, 'p-y');
        return dialog;
    }

    it('prefills the whole entry and sends no seconds when untouched', async () => {
        await mountWithTarget(0);
        expect(partField().value).toBe('8');
        const id = partField().id;
        expect(document.body.querySelector(`label[for="${id}"]`)?.textContent?.trim()).toBe(
            'Hours to move'
        );
        expect(document.body.textContent).toContain(
            'Whole entry: 8 h. Enter less to move only part.'
        );
        // Leaving the field without typing changes nothing
        partField().focus();
        partField().blur();
        await flushPromises();
        await confirm();
        expect(axiosPost).toHaveBeenCalledWith(MOVE_URL, {
            entry_ids: ['e-1'],
            project_id: 'p-y',
        });
    });

    it('moves and previews only the typed hours', async () => {
        await mountWithTarget(0);
        await type('2');
        expect(resultRows()).toEqual([
            ['Project X', '60 h', '58 h'],
            ['Project Y', '0 h', '2 h'],
            ['Your total (unchanged)', '152 h', '152 h'],
        ]);
        await confirm();
        expect(axiosPost).toHaveBeenCalledWith(MOVE_URL, {
            entry_ids: ['e-1'],
            project_id: 'p-y',
            seconds: 7200,
        });
        expect(addNotification).toHaveBeenCalledWith(
            'success',
            '2 h moved to Project Y. Your total did not change.'
        );
        expect(byTestId('profitability-move-hours-part')).toHaveLength(0);
    });

    it('keeps an untouched entry of 7 h 50 min whole, although the field is rounded', async () => {
        serve(body({ entries: [entry('e-9', '2027-01-15', 7 * H + 50 * 60)] }));
        await mountWithTarget(0);
        expect(partField().value).toBe('7.83');
        partField().focus();
        partField().blur();
        await flushPromises();
        expect(partField().value).toBe('7.83');
        expect(byTestId('profitability-move-hours-part-error')).toHaveLength(0);
        await confirm();
        expect(axiosPost).toHaveBeenCalledWith(MOVE_URL, {
            entry_ids: ['e-9'],
            project_id: 'p-y',
        });
    });

    it('does not snap a typed value to quarter hours', async () => {
        await mountWithTarget(0);
        await type('1.1');
        await confirm();
        expect(axiosPost).toHaveBeenCalledWith(MOVE_URL, {
            entry_ids: ['e-1'],
            project_id: 'p-y',
            seconds: 3960,
        });
    });

    it.each(['0.2', '8.5', '20', ''])(
        'refuses %j hours of an 8 h entry under the field',
        async (value) => {
            await mountWithTarget(0);
            await type(value);
            const error = one('profitability-move-hours-part-error');
            expect(error.getAttribute('role')).toBe('alert');
            expect(error.textContent?.trim()).toBe('Enter between 0.25 h and 8 h.');
            expect(partField().getAttribute('aria-invalid')).toBe('true');
            expect(confirmButton().disabled).toBe(true);
            expect(confirmButton().getAttribute('aria-describedby')).toBe(error.id);
            expect(byTestId('profitability-move-hours-result')).toHaveLength(0);
            await confirm();
            expect(axiosPost).not.toHaveBeenCalled();
        }
    );

    it('has no field with several entries or with one of 0.25 h', async () => {
        serve(body({ entries: [...ENTRIES, entry('e-5', '2027-01-15', 900)] }));
        await mountLoaded();
        await tick(0, 1);
        expect(byTestId('profitability-move-hours-part')).toHaveLength(0);
        await tick(0, 1, 4);
        expect(byTestId('profitability-move-hours-part')).toHaveLength(0);
    });

    it('starts again from the whole entry when another entry is selected', async () => {
        await mountWithTarget(0);
        await type('2');
        await tick(0, 1);
        expect(partField().value).toBe('12');
        await confirm();
        expect(axiosPost).toHaveBeenCalledWith(MOVE_URL, {
            entry_ids: ['e-2'],
            project_id: 'p-y',
        });
    });
});

describe('MoveHoursDialog tasks', () => {
    const TARGETS = [
        { ...X, tasks: [] },
        { ...Y, tasks: [{ id: 't-1', name: 'Design' }] },
        { id: 'p-z', name: 'Project Z', color: '#000000', tasks: [{ id: 't-2', name: 'Run' }] },
    ];

    function taskSelect(dialog: VueWrapper) {
        return dialog.findAllComponents(Select)[1]!;
    }

    it('offers the target’s tasks with No task by default and sends the chosen one', async () => {
        serve(body({ targets: TARGETS }));
        const dialog = await mountLoaded();
        await tick(0);
        await to(dialog, 'p-y');
        expect(textOf('profitability-move-hours-task')).toBe('Task (optional)No task');
        taskSelect(dialog).vm.$emit('update:modelValue', 't-1');
        await flushPromises();
        await confirm();
        expect(axiosPost).toHaveBeenCalledWith(MOVE_URL, {
            entry_ids: ['e-1'],
            project_id: 'p-y',
            task_id: 't-1',
        });
    });

    it('clears the task with another target and has no field without tasks', async () => {
        serve(body({ targets: TARGETS }));
        const dialog = await mountLoaded();
        await tick(3);
        await to(dialog, 'p-y');
        taskSelect(dialog).vm.$emit('update:modelValue', 't-1');
        await flushPromises();
        await to(dialog, 'p-x');
        expect(byTestId('profitability-move-hours-task')).toHaveLength(0);
        await to(dialog, 'p-z');
        expect(textOf('profitability-move-hours-task')).toBe('Task (optional)No task');
        await confirm();
        expect(axiosPost).toHaveBeenCalledWith(MOVE_URL, {
            entry_ids: ['e-4'],
            project_id: 'p-z',
        });
    });
});
