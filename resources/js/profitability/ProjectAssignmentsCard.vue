<script setup lang="ts">
import { computed, ref } from 'vue';
import {
    ChevronLeft,
    ChevronRight,
    CircleCheck,
    Info,
    Pencil,
    TriangleAlert,
    Users,
} from '@lucide/vue';
import MainContainer from '@/packages/ui/src/MainContainer.vue';
import CardTitle from '@/packages/ui/src/CardTitle.vue';
import LoadingSpinner from '@/packages/ui/src/LoadingSpinner.vue';
import Button from '@/packages/ui/src/Buttons/Button.vue';
import PrimaryButton from '@/packages/ui/src/Buttons/PrimaryButton.vue';
import SecondaryButton from '@/packages/ui/src/Buttons/SecondaryButton.vue';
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
import { formatHours, formatHoursNumber, formatMonth } from './format';
import { readQueryParam, replaceQueryParam, t, useProfitabilityProps } from './labels';
import { isCurrentMonth, monthKey, shiftWindow, WINDOW_SIZE, windowLabel } from './monthWindow';
import { isNotFound, useProjectAssignmentsQuery, type AssignmentPerson } from './assignmentsApi';

// Team assignments card on the project page (PEOP-01, PEOP-02, UI-SPEC "Surface 1"). It exists only
// when the server shares `project.assignments_url` (project managers of the project, Owner, Admin,
// D-03) and the endpoint answers; a 404 renders nothing. Hours only: no money is ever shown. "This
// month" and "past" come from the server's `meta.current_month`, never from the browser clock.
const props = defineProps<{
    projectId: string;
}>();

const profitability = useProfitabilityProps();
const assignmentsUrl = computed(() => profitability.value.project?.assignments_url ?? null);
const labels = computed(() => profitability.value.labels ?? null);

function label(path: string, params?: Record<string, string | number>): string {
    return t(labels.value, path, params);
}

const { organization } = useOrganizationQuery(getCurrentOrganizationId() ?? '');
const numberFormat = computed(() => organization.value?.number_format ?? null);

function hours(seconds: number): string {
    return formatHours(Math.abs(seconds), numberFormat.value);
}

// Window start in the URL (`?assign_from=YYYY-MM`, UI-D19); null = the server's current month.
const QUERY_KEY = 'assign_from';
const requestedFrom = readQueryParam(QUERY_KEY);
const from = ref<string | null>(
    requestedFrom !== null && /^\d{4}-\d{2}$/.test(requestedFrom) ? requestedFrom : null
);

const { data, isPending, isError, isFetching, error, refetch } = useProjectAssignmentsQuery(
    assignmentsUrl,
    () => props.projectId,
    from
);

const visible = computed(
    () => assignmentsUrl.value !== null && !(isError.value && isNotFound(error.value))
);

const payload = computed(() => data.value ?? null);
const meta = computed(() => payload.value?.meta ?? null);
const months = computed(() => meta.value?.months ?? []);
const currentMonth = computed(() => meta.value?.current_month ?? '');
const canEdit = computed(() => payload.value?.data.can_edit === true);
const people = computed<AssignmentPerson[]>(() => payload.value?.data.people ?? []);
const isEmpty = computed(() => people.value.length === 0);
const refetching = computed(() => isFetching.value && !isPending.value);

const windowText = computed(() => windowLabel(months.value));
const atCurrentWindow = computed(
    () => meta.value === null || monthKey(meta.value.from) === monthKey(currentMonth.value)
);

function moveWindow(delta: number) {
    const start = meta.value?.from ?? from.value;
    if (!start) return;
    const next = shiftWindow(start, delta);
    from.value = next;
    replaceQueryParam(QUERY_KEY, next);
}

function goToCurrentWindow() {
    if (!currentMonth.value) return;
    from.value = monthKey(currentMonth.value);
    replaceQueryParam(QUERY_KEY, null);
}

function secondsOf(person: AssignmentPerson, month: string): number {
    return person.months[month] ?? 0;
}

