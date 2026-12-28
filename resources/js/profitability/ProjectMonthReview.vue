<script setup lang="ts">
import { computed, ref, type Component } from 'vue';
import {
    CalendarClock,
    ChevronLeft,
    ChevronRight,
    CircleDashed,
    ClipboardCheck,
    Info,
    Lock,
    TriangleAlert,
} from '@lucide/vue';
import CardTitle from '@/packages/ui/src/CardTitle.vue';
import LoadingSpinner from '@/packages/ui/src/LoadingSpinner.vue';
import Button from '@/packages/ui/src/Buttons/Button.vue';
import { Badge } from '@/packages/ui/src';
import {
    Tooltip,
    TooltipContent,
    TooltipProvider,
    TooltipTrigger,
} from '@/packages/ui/src/tooltip';
import Card from '@/Components/Common/Card.vue';
import { useOrganizationQuery } from '@/utils/useOrganizationQuery';
import { getCurrentOrganizationId } from '@/utils/useUser';
import { formatDeadline } from './closingApi';
import { deviationOf, paceOf } from './closingMath';
import { formatHours, formatHoursNumber, formatMonth } from './format';
import { readQueryParam, replaceQueryParam, t, useProfitabilityProps } from './labels';
import { monthKey, shiftWindow } from './monthWindow';
import {
    isNotFound,
    useMonthReviewQuery,
    type ReviewMove,
    type ReviewPerson,
} from './monthReviewApi';

// "Month review" on the project page (WORK-05, UI-SPEC "Surface 3"), rendered under the assignments
// card: per person what was assigned and what was logged, how firm the month is, and which hours moved
// to or from the project after the close. It exists only
// when the server shares `project.month_review_url` (project managers of the project, Owner, Admin)
// and the endpoint answers; a 404 renders nothing. Read only: there is nothing here to change or
// question hours, the manager asks the person (P-04, D-05). The default month, the state, every date
// and the working time behind the pace come from the server. Hours only, never money.
const props = defineProps<{
    projectId: string;
}>();

const profitability = useProfitabilityProps();
const reviewUrl = computed(() => profitability.value.project?.month_review_url ?? null);
const labels = computed(() => profitability.value.labels ?? null);

function label(path: string, params?: Record<string, string | number>): string {
    return t(labels.value, path, params);
}

const { organization } = useOrganizationQuery(getCurrentOrganizationId() ?? '');
const numberFormat = computed(() => organization.value?.number_format ?? null);

function hours(seconds: number): string {
    return formatHours(seconds, numberFormat.value);
}

// The shown month in the URL (`?review_month=YYYY-MM`); null = the server's default month (UI-D35).
const QUERY_KEY = 'review_month';
const requested = readQueryParam(QUERY_KEY);
const month = ref<string | null>(
    requested !== null && /^\d{4}-\d{2}$/.test(requested) ? requested : null
);

const { data, isPending, isError, isFetching, error, refetch } = useMonthReviewQuery(
    reviewUrl,
    () => props.projectId,
    month
);

const visible = computed(
    () => reviewUrl.value !== null && !(isError.value && isNotFound(error.value))
);

const payload = computed(() => data.value ?? null);
const review = computed(() => payload.value?.data ?? null);
const meta = computed(() => payload.value?.meta ?? null);
const refetching = computed(() => isFetching.value && !isPending.value);

const isCurrent = computed(
    () => review.value !== null && review.value.month === meta.value?.current_month
);
// Future months are plan only and live in the assignments grid above.
const atCurrentMonth = computed(
    () =>
        review.value === null ||
        meta.value === null ||
        monthKey(review.value.month) >= monthKey(meta.value.current_month)
);

function showMonth(next: string) {
    month.value = next;
    replaceQueryParam(QUERY_KEY, next);
}

function step(delta: number) {
    if (review.value) showMonth(shiftWindow(monthKey(review.value.month), delta));
}

function goToCurrentMonth() {
    if (meta.value) showMonth(monthKey(meta.value.current_month));
}

// ---- State line --------------------------------------------------------------------------------

interface StateLine {
    state: string;
    icon: Component;
    text: string;
}

function deadline(date: string | null | undefined): { date: string } {
    return { date: date ? formatDeadline(date) : '' };
}

