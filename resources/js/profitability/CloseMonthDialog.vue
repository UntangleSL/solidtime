<script setup lang="ts">
import { computed, ref, useId, watch, type Component } from 'vue';
import { Link } from '@inertiajs/vue3';
import { Info, TriangleAlert } from '@lucide/vue';
import dayjs from 'dayjs';
import DialogModal from '@/packages/ui/src/DialogModal.vue';
import LoadingSpinner from '@/packages/ui/src/LoadingSpinner.vue';
import Button from '@/packages/ui/src/Buttons/Button.vue';
import PrimaryButton from '@/packages/ui/src/Buttons/PrimaryButton.vue';
import SecondaryButton from '@/packages/ui/src/Buttons/SecondaryButton.vue';
import { FieldError } from '@/packages/ui/src/field';
import { useNotificationsStore } from '@/utils/notification';
import { useOrganizationQuery } from '@/utils/useOrganizationQuery';
import { getCurrentOrganizationId } from '@/utils/useUser';
import { formatDeadline, showsHours, useCloseMonth, useMonthDetailQuery } from './closingApi';
import { formatHours, formatMonth } from './format';
import { t, useWorkPlanningProps } from './labels';
import { validationErrors } from './settingsApi';

// "Close month" (UI-SPEC Surface 1e, D-03, O-02): the whole month's available, logged and missing
// hours and what to check, before anything happens. Opening only reads; the confirm button closes.
// A running timer of the month refuses the close. A refusal of the server shows inside the dialog.
const props = defineProps<{
    show: boolean;
    /** `YYYY-MM-01`. */
    month: string;
}>();

const emit = defineEmits<{
    /** Left without closing. */
    close: [];
    /** The month is closed and the lists are refetched. */
    closed: [month: string];
    /** The close request started or ended. */
    saving: [saving: boolean];
}>();

const workPlanning = useWorkPlanningProps();

function label(path: string, params?: Record<string, string | number>): string {
    return t(workPlanning.value.labels ?? null, `my_assignments.${path}`, params);
}

const { organization } = useOrganizationQuery(getCurrentOrganizationId() ?? '');

function hours(seconds: number): string {
    return formatHours(seconds, organization.value?.number_format ?? null);
}

const query = useMonthDetailQuery(
    () => props.month,
    () => props.show
);
const detail = computed(() => query.data.value ?? null);
const failed = computed(() => query.isError.value);
// Figures of an earlier opening are never shown: wait for this dialog's own answer.
const loading = computed(
    () => !failed.value && (!query.isFetchedAfterMount.value || detail.value === null)
);
const ready = computed(() => !loading.value && !failed.value);

const monthName = computed(() => formatMonth(props.month));

const closeMonth = useCloseMonth();
const saving = computed(() => closeMonth.isPending.value);
watch(saving, (value) => emit('saving', value));

const serverError = ref<string | null>(null);
watch(
    () => [props.show, props.month],
    () => (serverError.value = null)
);

const figures = computed(() => {
    const month = detail.value;
    if (month === null) return [];
    const rows: { key: string; value: string; amber: boolean; strong: boolean }[] = [];
    if (month.available_seconds !== null) {
        rows.push({
            key: 'available',
            value: hours(month.available_seconds),
            amber: false,
            strong: false,
        });
    }
    rows.push({ key: 'logged', value: hours(month.logged_seconds), amber: false, strong: false });
    if (month.missing_seconds !== null) {
        rows.push({
            key: 'missing',
            value: hours(month.missing_seconds),
            amber: showsHours(month.missing_seconds),
            strong: true,
        });
    }
    return rows;
});

interface Notice {
    key: string;
    text: string;
    icon: Component;
    amber: boolean;
}

const notices = computed<Notice[]>(() => {
    const month = detail.value;
    if (month === null) return [];
    const list: Notice[] = [];
    function add(key: string, params?: Record<string, string | number>, amber = false) {
        list.push({
            key,
            text: label(`close.${key}`, params),
            icon: amber ? TriangleAlert : Info,
            amber,
        });
    }
    if (month.available_seconds === null) {
        add(month.no_minimum ? 'no_minimum' : 'no_working_week');
    }
    if (month.timer_running) add('timer_running', undefined, true);
    if (showsHours(month.missing_seconds)) add('missing_note');
    if (month.without_project.entries.length > 0) {
        add('without_project', { h: hours(month.without_project.seconds) });
    }
    if (month.working_days_left > 0) add('days_ahead', { n: month.working_days_left });
    if (!month.locks_apply) add('admin_note');
    return list;
});

const consequence = computed(() => {
    const month = detail.value;
    if (month === null || !month.locks_apply) return null;
    const noReview = month.review_ends_on === month.closes_on;
    return label(noReview ? 'close.consequence_no_review' : 'close.consequence', {
        date: formatDeadline(month.closes_on),
        review_date: formatDeadline(month.review_ends_on),
    });
});

const entries = computed(() =>
    (detail.value?.without_project.entries ?? []).map((entry) => ({
        id: entry.id,
        date: dayjs(entry.date).format('ddd D MMM'),
        description: entry.description || label('close.no_description'),
        hours: hours(entry.seconds),
    }))
);

const timerRunning = computed(() => ready.value && detail.value?.timer_running === true);
const timerNoticeId = useId();
const canConfirm = computed(
    () => ready.value && !query.isFetching.value && !timerRunning.value && !saving.value
);

