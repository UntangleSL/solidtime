import { describe, expect, it, vi } from 'vitest';
import axios from 'axios';
import {
    cellErrorsFrom422,
    fetchAssignments,
    isNotFound,
    parseAssignments,
    saveAssignments,
} from './assignmentsApi';

vi.mock('@/utils/useUser', () => ({ getCurrentOrganizationId: () => 'org-1' }));

vi.mock('axios', () => ({
    default: { get: vi.fn(), put: vi.fn() },
}));

const axiosGet = vi.mocked(axios.get);
const axiosPut = vi.mocked(axios.put);

function unprocessable(errors: Record<string, string[]>) {
    return Object.assign(new Error('Unprocessable'), {
        response: { status: 422, data: { message: 'Invalid', errors } },
    });
}

describe('saveAssignments and cellErrorsFrom422', () => {
    const sent = [
        { member_id: 'm-1', month: '2027-03-01', planned_seconds: 7200 },
        { member_id: 'm-2', month: '2027-04-01', planned_seconds: 3600 },
    ];

    it('puts the changed cells and removed people', async () => {
        axiosPut.mockResolvedValueOnce({ status: 204 });
        await saveAssignments('https://x.test/assignments', {
            cells: sent,
            removed_member_ids: ['m-9'],
        });
        expect(axiosPut).toHaveBeenCalledWith('https://x.test/assignments', {
            cells: sent,
            removed_member_ids: ['m-9'],
        });
    });

    it('maps cells.{i}.* messages back to the sent cells', () => {
        const errors = cellErrorsFrom422(
            unprocessable({
                'cells.1.planned_seconds': [
                    'Ben has only 2 h free in Apr 2027. Assign 2 h or less.',
                ],
                'cells.0.month': ['Past months are read-only.'],
                removed_member_ids: ['Bad id'],
            }),
            sent
        );
        expect(errors).toEqual({
            cells: {
                'm-2|2027-04-01': 'Ben has only 2 h free in Apr 2027. Assign 2 h or less.',
                'm-1|2027-03-01': 'Past months are read-only.',
            },
            general: 'Bad id',
        });
    });

    it('is null for anything but a 422', () => {
        expect(cellErrorsFrom422(new Error('Network Error'), sent)).toBeNull();
        expect(
            cellErrorsFrom422(Object.assign(new Error('x'), { response: { status: 500 } }), sent)
        ).toBeNull();
    });
});

function body(
    overrides: Record<string, unknown> = {},
    metaOverrides: Record<string, unknown> = {}
) {
    return {
        data: {
            can_edit: true,
            people: [
                {
                    member_id: 'm-1',
                    name: 'Ana',
                    is_placeholder: false,
                    months: { '2027-03-01': 72000, '2027-04-01': 36000 },
                },
                { member_id: 'm-2', name: 'Former', is_placeholder: true, months: {} },
            ],
            candidates: [
                {
                    member_id: 'm-1',
                    name: 'Ana',
                    months: {
                        '2027-03-01': { available_seconds: 432000, assigned_elsewhere_seconds: 0 },
                        '2027-04-01': { available_seconds: null, assigned_elsewhere_seconds: 3600 },
                    },
                },
            ],
            planned: { '2027-03-01': 72000, '2027-04-01': null },
            ...overrides,
        },
        meta: {
            from: '2027-03',
            months: [
                '2027-03-01',
                '2027-04-01',
                '2027-05-01',
                '2027-06-01',
                '2027-07-01',
                '2027-08-01',
            ],
            current_month: '2027-03-01',
            today: '2027-03-15',
            ...metaOverrides,
        },
    };
}

describe('parseAssignments', () => {
    it('accepts the payload contract', () => {
        const payload = parseAssignments(body());
        expect(payload).not.toBeNull();
        expect(payload?.data.can_edit).toBe(true);
        expect(payload?.data.people).toEqual([
            {
                member_id: 'm-1',
                name: 'Ana',
                is_placeholder: false,
                months: { '2027-03-01': 72000, '2027-04-01': 36000 },
            },
            { member_id: 'm-2', name: 'Former', is_placeholder: true, months: {} },
        ]);
        expect(payload?.meta).toEqual({
            from: '2027-03',
            months: [
                '2027-03-01',
                '2027-04-01',
                '2027-05-01',
                '2027-06-01',
                '2027-07-01',
                '2027-08-01',
            ],
            current_month: '2027-03-01',
            today: '2027-03-15',
        });
    });

    it('keeps null availability and null plan months', () => {
        const payload = parseAssignments(body());
        expect(payload?.data.candidates[0]?.months['2027-04-01']).toEqual({
            available_seconds: null,
            no_minimum: false,
            assigned_elsewhere_seconds: 3600,
        });
        expect(payload?.data.planned).toEqual({ '2027-03-01': 72000, '2027-04-01': null });
    });

    it('reads the months without minimum hours of a candidate', () => {
        const month = { available_seconds: null, no_minimum: true, assigned_elsewhere_seconds: 0 };
        const payload = parseAssignments(
            body({
                candidates: [{ member_id: 'm-1', name: 'Ana', months: { '2027-03-01': month } }],
            })
        );
        expect(payload?.data.candidates[0]?.months['2027-03-01']).toEqual(month);
    });

    it('drops malformed rows and values', () => {
        const payload = parseAssignments(
            body({
                people: [
                    { member_id: 'm-1', name: 'Ana', months: { '2027-03-01': 'x' } },
                    { member_id: 3, name: 'Bad id', months: {} },
                    { name: 'No id' },
                    'nope',
                    // An older serializer may send [] for "no rows in the window"
                    { member_id: 'm-3', name: 'Empty', months: [] },
                ],
                candidates: [{ member_id: 'm-1' }, null, { member_id: 'm-4', name: 'Zoe' }],
            })
        );
        expect(payload?.data.people).toEqual([
            { member_id: 'm-1', name: 'Ana', is_placeholder: false, months: {} },
            { member_id: 'm-3', name: 'Empty', is_placeholder: false, months: {} },
        ]);
        expect(payload?.data.candidates).toEqual([{ member_id: 'm-4', name: 'Zoe', months: {} }]);
    });

    it('defaults can_edit to false and rejects a payload without data or meta', () => {
        expect(parseAssignments(body({ can_edit: 'yes' }))?.data.can_edit).toBe(false);
        expect(parseAssignments(null)).toBeNull();
        expect(parseAssignments({ data: body().data })).toBeNull();
        expect(parseAssignments({ meta: body().meta })).toBeNull();
        expect(parseAssignments(body({}, { current_month: null }))).toBeNull();
    });
});

describe('fetchAssignments', () => {
    it('sends from only when given and throws on a malformed body', async () => {
        axiosGet.mockResolvedValueOnce({ data: body() });
        await fetchAssignments('https://x.test/assignments', '2027-03');
        expect(axiosGet).toHaveBeenLastCalledWith('https://x.test/assignments', {
            params: { from: '2027-03' },
        });

        axiosGet.mockResolvedValueOnce({ data: body() });
        await fetchAssignments('https://x.test/assignments', null);
        expect(axiosGet).toHaveBeenLastCalledWith('https://x.test/assignments', {
            params: undefined,
        });

        axiosGet.mockResolvedValueOnce({ data: { data: {} } });
        await expect(fetchAssignments('https://x.test/assignments')).rejects.toThrow();
    });

    it('recognises a 404 as not found', () => {
        expect(isNotFound(Object.assign(new Error('x'), { response: { status: 404 } }))).toBe(true);
        expect(isNotFound(Object.assign(new Error('x'), { response: { status: 500 } }))).toBe(
            false
        );
    });
});
