import { beforeEach, describe, expect, it, vi } from 'vitest';
import axios from 'axios';
import { fetchMonthReview, parseMonthReview } from './monthReviewApi';

vi.mock('axios', () => ({ default: { get: vi.fn() } }));

const axiosGet = vi.mocked(axios.get);

const URL = 'https://app.example.test/profitability/organizations/org-1/projects/p-1/month-review';

const person = {
    member_id: 'm-ana',
    name: 'Ana Ruiz',
    is_placeholder: false,
    assigned_seconds: 72000,
    logged_seconds: 43200,
    closed: true,
    available_seconds: null,
    elapsed_seconds: null,
};

function body(data: Record<string, unknown> = {}) {
    return {
        data: {
            month: '2027-02-01',
            state: 'review',
            closes_on: '2027-03-07',
            review_ends_on: '2027-03-30',
            final_from: '2027-03-31',
            people: [person],
            moves: [],
            ...data,
        },
        meta: {
            default_month: '2027-02-01',
            current_month: '2027-03-01',
            today: '2027-03-10',
        },
    };
}

describe('parseMonthReview', () => {
    it('reads the month, its dates and its people', () => {
        const payload = parseMonthReview(body());

        expect(payload?.data).toMatchObject({
            month: '2027-02-01',
            state: 'review',
            closes_on: '2027-03-07',
            review_ends_on: '2027-03-30',
            final_from: '2027-03-31',
            people: [person],
        });
        expect(payload?.meta).toEqual(body().meta);
    });

    it('keeps a missing assignment and a month without closing dates as null', () => {
        const payload = parseMonthReview(
            body({
                state: null,
                closes_on: null,
                review_ends_on: null,
                final_from: null,
                people: [{ ...person, assigned_seconds: null }],
            })
        );

        expect(payload?.data.state).toBeNull();
        expect(payload?.data.closes_on).toBeNull();
        expect(payload?.data.people[0]?.assigned_seconds).toBeNull();
    });

    it('reads moves with their direction, project and hidden flag', () => {
        const move = {
            member_id: 'm-ana',
            name: 'Ana Ruiz',
            direction: 'in',
            project_name: null,
            hidden: true,
            seconds: 72000,
            date: '2027-03-09',
        };
        const named = { ...move, direction: 'out', project_name: 'Beta', hidden: false };

        const payload = parseMonthReview(
            body({ moves: [move, named, { ...move, direction: 'sideways' }, { name: 'Ana' }] })
        );

        expect(payload?.data.moves).toEqual([move, named]);
    });

    it('drops a person without figures and rejects a body without month or people', () => {
        expect(parseMonthReview(body({ people: [{ name: 'Ana' }] }))?.data.people).toEqual([]);
        expect(parseMonthReview(body({ month: undefined }))).toBeNull();
        expect(parseMonthReview(body({ people: undefined }))).toBeNull();
        expect(parseMonthReview({ data: body().data })).toBeNull();
        expect(parseMonthReview('<html>')).toBeNull();
    });
});

describe('fetchMonthReview', () => {
    beforeEach(() => {
        axiosGet.mockReset();
        axiosGet.mockResolvedValue({ data: body() });
    });

    it('asks for the default month without a parameter and for a chosen one with it', async () => {
        await fetchMonthReview(URL, null);
        await fetchMonthReview(URL, '2027-01');

        expect(axiosGet.mock.calls).toEqual([
            [URL, { params: undefined }],
            [URL, { params: { month: '2027-01' } }],
        ]);
    });

    it('fails on a malformed answer', async () => {
        axiosGet.mockResolvedValue({ data: { data: [] } });

        await expect(fetchMonthReview(URL)).rejects.toThrow('Malformed month review payload');
    });
});
