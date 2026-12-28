import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils';
import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query';
import axios from 'axios';
import { Select } from '@/packages/ui/src/select';
import ClosingSettingsCard from './ClosingSettingsCard.vue';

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
const axiosPut = vi.mocked(axios.put);

const ORG_URL = 'https://app.example.test/profitability/organizations/org-1';

const labels = {
    common: {
        save_error: 'Couldn’t save your changes.',
        load_error: 'Couldn’t load profitability figures.',
        try_again: 'Try again',
        discard_changes: 'Discard changes',
    },
    admin: {
        closing: {
            title: 'Month closing',
            helper: 'Each person closes their own month.',
            close_days: 'People close their month',
            close_days_suffix: 'days after the month ends',
            review_days: 'Project review',
            review_days_suffix: 'more days',
            first_month: 'First month that closes',
            choose_month: 'Choose a month',
            not_set: 'No month closes until you choose one.',
            first_month_helper: 'Earlier months stay open.',
            first_month_fixed: ':month is already final, so this can’t change.',
            preview: {
                title: 'Dates for :month',
                close: 'People can change their hours until :date.',
                review: 'They can move hours between projects until :date.',
                final: 'Final from :date.',
            },
            effect: {
                closes: ':month closes for people as soon as you save.',
                opens: ':month opens again for people until :date.',
                unlocked: ':month will have no closing dates. Its hours can change again.',
                final: ':month becomes final as soon as you save.',
            },
            rule: 'A final month never reopens.',
            save: 'Save closing dates',
            saved: 'Closing dates saved.',
            errors: {
                close_days: 'Enter a whole number from 1 to 28.',
                review_days: 'Enter a whole number from 0 to 90.',
                first_month: 'Choose a month that is not final yet.',
            },
            confirm: {
                title: 'Make :month final now?',
                body: 'With these dates its review has already ended.',
                keep: 'Keep current dates',
                save: 'Save and make final',
            },
        },
    },
};

// 10 March 2027: January is final, February in review until the 30th, March open
function settings(overrides: Record<string, unknown> = {}) {
    return {
        data: {
            data: {
                close_days: 7,
                review_days: 23,
                first_month: '2027-01-01',
                first_month_fixed: true,
                selectable_months: ['2027-02-01', '2027-03-01', '2027-04-01'],
                months: [
                    { month: '2027-02-01', state: 'review' },
                    { month: '2027-03-01', state: 'open' },
                ],
                ...overrides,
            },
            meta: { current_month: '2027-03-01', today: '2027-03-10' },
        },
    };
}

const neverSet = { first_month: null, first_month_fixed: false, months: [] };

const notFinal = { first_month: '2027-02-01', first_month_fixed: false };

let wrapper: VueWrapper | null = null;

async function mountCard() {
    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    wrapper = mount(ClosingSettingsCard, {
        attachTo: document.body,
        global: {
            plugins: [[VueQueryPlugin, { queryClient }]],
            provide: { organization: undefined },
        },
    });
    await flushPromises();
    return wrapper;
}

function byTestId(testid: string): HTMLElement[] {
    return Array.from(document.body.querySelectorAll<HTMLElement>(`[data-testid="${testid}"]`));
}

function card(suffix: string): HTMLElement | undefined {
    return byTestId(`profitability-settings-closing-${suffix}`)[0];
}

function input(field: 'close' | 'review'): HTMLInputElement {
    return document.body.querySelector<HTMLInputElement>(`input#closing-${field}-days`)!;
}

async function type(field: 'close' | 'review', text: string) {
    const element = input(field);
    element.value = text;
    element.dispatchEvent(new Event('input'));
    await flushPromises();
}

async function chooseMonth(month: string) {
    wrapper!.findComponent(Select).vm.$emit('update:modelValue', month);
    await flushPromises();
}

function saveButton(): HTMLButtonElement {
    return card('save') as HTMLButtonElement;
}

async function click(element: HTMLElement | undefined) {
    element?.click();
    await flushPromises();
}

function effectTexts(): string[] {
    return byTestId('profitability-settings-closing-effect').map(
        (effect) => effect.textContent?.trim() ?? ''
    );
}

beforeEach(() => {
    vi.clearAllMocks();
    pageProps.profitability = {
        enabled: true,
        views: ['settings'],
        organization_url: ORG_URL,
        labels,
    };
    axiosPut.mockResolvedValue({ status: 204 });
});

afterEach(() => {
    wrapper?.unmount();
    wrapper = null;
    document.body.innerHTML = '';
});

