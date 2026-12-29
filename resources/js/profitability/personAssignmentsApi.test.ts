import { describe, expect, it, vi } from 'vitest';
import axios from 'axios';
import {
    changedProjectCells,
    fetchPersonAssignments,
    parsePersonAssignments,
    personAssignmentsUrl,
    personCellErrorsFrom422,
    savePersonAssignments,
} from './personAssignmentsApi';

vi.mock('@/utils/useUser', () => ({ getCurrentOrganizationId: () => 'org-1' }));

vi.mock('@inertiajs/vue3', () => ({ usePage: () => ({ props: {} }) }));

vi.mock('axios', () => ({
    default: { get: vi.fn(), put: vi.fn() },
}));

const axiosGet = vi.mocked(axios.get);
const axiosPut = vi.mocked(axios.put);

const H = 3600;
const ORG_URL = 'https://app.example.test/profitability/organizations/org-1';
const MONTHS = ['2027-03-01', '2027-04-01', '2027-05-01', '2027-06-01', '2027-07-01', '2027-08-01'];

function body(data: Record<string, unknown> = {}, meta: Record<string, unknown> = {}) {
    return {
        data: {
            member_id: 'm-1',
            name: 'Ana Ruiz',
            months: {
                '2027-03-01': { available_seconds: 184 * H, assigned_seconds: 30 * H },
                '2027-04-01': { available_seconds: null, assigned_seconds: 0 },
            },
            projects: [
                {
                    project_id: 'p-a',
                    name: 'Alpha',
                    color: '#ff0000',
                    client_name: 'Client A',
                    is_archived: false,
                    can_edit: true,
                    months: { '2027-03-01': 20 * H },
                },
            ],
            other_months: { '2027-03-01': 10 * H },
            assignable_projects: [
                {
                    project_id: 'p-d',
                    name: 'Delta',
                    color: '#00ff00',
                    client_name: null,
                    is_archived: false,
                },
                {
                    project_id: 'p-z',
                    name: 'Archived Zed',
                    color: '#0000ff',
                    client_name: null,
                    is_archived: true,
                },
            ],
            ...data,
        },
        meta: {
            from: '2027-03',
            months: MONTHS,
            current_month: '2027-03-01',
            today: '2027-03-10',
            ...meta,
        },
    };
}

function unprocessable(errors: Record<string, string[]>) {
    return Object.assign(new Error('Unprocessable'), {
        response: { status: 422, data: { message: 'Invalid', errors } },
    });
}

describe('parsePersonAssignments', () => {
    it('reads the months without minimum hours', () => {
        const month = { available_seconds: null, no_minimum: true, assigned_seconds: 3600 };
        const parsed = parsePersonAssignments(body({ months: { '2027-03-01': month } }));
        expect(parsed?.data.months['2027-03-01']).toEqual(month);
    });

    it('parses the whole payload, keeping null availability', () => {
        const parsed = parsePersonAssignments(body());
        expect(parsed?.data.name).toBe('Ana Ruiz');
        expect(parsed?.data.months['2027-04-01']).toEqual({
            available_seconds: null,
            no_minimum: false,
            assigned_seconds: 0,
        });
        expect(parsed?.data.projects).toEqual([
            {
                project_id: 'p-a',
                name: 'Alpha',
                color: '#ff0000',
                client_name: 'Client A',
                is_archived: false,
                can_edit: true,
                months: { '2027-03-01': 20 * H },
            },
        ]);
        expect(parsed?.data.other_months).toEqual({ '2027-03-01': 10 * H });
        expect(parsed?.data.assignable_projects.map((project) => project.project_id)).toEqual([
            'p-d',
            'p-z',
        ]);
        expect(parsed?.meta).toEqual({
            from: '2027-03',
            months: MONTHS,
            current_month: '2027-03-01',
            today: '2027-03-10',
        });
    });

    it('drops malformed projects and assignable entries', () => {
        const parsed = parsePersonAssignments(
            body({
                projects: [{ name: 'No id' }, 'garbage', body().data.projects[0]],
                assignable_projects: [
                    { project_id: 'p-x' },
                    null,
                    body().data.assignable_projects[0],
                ],
            })
        );
        expect(parsed?.data.projects.map((project) => project.project_id)).toEqual(['p-a']);
        expect(parsed?.data.assignable_projects.map((project) => project.project_id)).toEqual([
            'p-d',
        ]);
    });

    it('reads {} and [] month maps as empty and drops non-numeric seconds', () => {
        const parsed = parsePersonAssignments(
            body({
                projects: [{ ...body().data.projects[0], months: [] }],
                other_months: {},
            })
        );
        expect(parsed?.data.projects[0]?.months).toEqual({});
        expect(parsed?.data.other_months).toEqual({});

        const listed = parsePersonAssignments(
            body({
                other_months: [],
                projects: [{ ...body().data.projects[0], months: { '2027-03-01': 'x' } }],
            })
        );
        expect(listed?.data.other_months).toEqual({});
        expect(listed?.data.projects[0]?.months).toEqual({});
    });

    it('reads is_archived on assignable projects, missing or non-boolean as false', () => {
        const parsed = parsePersonAssignments(
            body({
                assignable_projects: [
                    { project_id: 'p-1', name: 'One', is_archived: true },
                    { project_id: 'p-2', name: 'Two' },
                    { project_id: 'p-3', name: 'Three', is_archived: 'yes' },
                ],
            })
        );
        expect(parsed?.data.assignable_projects.map((project) => project.is_archived)).toEqual([
            true,
            false,
            false,
        ]);
        expect(parsed?.data.assignable_projects[1]?.client_name).toBeNull();
    });

    it('rejects a payload without meta, data or a person', () => {
        expect(parsePersonAssignments({ data: body().data })).toBeNull();
        expect(parsePersonAssignments({ meta: body().meta })).toBeNull();
        expect(parsePersonAssignments(body({ name: 42 }))).toBeNull();
        expect(parsePersonAssignments(null)).toBeNull();
    });
});