function rowTotal(person: AssignmentPerson): number {
    return months.value.reduce((sum, month) => sum + secondsOf(person, month), 0);
}

const assignedByMonth = computed<Record<string, number>>(() => {
    const totals: Record<string, number> = {};
    for (const month of months.value) {
        totals[month] = people.value.reduce((sum, person) => sum + secondsOf(person, month), 0);
    }
    return totals;
});

const assignedTotal = computed(() =>
    months.value.reduce((sum, month) => sum + (assignedByMonth.value[month] ?? 0), 0)
);

function plannedOf(month: string): number | null {
    return payload.value?.data.planned[month] ?? null;
}

function plannedText(month: string): string {
    const planned = plannedOf(month);
    return planned === null ? EMPTY : hours(planned);
}

const plannedTotal = computed<number | null>(() => {
    const values = months.value.map(plannedOf).filter((value): value is number => value !== null);
    return values.length === 0 ? null : values.reduce((sum, value) => sum + value, 0);
});

type CheckStatus = 'match' | 'under' | 'over' | 'no_plan';

// Plan check per month (D-02): a difference is a warning and never blocks saving.
function localPlanCheck(
    assigned: number,
    planned: number | null
): { status: CheckStatus; seconds: number } {
    if (planned === null) return { status: 'no_plan', seconds: 0 };
    if (assigned === planned) return { status: 'match', seconds: 0 };
    return assigned < planned
        ? { status: 'under', seconds: planned - assigned }
        : { status: 'over', seconds: assigned - planned };
}

const CHECK_STYLE: Record<CheckStatus, { icon: typeof Info; tone: string }> = {
    match: { icon: CircleCheck, tone: 'text-green-800 dark:text-green-400' },
    under: { icon: TriangleAlert, tone: 'text-amber-800 dark:text-amber-400' },
    over: { icon: TriangleAlert, tone: 'text-amber-800 dark:text-amber-400' },
    no_plan: { icon: Info, tone: 'text-text-secondary' },
};

const checks = computed(() =>
    months.value.map((month) => {
        const check = localPlanCheck(assignedByMonth.value[month] ?? 0, plannedOf(month));
        const n = formatHoursNumber(check.seconds, numberFormat.value);
        return {
            month,
            status: check.status,
            text: label(`assignments.check.${check.status}`, { n }),
            ...CHECK_STYLE[check.status],
        };
    })
);

const EMPTY = '—';

const gridTemplate = computed(() => ({
    gridTemplateColumns: `minmax(200px, 2fr) repeat(${months.value.length || WINDOW_SIZE}, minmax(112px, 1fr)) minmax(88px, auto)`,
}));

const CELL = 'px-4 py-3 border-b border-row-separator min-w-0';
const NUMBER_CELL = `${CELL} text-right tabular-nums text-base text-text-primary`;
const HEADER = 'px-4 py-1.5 text-left text-sm text-text-tertiary';
const HEADER_NUMBER = `${HEADER} text-right`;
const FOOT_LABEL = `${CELL} sticky left-0 z-10 bg-card-background text-sm text-text-secondary`;
</script>

