<script setup lang="ts">
import { computed, nextTick, ref } from 'vue';
import dayjs from 'dayjs';
import { CalendarClock, CalendarOff, TriangleAlert } from '@lucide/vue';
import MainContainer from '@/packages/ui/src/MainContainer.vue';
import LoadingSpinner from '@/packages/ui/src/LoadingSpinner.vue';
import Button from '@/packages/ui/src/Buttons/Button.vue';
import DashboardCard from '@/Components/Dashboard/DashboardCard.vue';
import { useOrganizationQuery } from '@/utils/useOrganizationQuery';
import { getCurrentOrganizationId } from '@/utils/useUser';
import AllocationMeter from './AllocationMeter.vue';
import DaysOffDialog from './DaysOffDialog.vue';
import { formatHours, formatHoursNumber } from './format';
import { t, useWorkPlanningProps } from './labels';
import {
    overSeconds,
    remainingSeconds,
    totals,
    useMyAssignmentsQuery,
    type MyAssignmentProject,
} from './myAssignmentsApi';
import { isNotFound } from './summaryApi';

// "My assignments" on the Dashboard (UI-SPEC Surface 5, D-10, UI-D24, PEOP-06): every member sees the
// projects they are assigned this month with assigned, logged and remaining hours. Hours only, never
// money; project names are plain text (the employee may not see the project page). The card owns its
// Dashboard row, so when it hides itself (workPlanning disabled, no URL, or a 404) no empty row is
// left. Copy comes from the workPlanning prop (employees have no profitability labels, UI-D23).
const workPlanning = useWorkPlanningProps();
const labels = computed(() => workPlanning.value.labels ?? null);

const { data, isPending, isError, error, refetch, url } = useMyAssignmentsQuery();

const visible = computed(() => url.value !== null && !(isError.value && isNotFound(error.value)));

const { organization } = useOrganizationQuery(getCurrentOrganizationId() ?? '');
const numberFormat = computed(() => organization.value?.number_format ?? null);

function label(path: string, params?: Record<string, string | number>): string {
    return t(labels.value, path, params);
}

function hours(seconds: number): string {
    return formatHours(seconds, numberFormat.value);
}

const assignments = computed(() => data.value ?? null);
const projects = computed(() => assignments.value?.projects ?? []);
const total = computed(() => totals(projects.value));

// The month is a calendar month from the server (`YYYY-MM-01`), read as a local date.
const monthLabel = computed(() =>
    assignments.value ? dayjs(assignments.value.month.slice(0, 10)).format('MMM YYYY') : ''
);

interface Row {
    project: MyAssignmentProject;
    assigned: string;
    logged: string;
    remaining: string;
    over: string | null;
    meterText: string;
}

const rows = computed<Row[]>(() =>
    projects.value.map((project) => {
        const over = overSeconds(project.assigned_seconds, project.logged_seconds);
        return {
            project,
            assigned: hours(project.assigned_seconds),
            logged: hours(project.logged_seconds),
            remaining: hours(remainingSeconds(project.assigned_seconds, project.logged_seconds)),
            over:
                over > 0
                    ? label('my_assignments.over', {
                          n: formatHoursNumber(over, numberFormat.value),
                      })
                    : null,
            meterText: label('my_assignments.meter_valuetext', {
                logged: hours(project.logged_seconds),
                assigned: hours(project.assigned_seconds),
            }),
        };
    })
);

// Below md each row stacks: the name on its own line, then the three values inline (the header row
// follows the same template, so each value keeps its column label above it).
const GRID =
    'grid grid-cols-3 gap-x-4 gap-y-1 items-start md:grid-cols-[minmax(0,1fr)_7rem_7rem_8rem]';
const NAME_CELL = 'col-span-3 md:col-span-1 min-w-0';

// "Manage days off" opens the member's own days off (self mode, D-06). The dialog mounts on first use
// only, so the Dashboard asks nothing about days off until then. Its saves invalidate
// ['profitability', orgId], which refetches this card and its days-off count. Closing it returns focus
// to the link.
const manageLink = ref<HTMLButtonElement | null>(null);
const daysOffMounted = ref(false);
const daysOffOpen = ref(false);

function openDaysOff() {
    daysOffMounted.value = true;
    daysOffOpen.value = true;
}

function closeDaysOff() {
    daysOffOpen.value = false;
    void nextTick(() => manageLink.value?.focus());
}
</script>

