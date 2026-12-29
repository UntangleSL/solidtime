import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { computed, nextTick } from 'vue';
import { mount, type VueWrapper } from '@vue/test-utils';
import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query';
import axios from 'axios';
import PersonAssignmentsDialog from './PersonAssignmentsDialog.vue';
import { NumberField } from '@/packages/ui/src/number-field';
import { Combobox } from '@/packages/ui/src/combobox';

const { pageProps, addNotification } = vi.hoisted(() => ({
    pageProps: {} as Record<string, unknown>,
    addNotification: vi.fn(),
}));

vi.mock('@inertiajs/vue3', () => ({
    usePage: () => ({ props: pageProps }),
}));

vi.mock('@/utils/useUser', () => ({ getCurrentOrganizationId: () => 'org-1' }));

vi.mock('@/utils/notification', () => ({ useNotificationsStore: () => ({ addNotification }) }));

vi.mock('@/utils/useOrganizationQuery', () => ({
    useOrganizationQuery: () => ({
        organization: computed(() => ({ number_format: 'comma-point' })),
    }),
}));

vi.mock('axios', () => ({
    default: { get: vi.fn(), put: vi.fn() },
}));

const axiosGet = vi.mocked(axios.get);
const axiosPut = vi.mocked(axios.put);

const H = 3600;
const ORG_URL = 'https://app.example.test/profitability/organizations/org-1';
const PERSON_URL = `${ORG_URL}/people/m-1/assignments`;
const MONTHS = ['2027-03-01', '2027-04-01', '2027-05-01', '2027-06-01', '2027-07-01', '2027-08-01'];

const labels = {
    common: {
        no_minimum: 'No minimum hours',
        total: 'Total',
        try_again: 'Try again',
        save_error: 'Couldn’t save your changes. Nothing was changed. Try again.',
        discard_changes: 'Discard changes',
        this_month_suffix: '(this month)',
        previous_months: 'Previous months',
        next_months: 'Next months',
        this_month: 'This month',
    },
    assignments: {
        save: 'Save assignments',
        saved: 'Assignments saved.',
        unsaved: 'Unsaved changes: :n',
        save_disabled_reason: 'Fix the highlighted months before saving.',
        over_error: ':name has only :free free in :month. Assign :free or less.',
        no_free_error: ':name has no free hours in :month.',
        past_note: 'Past months are read-only.',
    },
    occupancy: {
        cell: {
            free: ':n h free',
            over: ':n h over',
            full: 'No free hours',
            none: 'No available hours',
        },
        no_working_week: 'No working week',
        meter_valuetext: ':assigned of :available assigned, :free',
        meter_no_free: 'no free hours',
        person: {
            open_aria: 'Open the assignments of :name',
            title: ':name: assignments',
            description: 'Hours per project and month. Changes are saved together.',
            columns: { project: 'Project' },
            rows: { total: 'Total assigned', available: 'Available' },
            other_projects: 'Other projects',
            other_projects_tooltip: 'Hours on projects you do not manage.',
            read_only_note: 'You can change the projects you manage. Other rows are read-only.',
            archived: 'Archived',
            add_project: 'Add project',
            search_projects: 'Search projects',
            picker_empty: 'No more projects to add.',
            remove_aria: 'Remove :project from the assignments of :name',
            remove_helper:
                'Removing a project clears this person’s hours on it from this month on. Past months stay.',
            cell_aria: ':project, :month, assigned hours',
            empty_title: 'No assignments in these months',
            empty_body: 'Add a project to plan this person’s hours.',
            load_error: 'Couldn’t load the assignments. Try again.',
            close: 'Close assignments',
        },
    },
};

function share() {
    pageProps.profitability = {
        enabled: true,
        views: ['projects', 'clients', 'people', 'occupancy', 'settings'],
        organization_url: ORG_URL,
        labels,
    };
}

/**
 * April 2027 is the server's current month (March is past). April is full: Alpha 100 h + Beta 76 h of
 * 176 h. Client Project is read-only; Retired is archived and editable; 8 h in May on hidden projects.
 */