const stateLine = computed<StateLine>(() => {
    const current = review.value;
    switch (current?.state) {
        case 'open':
            return {
                state: 'provisional',
                icon: CircleDashed,
                text: label('assignments.review.state.provisional', deadline(current.closes_on)),
            };
        case 'review':
            return {
                state: 'review',
                icon: CalendarClock,
                text: label('assignments.review.state.review', deadline(current.review_ends_on)),
            };
        case 'final':
            return {
                state: 'final',
                icon: Lock,
                text: label('assignments.review.state.final', deadline(current.final_from)),
            };
        default:
            return { state: 'none', icon: Info, text: label('assignments.review.state.none') };
    }
});

// ---- Table -------------------------------------------------------------------------------------

interface Comparison {
    /** Logged above the assignment: the only coloured words of the table (nothing is blocked). */
    over: boolean;
    text: string;
}

const EMPTY = '—';

function figure(key: string, seconds: number): string {
    return label(`assignments.review.${key}`, {
        n: formatHoursNumber(seconds, numberFormat.value),
    });
}

function deviationText(assigned: number, logged: number): Comparison {
    const deviation = deviationOf(assigned, logged);
    return { over: deviation.kind === 'over', text: figure(deviation.kind, deviation.seconds) };
}

// The running month is compared with the working time the person has had so far.
function paceText(person: ReviewPerson): Comparison {
    const assigned = person.assigned_seconds ?? 0;
    if (deviationOf(assigned, person.logged_seconds).kind === 'over') {
        return deviationText(assigned, person.logged_seconds);
    }
    const pace = paceOf({
        assigned,
        // Above by less than the hours format shows: not over
        logged: Math.min(person.logged_seconds, assigned),
        elapsed: person.elapsed_seconds,
        available: person.available_seconds,
    });
    return {
        over: false,
        text: pace === null ? EMPTY : figure(`pace_${pace.kind}`, pace.seconds),
    };
}

const rows = computed(() =>
    (review.value?.people ?? []).map((person) => ({
        person,
        assigned: person.assigned_seconds === null ? EMPTY : hours(person.assigned_seconds),
        logged: hours(person.logged_seconds),
        comparison: isCurrent.value
            ? paceText(person)
            : deviationText(person.assigned_seconds ?? 0, person.logged_seconds),
        closed: person.closed && review.value?.state === 'open',
    }))
);

const total = computed(() => {
    const people = review.value?.people ?? [];
    const assigned = people.reduce((sum, person) => sum + (person.assigned_seconds ?? 0), 0);
    const logged = people.reduce((sum, person) => sum + person.logged_seconds, 0);
    return {
        assigned: hours(assigned),
        logged: hours(logged),
        // Paces do not add up: the running month has no comparison in its total.
        comparison: isCurrent.value ? null : deviationText(assigned, logged),
    };
});

// ---- Moved after the close ---------------------------------------------------------------------

// A project the viewer may not see arrives without name and with `hidden` (O-03).
function moveText(move: ReviewMove): string {
    const params = { h: hours(move.seconds) };
    if (move.hidden) return label(`assignments.review.moves.${move.direction}_other`, params);
    if (move.project_name === null) {
        return label(`assignments.review.moves.${move.direction}_none`, params);
    }
    return label(`assignments.review.moves.${move.direction === 'in' ? 'in_from' : 'out_to'}`, {
        ...params,
        project: move.project_name,
    });
}

const moves = computed(() =>
    (review.value?.moves ?? []).map((move) => ({
        name: move.name,
        text: moveText(move),
        date: formatDeadline(move.date),
    }))
);

const OVER_TONE = 'text-amber-800 dark:text-amber-400';
const CELL = 'px-4 py-3 border-b border-row-separator min-w-0';
const NUMBER_CELL = `${CELL} text-right tabular-nums text-base text-text-primary`;
const COMPARISON_CELL = `${CELL} flex items-center justify-end text-right text-xs tabular-nums`;
const HEADER = 'px-4 py-1.5 text-left text-sm text-text-tertiary';
const HEADER_NUMBER = `${HEADER} text-right`;
</script>