<template>
    <MainContainer v-if="visible" class="pt-6" data-testid="profitability-assignments-card">
        <CardTitle :title="label('assignments.title')" :icon="Users">
            <template #actions>
                <div class="flex flex-wrap items-center justify-end gap-2">
                    <div
                        v-if="meta"
                        class="flex items-center gap-2"
                        data-testid="profitability-assignments-nav">
                        <TooltipProvider :delay-duration="300">
                            <Tooltip>
                                <TooltipTrigger as-child>
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        size="icon"
                                        class="h-8 w-8"
                                        :aria-label="label('common.previous_months')"
                                        data-testid="profitability-assignments-previous"
                                        @click="moveWindow(-WINDOW_SIZE)">
                                        <ChevronLeft aria-hidden="true" />
                                    </Button>
                                </TooltipTrigger>
                                <TooltipContent>
                                    <p>{{ label('common.previous_months') }}</p>
                                </TooltipContent>
                            </Tooltip>
                        </TooltipProvider>
                        <span
                            class="text-sm text-text-primary tabular-nums whitespace-nowrap"
                            data-testid="profitability-assignments-window">
                            {{ windowText }}
                        </span>
                        <LoadingSpinner
                            v-if="refetching"
                            class="h-4 w-4 m-0"
                            data-testid="profitability-assignments-refetching" />
                        <TooltipProvider :delay-duration="300">
                            <Tooltip>
                                <TooltipTrigger as-child>
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        size="icon"
                                        class="h-8 w-8"
                                        :aria-label="label('common.next_months')"
                                        data-testid="profitability-assignments-next"
                                        @click="moveWindow(WINDOW_SIZE)">
                                        <ChevronRight aria-hidden="true" />
                                    </Button>
                                </TooltipTrigger>
                                <TooltipContent>
                                    <p>{{ label('common.next_months') }}</p>
                                </TooltipContent>
                            </Tooltip>
                        </TooltipProvider>
                        <Button
                            v-if="!atCurrentWindow"
                            type="button"
                            variant="ghost"
                            size="sm"
                            data-testid="profitability-assignments-this-month"
                            @click="goToCurrentWindow">
                            {{ label('common.this_month') }}
                        </Button>
                    </div>
                    <SecondaryButton
                        v-if="canEdit"
                        :icon="Pencil"
                        data-testid="profitability-assignments-edit">
                        {{ label('assignments.edit') }}
                    </SecondaryButton>
                </div>
            </template>
        </CardTitle>
        <Card>
            <div
                v-if="isPending"
                class="min-h-[160px] flex items-center justify-center py-12"
                data-testid="profitability-assignments-loading"
                aria-busy="true">
                <LoadingSpinner />
            </div>
            <div
                v-else-if="isError || !payload"
                class="p-4 sm:p-6 flex flex-wrap items-center gap-3 text-sm text-text-secondary"
                data-testid="profitability-assignments-error">
                <span>{{ label('common.load_error') }}</span>
                <Button
                    type="button"
                    variant="ghost"
                    size="sm"
                    data-testid="profitability-assignments-retry"
                    @click="refetch()">
                    {{ label('common.try_again') }}
                </Button>
            </div>
            <div
                v-else-if="isEmpty"
                class="py-12 px-4 flex flex-col items-center text-center gap-1"
                data-testid="profitability-assignments-empty">
                <p class="text-base font-semibold text-text-primary">
                    {{ label('assignments.empty_title') }}
                </p>
                <p class="text-sm text-text-secondary max-w-md">
                    {{ label('assignments.empty_body') }}
                </p>
                <PrimaryButton
                    v-if="canEdit"
                    type="button"
                    class="mt-4"
                    data-testid="profitability-assignments-assign-people">
                    {{ label('assignments.assign_people') }}
                </PrimaryButton>
            </div>
            <div v-else class="p-4 sm:p-6 space-y-4">
                <div class="overflow-x-auto">
                    <div
                        role="table"
                        :aria-label="label('assignments.title')"
                        class="grid min-w-full w-max lg:w-full"
                        :style="gridTemplate"
                        data-testid="profitability-assignments-table">
                        <div
                            class="contents [&>*]:border-row-separator [&>*]:border-b [&>*]:bg-row-heading-background">
                            <div role="columnheader" :class="[HEADER, 'sticky left-0 z-10']">
                                {{ label('assignments.columns.person') }}
                            </div>
                            <div
                                v-for="month in months"
                                :key="month"
                                role="columnheader"
                                :class="[
                                    HEADER_NUMBER,
                                    isCurrentMonth(month, currentMonth)
                                        ? 'font-semibold text-text-primary'
                                        : '',
                                ]"
                                data-testid="profitability-assignments-month">
                                <span class="block">{{ formatMonth(month) }}</span
                                >{{ ' ' }}
                                <span
                                    v-if="isCurrentMonth(month, currentMonth)"
                                    class="block text-xs font-normal text-text-secondary">
                                    {{ label('common.this_month_suffix') }}
                                </span>
                            </div>
                            <div role="columnheader" :class="HEADER_NUMBER">
                                {{ label('assignments.columns.total') }}
                            </div>
                        </div>

                        <div
                            v-for="person in people"
                            :key="person.member_id"
                            role="row"
                            class="contents"
                            data-testid="profitability-assignments-row"
                            :data-member-id="person.member_id">
                            <div
                                role="cell"
                                :class="[
                                    CELL,
                                    'sticky left-0 z-10 bg-card-background flex items-center gap-2',
                                ]">
                                <span
                                    class="truncate text-base text-text-primary"
                                    :title="person.name">
                                    {{ person.name }}
                                </span>
                                <Badge
                                    v-if="person.is_placeholder"
                                    class="shrink-0"
                                    data-testid="profitability-assignments-former">
                                    {{ label('common.former_member') }}
                                </Badge>
                            </div>
                            <div
                                v-for="month in months"
                                :key="month"
                                role="cell"
                                :class="NUMBER_CELL"
                                data-testid="profitability-assignments-value">
                                {{
                                    secondsOf(person, month) > 0
                                        ? hours(secondsOf(person, month))
                                        : EMPTY
                                }}
                            </div>
                            <div role="cell" :class="[NUMBER_CELL, 'font-semibold']">
                                {{ hours(rowTotal(person)) }}
                            </div>
                        </div>

                        <div
                            role="row"
                            class="contents"
                            data-testid="profitability-assignments-assigned">
                            <div role="rowheader" :class="FOOT_LABEL">
                                {{ label('assignments.rows.assigned') }}
                            </div>
                            <div
                                v-for="month in months"
                                :key="month"
                                role="cell"
                                :class="NUMBER_CELL">
                                {{ hours(assignedByMonth[month] ?? 0) }}
                            </div>
                            <div role="cell" :class="[NUMBER_CELL, 'font-semibold']">
                                {{ hours(assignedTotal) }}
                            </div>
                        </div>
                        <div
                            role="row"
                            class="contents"
                            data-testid="profitability-assignments-planned">
                            <div role="rowheader" :class="FOOT_LABEL">
                                {{ label('assignments.rows.planned') }}
                            </div>
                            <div
                                v-for="month in months"
                                :key="month"
                                role="cell"
                                :class="NUMBER_CELL">
                                {{ plannedText(month) }}
                            </div>
                            <div role="cell" :class="[NUMBER_CELL, 'font-semibold']">
                                {{ plannedTotal === null ? EMPTY : hours(plannedTotal) }}
                            </div>
                        </div>
                        <div
                            role="row"
                            class="contents"
                            data-testid="profitability-assignments-plan-check">
                            <div role="rowheader" :class="FOOT_LABEL">
                                {{ label('assignments.rows.plan_check') }}
                            </div>
                            <div
                                v-for="check in checks"
                                :key="check.month"
                                role="cell"
                                :class="[CELL, 'flex items-start justify-end']">
                                <span
                                    class="inline-flex items-start gap-1 text-xs text-right"
                                    :class="check.tone"
                                    :data-status="check.status"
                                    data-testid="profitability-assignments-check">
                                    <component
                                        :is="check.icon"
                                        class="size-3.5 shrink-0 mt-px"
                                        aria-hidden="true" />
                                    <span class="tabular-nums">{{ check.text }}</span>
                                </span>
                            </div>
                            <div role="cell" :class="CELL"></div>
                        </div>
                    </div>
                </div>
                <p
                    class="text-xs text-text-secondary"
                    data-testid="profitability-assignments-caption">
                    {{ label('assignments.plan_caption') }}
                </p>
            </div>
        </Card>
    </MainContainer>
</template>