describe('fetchPersonAssignments', () => {
    it('builds the person URL and sends from only when set', async () => {
        const url = personAssignmentsUrl(ORG_URL, 'm-1');
        expect(url).toBe(`${ORG_URL}/people/m-1/assignments`);

        axiosGet.mockResolvedValueOnce({ data: body() });
        await fetchPersonAssignments(url, '2027-05');
        expect(axiosGet).toHaveBeenLastCalledWith(url, { params: { from: '2027-05' } });

        axiosGet.mockResolvedValueOnce({ data: body() });
        await fetchPersonAssignments(url, null);
        expect(axiosGet).toHaveBeenLastCalledWith(url, { params: undefined });
    });

    it('throws on a malformed payload', async () => {
        axiosGet.mockResolvedValueOnce({ data: { data: [] } });
        await expect(fetchPersonAssignments('https://x.test', null)).rejects.toThrow(
            'Malformed person assignments payload'
        );
    });
});

describe('savePersonAssignments and personCellErrorsFrom422', () => {
    const sent = [
        { project_id: 'p-a', month: '2027-03-01', planned_seconds: 7200 },
        { project_id: 'p-b', month: '2027-04-01', planned_seconds: 3600 },
        { project_id: 'p-c', month: '2027-05-01', planned_seconds: 1800 },
    ];

    it('puts the changed cells and removed projects', async () => {
        axiosPut.mockResolvedValueOnce({ status: 204 });
        await savePersonAssignments('https://x.test/people/m-1/assignments', {
            cells: sent,
            removed_project_ids: ['p-9'],
        });
        expect(axiosPut).toHaveBeenCalledWith('https://x.test/people/m-1/assignments', {
            cells: sent,
            removed_project_ids: ['p-9'],
        });
    });

    it('maps cells.{i}.planned_seconds|month|project_id back to the sent cells', () => {
        const errors = personCellErrorsFrom422(
            unprocessable({
                'cells.1.planned_seconds': [
                    'Ana Ruiz has only 2 h free in Apr 2027. Assign 2 h or less.',
                ],
                'cells.0.month': ['Past months are read-only.'],
                'cells.2.project_id': ['The project id field must be a valid UUID.'],
                removed_project_ids: ['The removed project ids field has a duplicate value.'],
            }),
            sent
        );
        expect(errors).toEqual({
            cells: {
                'p-b|2027-04-01': 'Ana Ruiz has only 2 h free in Apr 2027. Assign 2 h or less.',
                'p-a|2027-03-01': 'Past months are read-only.',
                'p-c|2027-05-01': 'The project id field must be a valid UUID.',
            },
            general: 'The removed project ids field has a duplicate value.',
        });
    });

    it('sends an unknown index to general', () => {
        const errors = personCellErrorsFrom422(
            unprocessable({ 'cells.7.planned_seconds': ['Too much'] }),
            sent
        );
        expect(errors).toEqual({ cells: {}, general: 'Too much' });
    });

    it('is null for anything but a 422', () => {
        expect(personCellErrorsFrom422(new Error('Network Error'), sent)).toBeNull();
        expect(
            personCellErrorsFrom422(
                Object.assign(new Error('x'), { response: { status: 500 } }),
                sent
            )
        ).toBeNull();
        expect(
            personCellErrorsFrom422(
                Object.assign(new Error('x'), { response: { status: 404 } }),
                sent
            )
        ).toBeNull();
    });
});

describe('changedProjectCells', () => {
    it('leaves out unchanged cells and cells of removed projects, in edit order', () => {
        const cells = changedProjectCells(
            {
                'p-b|2027-04-01': {
                    project_id: 'p-b',
                    month: '2027-04-01',
                    original: 0,
                    value: 10 * H,
                },
                'p-a|2027-03-01': {
                    project_id: 'p-a',
                    month: '2027-03-01',
                    original: 20 * H,
                    value: 20 * H,
                },
                'p-c|2027-03-01': {
                    project_id: 'p-c',
                    month: '2027-03-01',
                    original: 5 * H,
                    value: 0,
                },
                'p-x|2027-03-01': {
                    project_id: 'p-x',
                    month: '2027-03-01',
                    original: 0,
                    value: 3 * H,
                },
            },
            ['p-x']
        );
        expect(cells).toEqual([
            { project_id: 'p-b', month: '2027-04-01', planned_seconds: 10 * H },
            { project_id: 'p-c', month: '2027-03-01', planned_seconds: 0 },
        ]);
    });
});