describe('ClosingSettingsCard', () => {
    it('shows the spinner with aria-busy while it loads', async () => {
        axiosGet.mockReturnValue(new Promise(() => {}));
        await mountCard();
        expect(card('loading')?.getAttribute('aria-busy')).toBe('true');
        expect(card('save')).toBeUndefined();
    });

    it('offers to try again when the settings cannot be loaded', async () => {
        axiosGet.mockRejectedValue(new Error('network'));
        await mountCard();
        // The query retries once before it gives up
        await vi.waitFor(() => expect(card('error')).toBeDefined(), { timeout: 2000 });
        expect(card('error')?.textContent).toContain('Couldn’t load profitability figures.');
        expect(card('error')?.textContent).toContain('Try again');
    });

    it('shows the saved values, their dates and nothing to save', async () => {
        axiosGet.mockResolvedValue(settings());
        await mountCard();
        expect(axiosGet).toHaveBeenCalledWith(`${ORG_URL}/settings/closing`);
        expect(input('close').value).toBe('7');
        expect(input('review').value).toBe('23');
        const preview = card('preview')?.textContent ?? '';
        expect(preview).toContain('Dates for Mar 2027');
        expect(preview).toContain('People can change their hours until 7 Apr 2027.');
        expect(preview).toContain('They can move hours between projects until 30 Apr 2027.');
        expect(preview).toContain('Final from 1 May 2027.');
        expect(effectTexts()).toEqual([]);
        expect(saveButton().disabled).toBe(true);
        expect(card('discard')).toBeUndefined();
    });

    it('disables the first month with the reason once it is final', async () => {
        axiosGet.mockResolvedValue(settings());
        const mounted = await mountCard();
        expect(mounted.findComponent(Select).props('disabled')).toBe(true);
        expect(byTestId('profitability-closing-first-month-helper')[0]?.textContent).toContain(
            'Jan 2027 is already final, so this can’t change.'
        );
        expect(byTestId('profitability-closing-first-month')[0]?.textContent).toContain('Jan 2027');
    });

    it('asks for a month while none was ever saved', async () => {
        axiosGet.mockResolvedValue(settings(neverSet));
        await mountCard();
        expect(input('close').value).toBe('7');
        expect(input('review').value).toBe('23');
        expect(byTestId('profitability-closing-first-month')[0]?.textContent).toContain(
            'Choose a month'
        );
        expect(byTestId('profitability-closing-first-month-helper')[0]?.textContent).toContain(
            'No month closes until you choose one.'
        );
        expect(card('preview')).toBeUndefined();
        expect(saveButton().disabled).toBe(true);

        await type('close', '10');
        expect(saveButton().disabled).toBe(true);

        await chooseMonth('2027-04-01');
        expect(card('preview')?.textContent).toContain('Dates for Apr 2027');
        expect(saveButton().disabled).toBe(false);
    });

    it('updates the dates while typing and leaves out the review of 0 days', async () => {
        axiosGet.mockResolvedValue(settings(notFinal));
        await mountCard();
        await type('close', '10');
        expect(card('preview')?.textContent).toContain(
            'People can change their hours until 10 Apr 2027.'
        );
        await type('review', '0');
        expect(card('preview')?.textContent).not.toContain('move hours between projects');
        expect(card('preview')?.textContent).toContain('Final from 11 Apr 2027.');
    });

    it('refuses values out of range under their field', async () => {
        axiosGet.mockResolvedValue(settings());
        await mountCard();
        for (const text of ['0', '29', '7.5', '']) {
            await type('close', text);
            expect(byTestId('profitability-closing-close-days-error')[0]?.textContent?.trim()).toBe(
                'Enter a whole number from 1 to 28.'
            );
            expect(saveButton().disabled).toBe(true);
            expect(card('preview')).toBeUndefined();
        }
        await type('close', '7');
        await type('review', '91');
        expect(byTestId('profitability-closing-close-days-error')).toHaveLength(0);
        expect(byTestId('profitability-closing-review-days-error')[0]?.textContent?.trim()).toBe(
            'Enter a whole number from 0 to 90.'
        );
        expect(saveButton().disabled).toBe(true);
    });

    it('goes back to the saved values on Discard changes', async () => {
        axiosGet.mockResolvedValue(settings());
        await mountCard();
        await type('close', '12');
        expect(saveButton().disabled).toBe(false);
        await click(card('discard'));
        expect(input('close').value).toBe('7');
        expect(saveButton().disabled).toBe(true);
        expect(card('discard')).toBeUndefined();
    });

    it('saves without a dialog when nothing becomes final, then toasts and refetches', async () => {
        axiosGet.mockResolvedValue(settings());
        await mountCard();
        await type('close', '28');
        expect(effectTexts()).toEqual(['Feb 2027 opens again for people until 28 Mar 2027.']);
        axiosGet.mockResolvedValue(settings({ close_days: 28 }));
        await click(saveButton());
        expect(card('confirm')).toBeUndefined();
        expect(axiosPut).toHaveBeenCalledWith(`${ORG_URL}/settings/closing`, {
            close_days: 28,
            review_days: 23,
            first_month: '2027-01',
        });
        expect(addNotification).toHaveBeenCalledWith('success', 'Closing dates saved.');
        expect(axiosGet).toHaveBeenCalledTimes(2);
        expect(input('close').value).toBe('28');
        expect(saveButton().disabled).toBe(true);
    });

    it('confirms before a month becomes final, naming it', async () => {
        axiosGet.mockResolvedValue(settings());
        await mountCard();
        await type('review', '0');
        expect(effectTexts()).toEqual(['Feb 2027 becomes final as soon as you save.']);
        await click(saveButton());
        expect(card('confirm')?.textContent).toContain('Make Feb 2027 final now?');
        expect(axiosPut).not.toHaveBeenCalled();

        await click(card('keep'));
        expect(card('confirm')).toBeUndefined();
        expect(axiosPut).not.toHaveBeenCalled();
        expect(input('review').value).toBe('0');

        await click(saveButton());
        await click(card('confirm-save'));
        expect(axiosPut).toHaveBeenCalledWith(`${ORG_URL}/settings/closing`, {
            close_days: 7,
            review_days: 0,
            first_month: '2027-01',
        });
        expect(card('confirm')).toBeUndefined();
    });

    it('says which months lose their closing dates, without a dialog', async () => {
        axiosGet.mockResolvedValue(settings(notFinal));
        await mountCard();
        await chooseMonth('2027-04-01');
        expect(effectTexts()).toEqual([
            'Feb 2027 will have no closing dates. Its hours can change again.',
            'Mar 2027 will have no closing dates. Its hours can change again.',
        ]);
        const effects = byTestId('profitability-settings-closing-effect');
        expect(effects.map((effect) => effect.dataset.kind)).toEqual(['unlocked', 'unlocked']);
        expect(effects[0]?.className).not.toContain('amber');
        await click(saveButton());
        expect(card('confirm')).toBeUndefined();
        expect(axiosPut).toHaveBeenCalledWith(`${ORG_URL}/settings/closing`, {
            close_days: 7,
            review_days: 23,
            first_month: '2027-04',
        });
    });

    it('warns in amber that an ended month closes at once', async () => {
        axiosGet.mockResolvedValue(
            settings({
                first_month: '2027-03-01',
                first_month_fixed: false,
                months: [{ month: '2027-03-01', state: 'open' }],
            })
        );
        await mountCard();
        await chooseMonth('2027-02-01');
        expect(effectTexts()).toEqual(['Feb 2027 closes for people as soon as you save.']);
        expect(byTestId('profitability-settings-closing-effect')[0]?.className).toContain('amber');
    });

    it('disables the fields and keeps their values while saving', async () => {
        axiosGet.mockResolvedValue(settings());
        const mounted = await mountCard();
        axiosPut.mockReturnValue(new Promise(() => {}));
        await type('close', '12');
        await click(saveButton());
        expect(input('close').disabled).toBe(true);
        expect(input('review').disabled).toBe(true);
        expect(mounted.findComponent(Select).props('disabled')).toBe(true);
        expect(input('close').value).toBe('12');
        expect(saveButton().disabled).toBe(true);
    });

    it('shows a refused value under its field and keeps the values', async () => {
        axiosGet.mockResolvedValue(settings(notFinal));
        axiosPut.mockRejectedValueOnce({
            response: {
                status: 422,
                data: { errors: { first_month: ['Choose a month that is not final yet.'] } },
            },
        });
        const mounted = await mountCard();
        await chooseMonth('2027-03-01');
        await click(saveButton());
        expect(byTestId('profitability-closing-first-month-error')[0]?.textContent?.trim()).toBe(
            'Choose a month that is not final yet.'
        );
        expect(mounted.findComponent(Select).props('modelValue')).toBe('2027-03-01');
        expect(addNotification).not.toHaveBeenCalled();
        await chooseMonth('2027-04-01');
        expect(byTestId('profitability-closing-first-month-error')).toHaveLength(0);
    });

    it('toasts the save error on a network failure and keeps the values', async () => {
        axiosGet.mockResolvedValue(settings());
        axiosPut.mockRejectedValueOnce(new Error('network'));
        await mountCard();
        await type('close', '12');
        await click(saveButton());
        expect(addNotification).toHaveBeenCalledWith('error', 'Couldn’t save your changes.');
        expect(input('close').value).toBe('12');
        expect(saveButton().disabled).toBe(false);
    });
});