<template>
    <div v-if="visible" class="mt-6" data-testid="profitability-month-review">
        <CardTitle :title="label('assignments.review.title')" :icon="ClipboardCheck">
            <template #actions>
                <div
                    v-if="review"
                    class="flex items-center gap-2"
                    data-testid="profitability-month-review-nav">
                    <TooltipProvider :delay-duration="300">
                        <Tooltip>
                            <TooltipTrigger as-child>
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="icon"
                                    class="h-8 w-8"
                                    :aria-label="label('assignments.review.previous_month')"
                                    data-testid="profitability-month-review-previous"
                                    @click="step(-1)">
                                    <ChevronLeft aria-hidden="true" />
                                </Button>
                            </TooltipTrigger>
                            <TooltipContent>
                                <p>{{ label('assignments.review.previous_month') }}</p>
                            </TooltipContent>
                        </Tooltip>
                    </TooltipProvider>
                    <span
                        class="text-sm text-text-primary tabular-nums whitespace-nowrap"
                        data-testid="profitability-month-review-month">
                        {{ formatMonth(review.month) }}
                    </span>
                    <LoadingSpinner
                        v-if="refetching"
                        class="h-4 w-4 m-0"
                        data-testid="profitability-month-review-refetching" />
                    <TooltipProvider :delay-duration="300">
                        <Tooltip>
                            <TooltipTrigger as-child>
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="icon"
                                    class="h-8 w-8"
                                    :disabled="atCurrentMonth"
                                    :aria-label="label('assignments.review.next_month')"
                                    data-testid="profitability-month-review-next"
                                    @click="step(1)">
                                    <ChevronRight aria-hidden="true" />
                                </Button>
                            </TooltipTrigger>
                            <TooltipContent>
                                <p>{{ label('assignments.review.next_month') }}</p>
                            </TooltipContent>
                        </Tooltip>
                    </TooltipProvider>
                    <Button
                        v-if="!isCurrent"
                        type="button"
                        variant="ghost"
                        size="sm"
                        data-testid="profitability-month-review-this-month"
                        @click="goToCurrentMonth">
                        {{ label('common.this_month') }}
                    </Button>
                </div>
            </template>
        </CardTitle>
        <Card>
            <div
                v-if="isPending"
                class="min-h-[160px] flex items-center justify-center py-12"
                data-testid="profitability-month-review-loading"
                aria-busy="true">
                <LoadingSpinner />
            </div>
            <div
                v-else-if="isError || !review"
                class="p-4 sm:p-6 flex flex-wrap items-center gap-3 text-sm text-text-secondary"
                data-testid="profitability-month-review-error">
                <span>{{ label('common.load_error') }}</span>
                <Button
                    type="button"
                    variant="ghost"
                    size="sm"
                    data-testid="profitability-month-review-retry"
                    @click="refetch()">
                    {{ label('common.try_again') }}
                </Button>
            </div>
            <div
                v-else
                class="min-h-[160px] p-4 sm:p-6 space-y-4"
                :aria-busy="refetching"
                data-testid="profitability-month-review-content">
                <p
                    class="flex items-start gap-2 text-sm text-text-secondary"
                    :data-state="stateLine.state"
                    data-testid="profitability-month-review-state">
                    <component
                        :is="stateLine.icon"
                        class="size-4 shrink-0 mt-px"
                        aria-hidden="true" />
                    <span>{{ stateLine.text }}</span>
                </p>
                <p
                    v-if="rows.length === 0"
                    class="py-12 text-center text-sm text-text-secondary"
                    data-testid="profitability-month-review-empty">
                    {{
                        label('assignments.review.empty', {
                            month: formatMonth(review.month),
                        })
                    }}
                </p>
                <div v-else class="overflow-x-auto">
                    <div
                        role="table"
                        :aria-label="label('assignments.review.title')"
                        class="grid min-w-full w-max lg:w-full grid-cols-[minmax(200px,2fr)_repeat(3,minmax(112px,1fr))]"
                        data-testid="profitability-month-review-table">
                        <div
                            role="row"
                            class="contents [&>*]:border-row-separator [&>*]:border-b [&>*]:bg-row-heading-background">
                            <div role="columnheader" :class="[HEADER, 'sticky left-0 z-10']">
                                {{ label('assignments.columns.person') }}
                            </div>
                            <div role="columnheader" :class="HEADER_NUMBER">
                                {{ label('assignments.rows.assigned') }}
                            </div>
                            <div role="columnheader" :class="HEADER_NUMBER">
                                {{ label('assignments.review.columns.logged') }}
                            </div>
                            <div
                                role="columnheader"
                                :class="HEADER_NUMBER"
                                data-testid="profitability-month-review-comparison-header">
                                {{
                                    label(
                                        isCurrent
                                            ? 'assignments.review.columns.pace'
                                            : 'assignments.review.columns.deviation'
                                    )
                                }}
                            </div>
                        </div>

                        <div
                            v-for="row in rows"
                            :key="row.person.member_id"
                            role="row"
                            class="contents"
                            :data-member-id="row.person.member_id"
                            data-testid="profitability-month-review-row">
                            <div
                                role="cell"
                                :class="[
                                    CELL,
                                    'sticky left-0 z-10 bg-card-background flex items-center gap-2',
                                ]">
                                <span
                                    class="truncate text-base text-text-primary"
                                    :title="row.person.name">
                                    {{ row.person.name }}
                                </span>
                                <Badge
                                    v-if="row.closed"
                                    class="shrink-0"
                                    data-testid="profitability-month-review-closed">
                                    {{ label('assignments.review.closed_badge') }}
                                </Badge>
                                <Badge
                                    v-if="row.person.is_placeholder"
                                    class="shrink-0"
                                    data-testid="profitability-month-review-former">
                                    {{ label('common.former_member') }}
                                </Badge>
                            </div>
                            <div role="cell" :class="NUMBER_CELL">{{ row.assigned }}</div>
                            <div role="cell" :class="NUMBER_CELL">{{ row.logged }}</div>
                            <div role="cell" :class="COMPARISON_CELL">
                                <span
                                    class="inline-flex items-center gap-1"
                                    :class="
                                        row.comparison.over
                                            ? [OVER_TONE, 'font-semibold']
                                            : 'text-text-secondary'
                                    "
                                    :data-over="row.comparison.over">
                                    <TriangleAlert
                                        v-if="row.comparison.over"
                                        class="size-3.5 shrink-0"
                                        aria-hidden="true" />
                                    {{ row.comparison.text }}
                                </span>
                            </div>
                        </div>

                        <div
                            role="row"
                            class="contents"
                            data-testid="profitability-month-review-total">
                            <div
                                role="rowheader"
                                :class="[
                                    CELL,
                                    'sticky left-0 z-10 bg-card-background text-sm text-text-secondary',
                                ]">
                                {{ label('assignments.columns.total') }}
                            </div>
                            <div role="cell" :class="[NUMBER_CELL, 'font-semibold']">
                                {{ total.assigned }}
                            </div>
                            <div role="cell" :class="[NUMBER_CELL, 'font-semibold']">
                                {{ total.logged }}
                            </div>
                            <div role="cell" :class="COMPARISON_CELL">
                                <span
                                    v-if="total.comparison"
                                    class="inline-flex items-center gap-1"
                                    :class="
                                        total.comparison.over
                                            ? [OVER_TONE, 'font-semibold']
                                            : 'text-text-secondary'
                                    "
                                    :data-over="total.comparison.over">
                                    <TriangleAlert
                                        v-if="total.comparison.over"
                                        class="size-3.5 shrink-0"
                                        aria-hidden="true" />
                                    {{ total.comparison.text }}
                                </span>
                            </div>
                        </div>
                    </div>
                </div>
                <div
                    v-if="moves.length > 0"
                    class="space-y-2 border-t border-card-background-separator pt-4"
                    data-testid="profitability-month-review-moves">
                    <h3 class="text-sm font-semibold text-text-primary">
                        {{ label('assignments.review.moves_title') }}
                    </h3>
                    <ul class="space-y-1">
                        <li
                            v-for="(move, index) in moves"
                            :key="index"
                            class="flex flex-wrap items-baseline gap-x-3 text-sm"
                            data-testid="profitability-month-review-move">
                            <span class="max-w-full truncate text-text-primary" :title="move.name">
                                {{ move.name }}
                            </span>
                            <span
                                class="min-w-0 max-w-full truncate text-text-secondary tabular-nums"
                                :title="move.text">
                                {{ move.text }}
                            </span>
                            <span class="ml-auto text-xs text-text-secondary tabular-nums">
                                {{ move.date }}
                            </span>
                        </li>
                    </ul>
                </div>
            </div>
        </Card>
    </div>
</template>