function payload(data: Record<string, unknown> = {}, meta: Record<string, unknown> = {}) {
    return {
        data: {
            data: {
                member_id: 'm-1',
                name: 'Ana Ruiz',
                months: {
                    '2027-03-01': { available_seconds: 184 * H, assigned_seconds: 20 * H },
                    '2027-04-01': { available_seconds: 176 * H, assigned_seconds: 176 * H },
                    '2027-05-01': { available_seconds: 160 * H, assigned_seconds: 18 * H },
                    '2027-06-01': { available_seconds: null, assigned_seconds: 5 * H },
                    '2027-07-01': { available_seconds: 160 * H, assigned_seconds: 0 },
                    '2027-08-01': { available_seconds: 160 * H, assigned_seconds: 0 },
                },
                projects: [
                    {
                        project_id: 'p-a',
                        name: 'Alpha',
                        color: '#ef5350',
                        client_name: null,
                        is_archived: false,
                        can_edit: true,
                        months: { '2027-03-01': 20 * H, '2027-04-01': 100 * H },
                    },
                    {
                        project_id: 'p-b',
                        name: 'Beta',
                        color: '#42a5f5',
                        client_name: 'Client B',
                        is_archived: false,
                        can_edit: true,
                        months: { '2027-04-01': 76 * H },
                    },
                    {
                        project_id: 'p-c',
                        name: 'Client Project',
                        color: '#66bb6a',
                        client_name: 'Client C',
                        is_archived: false,
                        can_edit: false,
                        months: { '2027-05-01': 10 * H },
                    },
                    {
                        project_id: 'p-r',
                        name: 'Retired',
                        color: '#bdbdbd',
                        client_name: null,
                        is_archived: true,
                        can_edit: true,
                        months: { '2027-06-01': 5 * H },
                    },
                ],
                other_months: { '2027-05-01': 8 * H },
                assignable_projects: [
                    {
                        project_id: 'p-d',
                        name: 'Delta',
                        color: '#ab47bc',
                        client_name: null,
                        is_archived: false,
                    },
                    {
                        project_id: 'p-z',
                        name: 'Zulu Old',
                        color: '#8d6e63',
                        client_name: 'Client Z',
                        is_archived: true,
                    },
                ],
                ...data,
            },
            meta: {
                from: '2027-03',
                months: MONTHS,
                current_month: '2027-04-01',
                today: '2027-04-10',
                ...meta,
            },
        },
    };
}

let wrapper: VueWrapper | null = null;

function mountDialog() {
    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    wrapper = mount(PersonAssignmentsDialog, {
        props: { show: true, memberId: 'm-1', memberName: 'Ana', initialFrom: '2027-03' },
        attachTo: document.body,
        global: {
            plugins: [[VueQueryPlugin, { queryClient }]],
            // NumberField reads the organization's number format through an inject (core app.ts)
            provide: { organization: computed(() => ({ number_format: 'comma-point' })) },
        },
    });
    return wrapper;
}

async function settle() {
    for (let i = 0; i < 4; i++) {
        await nextTick();
        await new Promise((resolve) => setTimeout(resolve, 0));
    }
    await nextTick();
}

function query(testid: string, root: ParentNode = document.body): HTMLElement | null {
    return root.querySelector<HTMLElement>(`[data-testid="${testid}"]`);
}

function all(testid: string, root: ParentNode = document.body): HTMLElement[] {
    return Array.from(root.querySelectorAll<HTMLElement>(`[data-testid="${testid}"]`));
}

function text(element: Element | null | undefined): string {
    return element?.textContent?.replace(/\s+/g, ' ').trim() ?? '';
}

function row(projectId: string): HTMLElement | null {
    return document.body.querySelector<HTMLElement>(
        `[data-testid="profitability-person-assignments-row"][data-project-id="${projectId}"]`
    );
}

function cellOf(projectId: string, month: string): HTMLElement | null {
    return row(projectId)?.querySelector<HTMLElement>(`[data-month="${month}"]`) ?? null;
}