<template>
    <MainContainer
        v-if="visible"
        class="pt-3 sm:pt-5 pb-4 sm:pb-6 border-b border-default-background-separator"
        data-testid="profitability-my-assignments-card">
        <DashboardCard :title="label('my_assignments.title')" :icon="CalendarClock">
            <div
                v-if="isPending"
                class="flex justify-center items-center h-40"
                aria-busy="true"
                data-testid="profitability-my-assignments-loading">
                <LoadingSpinner />
            </div>
            <div
                v-else-if="!assignments"
                class="px-4 py-3 flex flex-wrap items-center gap-3 text-sm text-text-secondary"
                data-testid="profitability-my-assignments-error">
                <span>{{ label('my_assignments.error') }}</span>
                <Button type="button" variant="ghost" size="sm" @click="refetch()">
                    {{ label('my_assignments.try_again') }}
                </Button>
            </div>
            <template v-else>
                <p
                    class="px-4 pt-3 text-xs text-text-secondary"
                    data-testid="profitability-my-assignments-month">
                    {{ monthLabel }}
                </p>
                <div
                    v-if="projects.length === 0"
                    class="px-4 py-6 flex flex-col items-center text-center gap-1"
                    data-testid="profitability-my-assignments-empty">
                    <p class="text-base font-semibold text-text-primary">
                        {{ label('my_assignments.empty_title', { month: monthLabel }) }}
                    </p>
                    <p class="text-sm text-text-secondary">
                        {{ label('my_assignments.empty_body') }}
                    </p>
                </div>
                <div
                    v-else
                    role="table"
                    :aria-label="label('my_assignments.title')"
                    class="px-4 pt-2 pb-1"
                    data-testid="profitability-my-assignments-table">
                    <div role="rowgroup">
                        <div
                            role="row"
                            class="pb-2 text-xs text-text-tertiary border-b border-card-background-separator"
                            :class="GRID">
                            <span role="columnheader" :class="NAME_CELL">
                                {{ label('my_assignments.columns.project') }}
                            </span>
                            <span role="columnheader" class="text-right">
                                {{ label('my_assignments.columns.assigned') }}
                            </span>
                            <span role="columnheader" class="text-right">
                                {{ label('my_assignments.columns.logged') }}
                            </span>
                            <span role="columnheader" class="text-right">
                                {{ label('my_assignments.columns.remaining') }}
                            </span>
                        </div>
                    </div>
                    <div role="rowgroup">
                        <div
                            v-for="row in rows"
                            :key="row.project.project_id"
                            role="row"
                            class="py-3 border-b border-card-background-separator"
                            :class="GRID"
                            :data-over="row.over !== null ? 'true' : 'false'"
                            data-testid="profitability-my-assignments-row">
                            <span
                                role="cell"
                                class="flex items-center gap-2 text-base text-text-primary"
                                :class="NAME_CELL">
                                <span
                                    class="w-3 h-3 rounded-full shrink-0"
                                    :style="{
                                        backgroundColor: row.project.color ?? undefined,
                                        boxShadow: row.project.color
                                            ? `var(--tw-ring-inset) 0 0 0 calc(4px + var(--tw-ring-offset-width)) ${row.project.color}30`
                                            : undefined,
                                    }"
                                    aria-hidden="true"></span>
                                <span
                                    class="truncate"
                                    :title="row.project.name"
                                    data-testid="profitability-my-assignments-name">
                                    {{ row.project.name }}
                                </span>
                            </span>
                            <span
                                role="cell"
                                class="text-right text-base text-text-primary tabular-nums"
                                data-testid="profitability-my-assignments-assigned">
                                {{ row.assigned }}
                            </span>
                            <span
                                role="cell"
                                class="text-right text-base text-text-primary tabular-nums"
                                data-testid="profitability-my-assignments-logged">
                                {{ row.logged }}
                            </span>
                            <span role="cell" class="flex flex-col items-end gap-1.5">
                                <span
                                    v-if="row.over !== null"
                                    class="inline-flex items-center gap-1 text-base font-semibold text-amber-800 dark:text-amber-400 tabular-nums"
                                    data-testid="profitability-my-assignments-over">
                                    <TriangleAlert class="size-4 shrink-0" aria-hidden="true" />
                                    <span>{{ row.over }}</span>
                                </span>
                                <span
                                    v-else
                                    class="text-base font-semibold text-text-primary tabular-nums"
                                    data-testid="profitability-my-assignments-remaining">
                                    {{ row.remaining }}
                                </span>
                                <span class="block w-24">
                                    <AllocationMeter
                                        :value="row.project.logged_seconds"
                                        :capacity="row.project.assigned_seconds"
                                        :value-text="row.meterText"
                                        size="sm" />
                                </span>
                            </span>
                        </div>
                    </div>
                    <div role="rowgroup">
                        <div
                            role="row"
                            class="py-3 text-base font-semibold text-text-primary tabular-nums"
                            :class="GRID"
                            data-testid="profitability-my-assignments-total">
                            <span role="cell" :class="NAME_CELL">
                                {{ label('my_assignments.total') }}
                            </span>
                            <span role="cell" class="text-right">
                                {{ hours(total.assigned_seconds) }}
                            </span>
                            <span role="cell" class="text-right">
                                {{ hours(total.logged_seconds) }}
                            </span>
                            <span role="cell" class="text-right">
                                {{ hours(total.remaining_seconds) }}
                            </span>
                        </div>
                    </div>
                </div>
                <div
                    class="mx-4 py-3 border-t border-card-background-separator flex flex-wrap items-center justify-between gap-x-4 gap-y-2 text-sm"
                    data-testid="profitability-my-assignments-footer">
                    <span
                        class="text-text-secondary tabular-nums"
                        data-testid="profitability-my-assignments-days-off-count">
                        {{
                            label('my_assignments.days_off_count', {
                                n: assignments.days_off_count,
                            })
                        }}
                    </span>
                    <button
                        ref="manageLink"
                        type="button"
                        class="inline-flex items-center gap-1.5 rounded text-accent-500 dark:text-accent-400 hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                        data-testid="profitability-my-assignments-manage-days-off"
                        @click="openDaysOff">
                        <CalendarOff class="size-4 shrink-0" aria-hidden="true" />
                        <span>{{ label('my_assignments.manage_days_off') }}</span>
                    </button>
                </div>
            </template>
        </DashboardCard>
        <DaysOffDialog
            v-if="daysOffMounted"
            :show="daysOffOpen"
            mode="self"
            @close="closeDaysOff" />
    </MainContainer>
</template>
