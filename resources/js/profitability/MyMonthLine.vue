<script setup lang="ts">
import { computed, type Component } from 'vue';
import { CalendarClock, Lock, TriangleAlert } from '@lucide/vue';
import PrimaryButton from '@/packages/ui/src/Buttons/PrimaryButton.vue';
import SecondaryButton from '@/packages/ui/src/Buttons/SecondaryButton.vue';
import { formatDeadline, showsHours, type MonthRow } from './closingApi';
import { formatHours, formatMonth } from './format';
import { t, useWorkPlanningProps } from './labels';

// One month of "My assignments" with its deadline and its single action (UI-SPEC Surface 1a,
// UI-D30): open closes, closed reopens, review moves hours. The state comes from the server; the
// line only picks copy and button for it. Missing hours show on ended months only (UI-D32).
const props = defineProps<{
    /** Null for a current month no lock applies to: month name and progress only, no action. */
    row: MonthRow | null;
    /** `YYYY-MM-01`, read when there is no row. */
    month?: string;
    current?: boolean;
    /** False for Owner and Admin: the closed wording says they can still change the time. */
    locksApply: boolean;
    /** This line's action is in flight. */
    loading?: boolean;
    /** Another month's action is in flight. */
    disabled?: boolean;
    /** The working-days text of the current month, omitted without a working week. */
    progress?: string | null;
    /** Offers "Move hours" on a month in review. */
    movable?: boolean;
    numberFormat?: string | null;
}>();

const emit = defineEmits<{
    close: [month: string];
    reopen: [month: string];
    move: [month: string];
}>();

const workPlanning = useWorkPlanningProps();

function label(path: string, params?: Record<string, string | number>): string {
    return t(workPlanning.value.labels ?? null, `my_assignments.month.${path}`, params);
}

const monthValue = computed(() => props.row?.month ?? props.month ?? '');
const monthName = computed(() => (monthValue.value ? formatMonth(monthValue.value) : ''));
const state = computed(() => props.row?.state ?? null);

const sentence = computed(() => {
    const row = props.row;
    if (row === null) return null;
    const closes = { date: formatDeadline(row.closes_on) };
    if (row.state === 'open') {
        return label(props.current ? 'open_current' : 'open_ended', closes);
    }
    if (row.state === 'closed') {
        if (!props.locksApply) return label('closed_exempt');
        return label(props.current ? 'closed_current' : 'closed', closes);
    }
    if (row.state === 'review') {
        const date = { date: formatDeadline(row.review_ends_on) };
        return label(props.locksApply ? 'review' : 'review_exempt', date);
    }
    return null;
});

const icon = computed<Component | null>(() => {
    if (state.value === 'closed' || state.value === 'review') return Lock;
    return state.value === 'open' && !props.current ? CalendarClock : null;
});

const missing = computed(() => {
    const seconds = props.row?.missing_seconds ?? null;
    if (props.current || seconds === null || !showsHours(seconds)) return null;
    return label('missing', { h: formatHours(seconds, props.numberFormat) });
});

type Action = 'close' | 'close_early' | 'reopen' | 'move';

const action = computed<Action | null>(() => {
    if (state.value === 'open') return props.current ? 'close_early' : 'close';
    if (state.value === 'closed') return 'reopen';
    return state.value === 'review' && props.movable ? 'move' : null;
});

const actionName = computed(() =>
    action.value === null ? '' : label(`${action.value}_aria`, { month: monthName.value })
);

function act() {
    if (action.value === 'reopen') emit('reopen', monthValue.value);
    else if (action.value === 'move') emit('move', monthValue.value);
    else if (action.value !== null) emit('close', monthValue.value);
}
</script>

<template>
    <div
        class="px-4 py-3 flex flex-wrap sm:flex-nowrap items-center justify-between gap-2 border-b border-card-background-separator text-sm"
        :data-month="monthValue"
        :data-state="state ?? 'none'"
        data-testid="profitability-my-month">
        <div class="flex items-start gap-2 min-w-0">
            <component
                :is="icon"
                v-if="icon"
                class="size-4 shrink-0 text-text-tertiary"
                aria-hidden="true" />
            <div class="min-w-0 space-y-1 text-text-secondary">
                <p data-testid="profitability-my-month-text">
                    <span class="font-semibold text-text-primary">{{ monthName }}</span>
                    <template v-if="current">
                        <span v-if="progress">{{ ` · ${progress}` }}</span>
                    </template>
                    <span v-else-if="sentence">{{ ` ${sentence}` }}</span>
                </p>
                <p v-if="current && sentence" data-testid="profitability-my-month-state">
                    {{ sentence }}
                </p>
                <p
                    v-if="missing"
                    class="flex items-center gap-1 text-xs tabular-nums"
                    :class="
                        state === 'open' ? 'font-semibold text-amber-800 dark:text-amber-400' : ''
                    "
                    data-testid="profitability-my-month-missing">
                    <TriangleAlert
                        v-if="state === 'open'"
                        class="size-4 shrink-0"
                        aria-hidden="true" />
                    <span>{{ missing }}</span>
                </p>
            </div>
        </div>
        <PrimaryButton
            v-if="action === 'close'"
            type="button"
            class="shrink-0 disabled:opacity-25"
            :loading="loading"
            :disabled="disabled || loading"
            :aria-label="actionName"
            @click="act">
            {{ label('close') }}
        </PrimaryButton>
        <SecondaryButton
            v-else-if="action !== null"
            :key="action"
            class="shrink-0"
            :loading="loading"
            :disabled="disabled || loading"
            :aria-label="actionName"
            @click="act">
            {{ label(action) }}
        </SecondaryButton>
    </div>
</template>