function total(month: string): HTMLElement | null {
    return document.body.querySelector<HTMLElement>(
        `[data-testid="profitability-person-assignments-total"][data-month="${month}"]`
    );
}

function available(month: string): HTMLElement | null {
    return document.body.querySelector<HTMLElement>(
        `[data-testid="profitability-person-assignments-available"][data-month="${month}"]`
    );
}

function field(project: string, month: string) {
    return wrapper!
        .findAllComponents(NumberField)
        .find(
            (item) =>
                item.find('input').attributes('aria-label') ===
                `${project}, ${month}, assigned hours`
        );
}

async function type(project: string, month: string, value: number | null) {
    const target = field(project, month);
    if (!target) throw new Error(`No input for ${project} in ${month}`);
    target.vm.$emit('update:modelValue', value);
    await settle();
}

/**
 * Opens the Add project picker as a click does: focus on its trigger first (with focus left on another
 * button of the dialog, the list would see a focus outside and close at once).
 */
async function openPicker() {
    query('profitability-person-assignments-add-project-trigger')?.focus();
    wrapper!.findComponent(Combobox).vm.$emit('update:open', true);
    await settle();
}

function saveButton(): HTMLButtonElement {
    return query('profitability-person-assignments-save') as HTMLButtonElement;
}

async function open(response = payload()) {
    share();
    axiosGet.mockResolvedValue(response);
    mountDialog();
    await vi.waitFor(() => expect(query('profitability-person-assignments-table')).not.toBeNull());
    await settle();
}