function toast(type: 'success' | 'error', message: string) {
    useNotificationsStore().addNotification(type, message);
}

async function confirm() {
    const month = detail.value;
    if (month === null || !canConfirm.value) return;
    serverError.value = null;
    try {
        await closeMonth.mutateAsync(props.month);
    } catch (error) {
        const fields = validationErrors(error);
        if (fields === null) {
            toast('error', label('month.save_error'));
        } else {
            serverError.value =
                fields.month ?? Object.values(fields)[0] ?? label('month.save_error');
        }
        return;
    }
    toast(
        'success',
        label('month.closed_toast', {
            month: monthName.value,
            date: formatDeadline(month.closes_on),
        })
    );
    emit('closed', props.month);
}

function dismiss() {
    if (!saving.value) emit('close');
}
</script>

<template>
    <DialogModal :show="show" max-width="lg" :closeable="!saving" @close="dismiss">
        <template #title>
            {{ label('close.title', { month: monthName }) }}
        </template>
        <template #content>
            <div class="space-y-4" data-testid="profitability-close-month-dialog">
                <div
                    v-if="loading"
                    class="flex justify-center py-12"
                    aria-busy="true"
                    data-testid="profitability-close-month-loading">
                    <LoadingSpinner />
                </div>
                <div
                    v-else-if="failed"
                    class="flex flex-wrap items-center gap-3"
                    data-testid="profitability-close-month-error">
                    <span>{{ label('close.load_error') }}</span>
                    <Button type="button" variant="ghost" size="sm" @click="query.refetch()">
                        {{ label('try_again') }}
                    </Button>
                </div>
                <template v-else>
                    <dl
                        class="grid grid-cols-[minmax(0,1fr)_auto] gap-x-4 gap-y-1 text-base text-text-primary tabular-nums">
                        <template v-for="figure in figures" :key="figure.key">
                            <dt :class="figure.strong ? 'font-semibold' : ''">
                                {{ label(`close.${figure.key}`) }}
                            </dt>
                            <dd
                                class="flex items-center justify-end gap-1 text-right"
                                :class="[
                                    figure.strong ? 'font-semibold' : '',
                                    figure.amber ? 'text-amber-800 dark:text-amber-400' : '',
                                ]"
                                :data-testid="`profitability-close-month-${figure.key}`">
                                <TriangleAlert
                                    v-if="figure.amber"
                                    class="size-4 shrink-0"
                                    aria-hidden="true" />
                                <span>{{ figure.value }}</span>
                            </dd>
                        </template>
                    </dl>
                    <div
                        v-for="notice in notices"
                        :key="notice.key"
                        class="flex items-start gap-2"
                        data-testid="profitability-close-month-notice"
                        :data-notice="notice.key">
                        <component
                            :is="notice.icon"
                            class="size-4 shrink-0 mt-px"
                            :class="
                                notice.amber
                                    ? 'text-amber-800 dark:text-amber-400'
                                    : 'text-text-tertiary'
                            "
                            aria-hidden="true" />
                        <div class="min-w-0 flex-1 space-y-2">
                            <p :id="notice.key === 'timer_running' ? timerNoticeId : undefined">
                                {{ notice.text }}
                            </p>
                            <template v-if="notice.key === 'without_project'">
                                <div
                                    role="region"
                                    tabindex="0"
                                    :aria-label="label('close.without_project_aria')"
                                    class="max-h-40 overflow-y-auto rounded focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring">
                                    <ul>
                                        <li
                                            v-for="entry in entries"
                                            :key="entry.id"
                                            class="flex items-center gap-3 py-1"
                                            data-testid="profitability-close-month-entry">
                                            <span class="shrink-0 tabular-nums">
                                                {{ entry.date }}
                                            </span>
                                            <span
                                                class="min-w-0 flex-1 truncate text-text-primary"
                                                :title="entry.description">
                                                {{ entry.description }}
                                            </span>
                                            <span class="shrink-0 text-right tabular-nums">
                                                {{ entry.hours }}
                                            </span>
                                        </li>
                                    </ul>
                                </div>
                                <Link
                                    :href="route('time')"
                                    class="inline-block rounded text-accent-500 dark:text-accent-400 hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring">
                                    {{ label('close.go_to_time') }}
                                </Link>
                            </template>
                        </div>
                    </div>
                    <p v-if="consequence" data-testid="profitability-close-month-consequence">
                        {{ consequence }}
                    </p>
                </template>
                <FieldError v-if="serverError" data-testid="profitability-close-month-server-error">
                    {{ serverError }}
                </FieldError>
            </div>
        </template>
        <template #footer>
            <div class="flex flex-wrap justify-end gap-2">
                <SecondaryButton
                    :disabled="saving"
                    data-testid="profitability-close-month-keep"
                    @click="dismiss">
                    {{ label('close.keep_open') }}
                </SecondaryButton>
                <PrimaryButton
                    type="button"
                    class="disabled:opacity-25"
                    :loading="saving"
                    :disabled="!canConfirm"
                    :aria-describedby="timerRunning ? timerNoticeId : undefined"
                    data-testid="profitability-close-month-confirm"
                    @click="confirm">
                    {{ label('close.confirm') }}
                </PrimaryButton>
            </div>
        </template>
    </DialogModal>
</template>
