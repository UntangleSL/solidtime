import { describe, expect, it } from 'vitest';
import {
    myAssignmentsQueryKey,
    overSeconds,
    parseMyAssignmentProject,
    parseMyAssignments,
    remainingSeconds,
    sortProjects,
    totals,
    type MyAssignmentProject,
} from './myAssignmentsApi';

const H = 3600;

function project(overrides: Partial<MyAssignmentProject> = {}): MyAssignmentProject {
    return {
        project_id: 'p-1',
        name: 'Acme web',
        color: '#ef5350',
        assigned_seconds: 40 * H,
        logged_seconds: 12 * H,
        ...overrides,
    };
}

describe('parseMyAssignments', () => {
    it('parses the 09-10 payload', () => {
        const parsed = parseMyAssignments({
            data: {
                month: '2027-03-01',
                projects: [project(), project({ project_id: 'p-2', name: 'Beta', color: '#000' })],
                days_off_count: 4,
                available_seconds: 160 * H,
                elapsed_seconds: 80 * H,
                working_days: 20,
                elapsed_working_days: 10,
                other_logged_seconds: 3 * H,
                unassigned_seconds: 80 * H,
            },
            meta: { current_month: '2027-03-01', today: '2027-03-15' },
        });
        expect(parsed).toEqual({
            month: '2027-03-01',
            projects: [project(), project({ project_id: 'p-2', name: 'Beta', color: '#000' })],
            days_off_count: 4,
            available_seconds: 160 * H,
            no_minimum: false,
            elapsed_seconds: 80 * H,
            working_days: 20,
            elapsed_working_days: 10,
            other_logged_seconds: 3 * H,
            unassigned_seconds: 80 * H,
            meta: { current_month: '2027-03-01', today: '2027-03-15' },
        });
    });

    it('reads a month without minimum hours', () => {
        const parsed = parseMyAssignments({
            data: { month: '2027-03-01', projects: [], available_seconds: null, no_minimum: true },
        });
        expect(parsed).toMatchObject({ available_seconds: null, no_minimum: true });
    });

    it('keeps absent figures of the month unknown, never 0, and reads absent counts as 0', () => {
        const parsed = parseMyAssignments({
            data: {
                month: '2027-03-01',
                projects: [],
                available_seconds: null,
                unassigned_seconds: 'x',
            },
        });
        expect(parsed?.available_seconds).toBeNull();
        expect(parsed?.elapsed_seconds).toBeNull();
        expect(parsed?.other_logged_seconds).toBeNull();
        expect(parsed?.unassigned_seconds).toBeNull();
        expect(parsed?.working_days).toBe(0);
        expect(parsed?.elapsed_working_days).toBe(0);
    });

    it('returns null without data, month or a project list', () => {
        expect(parseMyAssignments(null)).toBeNull();
        expect(parseMyAssignments({ data: [] })).toBeNull();
        expect(parseMyAssignments({ data: { month: 'March', projects: [] } })).toBeNull();
        expect(parseMyAssignments({ data: { month: '2027-03-01' } })).toBeNull();
    });

    it('drops malformed rows, reads unknown figures as 0 and missing meta as null', () => {
        const parsed = parseMyAssignments({
            data: {
                month: '2027-03-01',
                projects: [
                    { project_id: 'p-1', name: 'Acme', assigned_seconds: 'x', color: '' },
                    { name: 'No id' },
                    'nope',
                ],
            },
        });
        expect(parsed?.projects).toEqual([
            {
                project_id: 'p-1',
                name: 'Acme',
                color: null,
                assigned_seconds: 0,
                logged_seconds: 0,
            },
        ]);
        expect(parsed?.days_off_count).toBe(0);
        expect(parsed?.meta).toEqual({ current_month: null, today: null });
    });

    it('never carries a money key into the parsed rows', () => {
        const row = parseMyAssignmentProject({ ...project(), amount_cents: 100, cost_cents: 50 });
        expect(Object.keys(row ?? {}).sort()).toEqual([
            'assigned_seconds',
            'color',
            'logged_seconds',
            'name',
            'project_id',
        ]);
    });
});

describe('sortProjects', () => {
    it('sorts by assigned hours descending, then name, then id', () => {
        const sorted = sortProjects([
            project({ project_id: 'p-3', name: 'zeta', assigned_seconds: 10 * H }),
            project({ project_id: 'p-2', name: 'Alpha', assigned_seconds: 10 * H }),
            project({ project_id: 'p-1', name: 'Big', assigned_seconds: 50 * H }),
        ]);
        expect(sorted.map((row) => row.project_id)).toEqual(['p-1', 'p-2', 'p-3']);
    });
});

describe('row math', () => {
    it('remaining is max(assigned - logged, 0)', () => {
        expect(remainingSeconds(40 * H, 12 * H)).toBe(28 * H);
        expect(remainingSeconds(40 * H, 40 * H)).toBe(0);
        expect(remainingSeconds(40 * H, 45 * H)).toBe(0);
        expect(remainingSeconds(-5, -5)).toBe(0);
    });

    it('over is the logged time beyond the assignment', () => {
        expect(overSeconds(40 * H, 45 * H)).toBe(5 * H);
        expect(overSeconds(40 * H, 40 * H)).toBe(0);
        expect(overSeconds(40 * H, 12 * H)).toBe(0);
    });

    it('totals add assigned, logged and each row’s remaining', () => {
        expect(
            totals([
                project({ assigned_seconds: 40 * H, logged_seconds: 12 * H }),
                project({ project_id: 'p-2', assigned_seconds: 10 * H, logged_seconds: 15 * H }),
            ])
        ).toEqual({
            assigned_seconds: 50 * H,
            logged_seconds: 27 * H,
            // 28 h on the first project; the 5 h over on the second never cover it
            remaining_seconds: 28 * H,
        });
        expect(totals([])).toEqual({
            assigned_seconds: 0,
            logged_seconds: 0,
            remaining_seconds: 0,
        });
    });

    it('totals count time on other projects as logged only', () => {
        expect(
            totals([project({ assigned_seconds: 40 * H, logged_seconds: 10 * H })], 3 * H)
        ).toEqual({
            assigned_seconds: 40 * H,
            logged_seconds: 13 * H,
            remaining_seconds: 30 * H,
        });
        expect(totals([], 3 * H)).toEqual({
            assigned_seconds: 0,
            logged_seconds: 3 * H,
            remaining_seconds: 0,
        });
    });

    it('keys the query under the profitability prefix that days-off saves invalidate', () => {
        expect(myAssignmentsQueryKey('org-1')).toEqual([
            'profitability',
            'org-1',
            'my-assignments',
        ]);
    });
});