describe('PersonAssignmentsDialog', () => {
    beforeEach(() => {
        for (const key of Object.keys(pageProps)) delete pageProps[key];
        axiosGet.mockReset();
        axiosPut.mockReset();
        addNotification.mockReset();
    });

    afterEach(() => {
        wrapper?.unmount();
        wrapper = null;
        document.body.innerHTML = '';
    });

    it('requests the person endpoint with the Occupancy window and renders one row per project', async () => {
        await open();

        expect(axiosGet).toHaveBeenCalledWith(PERSON_URL, { params: { from: '2027-03' } });
        expect(query('profitability-person-assignments-dialog')).not.toBeNull();
        expect(text(query('profitability-person-assignments-dialog'))).toContain(
            'Ana Ruiz: assignments'
        );
        expect(
            all('profitability-person-assignments-row').map((item) =>
                item.getAttribute('data-project-id')
            )
        ).toEqual(['p-a', 'p-b', 'p-c', 'p-r']);
        expect(text(row('p-b'))).toContain('Client B');
        expect(all('profitability-person-assignments-archived', row('p-r')!)).toHaveLength(1);
        expect(all('profitability-person-assignments-archived', row('p-a')!)).toHaveLength(0);
        expect(text(query('profitability-person-assignments-window'))).toBe('Mar – Aug 2027');

        // The hidden projects: one bare row with the May total
        const other = query('profitability-person-assignments-other-row');
        expect(text(other)).toContain('Other projects');
        expect(text(other?.querySelector('[data-month="2027-05-01"]'))).toBe('8 h');
    });

    it('omits the Other projects row when other_months has no hours in the window', async () => {
        await open(payload({ other_months: { '2027-12-01': 8 * H } }));
        expect(query('profitability-person-assignments-other-row')).toBeNull();
    });

    it('renders past months and read-only rows as text, with the read-only and past notes', async () => {
        await open();

        // March is past: Alpha's March is text; April on is an input
        expect(
            all('profitability-person-assignments-cell', cellOf('p-a', '2027-03-01')!)
        ).toHaveLength(0);
        expect(text(cellOf('p-a', '2027-03-01'))).toBe('20 h');
        expect(
            all('profitability-person-assignments-cell', cellOf('p-a', '2027-04-01')!)
        ).toHaveLength(1);
        // Client Project cannot be edited: text only, no remove button
        expect(all('profitability-person-assignments-cell', row('p-c')!)).toHaveLength(0);
        expect(text(cellOf('p-c', '2027-05-01'))).toBe('10 h');
        expect(all('profitability-person-assignments-remove', row('p-c')!)).toHaveLength(0);
        expect(all('profitability-person-assignments-remove', row('p-a')!)).toHaveLength(1);

        expect(text(query('profitability-person-assignments-read-only-note'))).toBe(
            'You can change the projects you manage. Other rows are read-only.'
        );
        expect(text(query('profitability-person-assignments-past-note'))).toBe(
            'Past months are read-only.'
        );
    });

    it('shows neither note when every row is editable and no month is past', async () => {
        const response = payload(
            {
                projects: [payload().data.data.projects[1]],
                other_months: {},
            },
            { current_month: '2027-03-01' }
        );
        await open(response);

        expect(query('profitability-person-assignments-read-only-note')).toBeNull();
        expect(query('profitability-person-assignments-past-note')).toBeNull();
        expect(query('profitability-person-assignments-this-month')).toBeNull();
    });

    it('blocks a raise that does not fit with the free-hours message and disables Save', async () => {
        await open();

        await type('Beta', 'Apr 2027', 80);

        expect(text(query('profitability-person-assignments-cell-error'))).toBe(
            'Ana Ruiz has only 76 h free in Apr 2027. Assign 76 h or less.'
        );
        expect(saveButton().disabled).toBe(true);
        expect(text(query('profitability-person-assignments-unsaved'))).toBe(
            'Fix the highlighted months before saving.'
        );
    });

    it('lets hours move between two projects of a full month without an error (DC-2)', async () => {
        await open();

        await type('Beta', 'Apr 2027', 80);
        await type('Alpha', 'Apr 2027', 96);

        expect(all('profitability-person-assignments-cell-error')).toHaveLength(0);
        expect(saveButton().disabled).toBe(false);
        expect(text(query('profitability-person-assignments-unsaved'))).toBe('Unsaved changes: 2');
        expect(total('2027-04-01')?.getAttribute('data-status')).toBe('full');
    });

    it('shows the no-free-hours message in a month without a working week', async () => {
        await open();

        await type('Retired', 'Jun 2027', 6);

        expect(text(query('profitability-person-assignments-cell-error'))).toBe(
            'Ana Ruiz has no free hours in Jun 2027.'
        );
        expect(saveButton().disabled).toBe(true);
    });

    it('has no limit in a month without minimum hours and says so', async () => {
        const base = payload().data.data.months;
        await open(
            payload({
                months: {
                    ...base,
                    // The whole month, and a mixed month whose ordinary days are already used up
                    '2027-06-01': {
                        available_seconds: null,
                        no_minimum: true,
                        assigned_seconds: 5 * H,
                    },
                    '2027-07-01': {
                        available_seconds: 40 * H,
                        no_minimum: true,
                        assigned_seconds: 40 * H,
                    },
                },
            })
        );
        await type('Alpha', 'Jun 2027', 200);
        await type('Alpha', 'Jul 2027', 200);
        expect(all('profitability-person-assignments-cell-error')).toHaveLength(0);
        expect(saveButton().disabled).toBe(false);
        expect(text(total('2027-06-01'))).toBe('205 h No minimum hours');
        expect(text(available('2027-06-01'))).toBe('No minimum hours');
        expect(text(total('2027-07-01'))).toBe('240 h No minimum hours');
        expect(text(available('2027-07-01'))).toBe('40 h');
        expect(total('2027-07-01')?.querySelector('[role="meter"]')).toBeNull();
    });

    it('footer: Total assigned follows typed values with a meter and the red over state; Available', async () => {
        await open();

        expect(text(total('2027-04-01'))).toContain('176 h');
        expect(total('2027-04-01')?.getAttribute('data-status')).toBe('full');
        expect(total('2027-04-01')?.querySelector('[role="meter"]')).not.toBeNull();

        await type('Beta', 'Apr 2027', 80);
        const april = total('2027-04-01');
        expect(april?.getAttribute('data-status')).toBe('over');
        expect(text(april)).toContain('180 h');
        expect(text(april)).toContain('4 h over');
        const status = april?.querySelector(
            '[data-testid="profitability-person-assignments-status"]'
        );
        expect(status?.className).toContain('text-red-700');
        expect(status?.querySelector('svg')).not.toBeNull();

        expect(text(available('2027-04-01'))).toBe('176 h');
        expect(text(available('2027-06-01'))).toBe('No working week');
        expect(text(total('2027-05-01'))).toContain('18 h');
        expect(text(total('2027-05-01'))).toContain('142 h free');
    });

    it('adds a project from the picker, archived ones after active ones with a badge', async () => {
        await open();
        expect(text(document.body)).toContain(
            'Removing a project clears this person’s hours on it from this month on. Past months stay.'
        );
        const picker = wrapper!.findComponent(Combobox);
        await openPicker();

        const options = all('profitability-person-assignments-project-option');
        expect(options.map((option) => option.getAttribute('data-project-id'))).toEqual([
            'p-d',
            'p-z',
        ]);
        expect(text(options[1])).toContain('Archived');
        expect(text(options[0])).not.toContain('Archived');

        picker.vm.$emit('update:modelValue', 'p-z');
        await settle();

        expect(
            all('profitability-person-assignments-row').map((item) =>
                item.getAttribute('data-project-id')
            )
        ).toEqual(['p-a', 'p-b', 'p-c', 'p-r', 'p-z']);
        expect(all('profitability-person-assignments-archived', row('p-z')!)).toHaveLength(1);
        expect(document.activeElement?.getAttribute('aria-label')).toBe(
            'Zulu Old, Apr 2027, assigned hours'
        );

        await openPicker();
        expect(
            all('profitability-person-assignments-project-option').map((option) =>
                option.getAttribute('data-project-id')
            )
        ).toEqual(['p-d']);
    });

    it('saves hours on an added archived project like any other', async () => {
        await open();
        axiosPut.mockResolvedValue({ status: 204 });
        wrapper!.findComponent(Combobox).vm.$emit('update:modelValue', 'p-z');
        await settle();
        await type('Zulu Old', 'May 2027', 12);
        saveButton().click();
        await settle();

        expect(axiosPut).toHaveBeenCalledWith(PERSON_URL, {
            cells: [{ project_id: 'p-z', month: '2027-05-01', planned_seconds: 12 * H }],
            removed_project_ids: [],
        });
    });

    it('removes a persisted row as a pending edit and drops a just-added row', async () => {
        await open();

        (query('profitability-person-assignments-remove', row('p-b')!) as HTMLElement).click();
        await settle();
        expect(row('p-b')?.querySelector('.line-through')).not.toBeNull();
        expect(text(cellOf('p-b', '2027-04-01'))).toBe('—');
        expect(all('profitability-person-assignments-cell', row('p-b')!)).toHaveLength(0);
        expect(text(total('2027-04-01'))).toContain('100 h');
        expect(text(query('profitability-person-assignments-unsaved'))).toBe('Unsaved changes: 1');

        wrapper!.findComponent(Combobox).vm.$emit('update:modelValue', 'p-d');
        await settle();
        await type('Delta', 'Apr 2027', 4);
        (query('profitability-person-assignments-remove', row('p-d')!) as HTMLElement).click();
        await settle();
        expect(row('p-d')).toBeNull();
        expect(text(query('profitability-person-assignments-unsaved'))).toBe('Unsaved changes: 1');
    });

    it('saves once with the changed cells and removals, toasts and refreshes', async () => {
        await open();
        axiosPut.mockResolvedValue({ status: 204 });
        const requestsBefore = axiosGet.mock.calls.length;

        await type('Alpha', 'Apr 2027', 90);
        (query('profitability-person-assignments-remove', row('p-b')!) as HTMLElement).click();
        await settle();
        saveButton().click();
        await settle();

        expect(axiosPut).toHaveBeenCalledTimes(1);
        expect(axiosPut).toHaveBeenCalledWith(PERSON_URL, {
            cells: [{ project_id: 'p-a', month: '2027-04-01', planned_seconds: 90 * H }],
            removed_project_ids: ['p-b'],
        });
        expect(addNotification).toHaveBeenCalledWith('success', 'Assignments saved.');
        expect(axiosGet.mock.calls.length).toBeGreaterThan(requestsBefore);
        // Still open, nothing pending
        expect(query('profitability-person-assignments-dialog')).not.toBeNull();
        expect(text(query('profitability-person-assignments-unsaved'))).toBe('Unsaved changes: 0');
    });

    it('keeps the edits and shows the server message on the cell after a 422', async () => {
        await open();
        axiosPut.mockRejectedValue(
            Object.assign(new Error('Unprocessable'), {
                response: {
                    status: 422,
                    data: {
                        message: 'Invalid',
                        errors: {
                            'cells.0.planned_seconds': [
                                'Ana Ruiz has only 50 h free in Jul 2027. Assign 50 h or less.',
                            ],
                        },
                    },
                },
            })
        );

        await type('Alpha', 'Jul 2027', 60);
        saveButton().click();
        await settle();

        expect(text(cellOf('p-a', '2027-07-01'))).toContain(
            'Ana Ruiz has only 50 h free in Jul 2027. Assign 50 h or less.'
        );
        expect(field('Alpha', 'Jul 2027')?.props('modelValue')).toBe(60);
        expect(addNotification).not.toHaveBeenCalled();
    });

    it('toasts the save error on a transport failure', async () => {
        await open();
        axiosPut.mockRejectedValue(new Error('Network Error'));

        await type('Alpha', 'Jul 2027', 10);
        saveButton().click();
        await settle();

        expect(addNotification).toHaveBeenCalledWith(
            'error',
            'Couldn’t save your changes. Nothing was changed. Try again.'
        );
    });

    it('keeps typed values across window moves and still counts them for Save', async () => {
        await open();
        await type('Alpha', 'Jul 2027', 10);

        const next = [
            '2027-09-01',
            '2027-10-01',
            '2027-11-01',
            '2027-12-01',
            '2028-01-01',
            '2028-02-01',
        ];
        axiosGet.mockResolvedValue(
            payload(
                {
                    months: Object.fromEntries(
                        next.map((month) => [
                            month,
                            { available_seconds: 160 * H, assigned_seconds: 0 },
                        ])
                    ),
                },
                { from: '2027-09', months: next }
            )
        );
        (query('profitability-person-assignments-next') as HTMLElement).click();
        await settle();

        expect(axiosGet).toHaveBeenLastCalledWith(PERSON_URL, { params: { from: '2027-09' } });
        expect(text(query('profitability-person-assignments-window'))).toBe('Sep 2027 – Feb 2028');
        expect(query('profitability-person-assignments-this-month')).not.toBeNull();
        expect(text(query('profitability-person-assignments-unsaved'))).toBe('Unsaved changes: 1');
        expect(saveButton().disabled).toBe(false);
    });

    it('shows the empty state with the picker when nothing is assigned', async () => {
        share();
        axiosGet.mockResolvedValue(payload({ projects: [], other_months: {} }));
        mountDialog();
        await vi.waitFor(() =>
            expect(query('profitability-person-assignments-empty')).not.toBeNull()
        );
        expect(query('profitability-person-assignments-table')).toBeNull();
        expect(text(query('profitability-person-assignments-empty'))).toContain(
            'No assignments in these months'
        );
        expect(wrapper!.findComponent(Combobox).exists()).toBe(true);
    });

    it('shows the load error with Try again', async () => {
        share();
        axiosGet.mockRejectedValue(new Error('Network Error'));
        mountDialog();
        await vi.waitFor(() =>
            expect(query('profitability-person-assignments-error')).not.toBeNull()
        );
        expect(text(query('profitability-person-assignments-error'))).toContain(
            'Couldn’t load the assignments. Try again.'
        );
    });

    it('emits close from the close button', async () => {
        await open();
        const close = query('profitability-person-assignments-close') as HTMLElement;
        expect(close.getAttribute('aria-label')).toBe('Close assignments');
        close.click();
        await settle();
        expect(wrapper!.emitted('close')).toHaveLength(1);
    });
});
