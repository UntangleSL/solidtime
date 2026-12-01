<script setup lang="ts">
import { computed, ref } from 'vue';
import { ChevronLeft, ChevronRight, OctagonAlert } from '@lucide/vue';
import Card from '@/Components/Common/Card.vue';
import StatCard from '@/Components/Common/StatCard.vue';
import TableHeading from '@/Components/Common/TableHeading.vue';
import { Badge, Button } from '@/packages/ui/src';
import LoadingSpinner from '@/packages/ui/src/LoadingSpinner.vue';
import { useOrganizationQuery } from '@/utils/useOrganizationQuery';
import { getCurrentOrganizationId } from '@/utils/useUser';
import AllocationMeter from './AllocationMeter.vue';
import { formatHours, formatHoursNumber, formatMonth } from './format';
import {
    readQueryParam,
    replaceQueryParam,
    t,
    useProfitabilityProps,
    useViewToolbarTarget,
} from './labels';
import { isCurrentMonth, monthKey, shiftWindow, WINDOW_SIZE, windowLabel } from './monthWindow';
import {
    cellStatus,
    useOccupancyQuery,
    type CellStatus,
    type OccupancyMonth,
    type OccupancyRow,
} from './occupancyApi';

// The Occupancy tab of the Profitability page (PEOP-05, D-09, UI-SPEC Surface 2): for six months, each
// person's assigned of available hours, a meter, free or over hours and (current and past months)
// logged hours. Owner, Admin and every project manager: the page lists this tab only when the
// server's `views` carries `occupancy`, and the endpoint answers 404 to anybody else. Hours only, and
// never a per-project breakdown (UI-D18). Over capacity is red, always with icon and words (UI-D16).
const profitability = useProfitabilityProps();
const labels = computed(() => profitability.value.labels ?? null);

function label(path: string, params?: Record<string, string | number>): string {
    return t(labels.value, path, params);
}

const { organization } = useOrganizationQuery(getCurrentOrganizationId() ?? '');
const numberFormat = computed(() => organization.value?.number_format ?? null);

function hours(seconds: number): string {
    return formatHours(seconds, numberFormat.value);
}

function hoursNumber(seconds: number): string {
    return formatHoursNumber(seconds, numberFormat.value);
}

// Window start, kept in ?from=YYYY-MM (UI-D13, UI-D19); null lets the server start at its current month.
const FROM_PATTERN = /^\d{4}-(0[1-9]|1[0-2])$/;

function initialFrom(): string | null {
    const requested = readQueryParam('from');
    return requested !== null && FROM_PATTERN.test(requested) ? requested : null;
}

const from = ref<string | null>(initialFrom());

const { data, isFetching } = useOccupancyQuery(from);

const hasData = computed(() => data.value !== undefined);
const rows = computed<OccupancyRow[]>(() => data.value?.data ?? []);
const meta = computed(() => data.value?.meta ?? null);
const months = computed<string[]>(() => meta.value?.months ?? []);
const currentMonth = computed(() => meta.value?.current_month ?? null);
const refreshing = computed(() => isFetching.value && hasData.value);

function setFrom(value: string | null): void {
    from.value = value;
    replaceQueryParam('from', value);
}

function moveWindow(direction: -1 | 1): void {
    const start = meta.value?.from ?? from.value;
    if (start === null) return;
    setFrom(shiftWindow(start, direction * WINDOW_SIZE));
}

const offWindow = computed(() => {
    const current = currentMonth.value;
    if (current === null || months.value.length === 0) return false;
    return !months.value.some((month) => isCurrentMonth(month, current));
});

function goToThisMonth(): void {
    if (currentMonth.value === null) return;
    setFrom(monthKey(currentMonth.value));
}

function isCurrent(month: string): boolean {
    return currentMonth.value !== null && isCurrentMonth(month, currentMonth.value);
}

const kpi = computed(() => {
    const figures = meta.value?.kpi;
    if (!figures) return null;
    return {
        available: hours(figures.available_seconds),
        assigned: hours(figures.assigned_seconds),
        free: hours(figures.free_seconds),
        overCount: figures.over_count,
    };
});

const kpiCaption = computed(() => {
    const first = months.value[0];
    return first === undefined
        ? null
        : label('occupancy.kpi_caption', { month: formatMonth(first) });
});

/** The row's figures for one visible month (the server sends all six; a gap reads as no week). */
function cellOf(row: OccupancyRow, month: string): OccupancyMonth {
    return (
        row.months.find((cell) => monthKey(cell.month) === monthKey(month)) ?? {
            month,
            available_seconds: null,
            assigned_seconds: 0,
            logged_seconds: null,
        }
    );
}

function statusOf(cell: OccupancyMonth): CellStatus {
    return cellStatus(cell.available_seconds, cell.assigned_seconds);
}

function statusText(status: CellStatus): string {
    switch (status.kind) {
        case 'free':
            return label('occupancy.cell.free', { n: hoursNumber(status.seconds) });
        case 'over':
            return label('occupancy.cell.over', { n: hoursNumber(status.seconds) });
        case 'full':
            return label('occupancy.cell.full');
        case 'none':
            return label('occupancy.cell.none');
        default:
            return label('occupancy.no_working_week');
    }
}

function meterText(cell: OccupancyMonth, status: CellStatus): string {
    return label('occupancy.meter_valuetext', {
        assigned: hours(cell.assigned_seconds),
        available: hours(cell.available_seconds ?? 0),
        free:
            status.kind === 'free' || status.kind === 'over'
                ? statusText(status)
                : label('occupancy.meter_no_free'),
    });
}

interface OccupancyCell {
    month: string;
    assigned: string;
    available: string;
    assignedSeconds: number;
    availableSeconds: number;
    status: CellStatus;
    statusText: string;
    meterText: string;
    logged: string | null;
}

interface OccupancyTableRow {
    row: OccupancyRow;
    cells: OccupancyCell[];
}

function buildCell(row: OccupancyRow, month: string): OccupancyCell {
    const cell = cellOf(row, month);
    const status = statusOf(cell);
    return {
        month,
        assigned: hours(cell.assigned_seconds),
        available: hours(cell.available_seconds ?? 0),
        assignedSeconds: cell.assigned_seconds,
        availableSeconds: cell.available_seconds ?? 0,
        status,
        statusText: statusText(status),
        meterText: meterText(cell, status),
        logged:
            cell.logged_seconds === null
                ? null
                : label('occupancy.cell.logged', { h: hours(cell.logged_seconds) }),
    };
}

const tableRows = computed<OccupancyTableRow[]>(() =>
    rows.value.map((row) => ({
        row,
        cells: months.value.map((month) => buildCell(row, month)),
    }))
);

const CELL = 'px-4 py-3 border-b border-row-separator min-w-0';
const HEADER = 'px-4 py-1.5 text-left text-text-tertiary';
const HEADER_NUMBER = `${HEADER} text-right`;
const OVER = 'text-red-700 dark:text-red-400';

const gridTemplate = `grid-template-columns: minmax(200px, 2fr) repeat(${WINDOW_SIZE}, minmax(136px, 1fr));`;

const toolbarTarget = useViewToolbarTarget();
const teleportTo = computed(() => toolbarTarget?.value ?? null);
</script>

<template>
    <div data-testid="profitability-occupancy-view" class="space-y-6">
        <Teleport :to="teleportTo ?? 'body'" :disabled="teleportTo === null">
            <div class="flex items-center gap-2" data-testid="profitability-occupancy-toolbar">
                <LoadingSpinner
                    v-if="refreshing"
                    class="h-4 w-4 m-0"
                    data-testid="profitability-occupancy-refreshing" />
                <Button
                    variant="ghost"
                    size="icon"
                    class="h-8 w-8"
                    :aria-label="label('common.previous_months')"
                    :disabled="!hasData"
                    data-testid="profitability-occupancy-previous"
                    @click="moveWindow(-1)">
                    <ChevronLeft aria-hidden="true" />
                </Button>
                <span
                    class="text-sm text-text-primary tabular-nums whitespace-nowrap"
                    data-testid="profitability-occupancy-window">
                    {{ windowLabel(months) }}
                </span>
                <Button
                    variant="ghost"
                    size="icon"
                    class="h-8 w-8"
                    :aria-label="label('common.next_months')"
                    :disabled="!hasData"
                    data-testid="profitability-occupancy-next"
                    @click="moveWindow(1)">
                    <ChevronRight aria-hidden="true" />
                </Button>
                <Button
                    v-if="offWindow"
                    variant="ghost"
                    size="sm"
                    data-testid="profitability-occupancy-this-month"
                    @click="goToThisMonth()">
                    {{ label('common.this_month') }}
                </Button>
            </div>
        </Teleport>

        <div class="space-y-2">
            <dl class="grid grid-cols-2 lg:grid-cols-4 gap-4 tabular-nums">
                <StatCard :title="label('occupancy.kpi.available')" :value="kpi?.available" />
                <StatCard :title="label('occupancy.kpi.assigned')" :value="kpi?.assigned" />
                <StatCard :title="label('occupancy.kpi.free')" :value="kpi?.free" />
                <StatCard :title="label('occupancy.kpi.over_count')">
                    <span
                        class="inline-flex items-center gap-2"
                        data-testid="profitability-occupancy-kpi-over">
                        <span>{{ kpi ? kpi.overCount : '--' }}</span>
                        <OctagonAlert
                            v-if="kpi && kpi.overCount > 0"
                            :class="['size-4 shrink-0', OVER]"
                            aria-hidden="true"
                            data-testid="profitability-occupancy-kpi-over-icon" />
                    </span>
                </StatCard>
            </dl>
            <p
                v-if="kpiCaption"
                class="text-xs text-text-secondary"
                data-testid="profitability-occupancy-kpi-caption">
                {{ kpiCaption }}
            </p>
        </div>

        <Card v-if="hasData">
            <div class="overflow-x-auto">
                <div
                    role="table"
                    :aria-label="label('occupancy.table_aria')"
                    class="grid min-w-full w-max lg:w-full"
                    :style="gridTemplate"
                    data-testid="profitability-occupancy-table">
                    <TableHeading>
                        <div role="columnheader" :class="[HEADER, 'sticky left-0 z-10']">
                            {{ label('occupancy.columns.person') }}
                        </div>
                        <div
                            v-for="month in months"
                            :key="month"
                            role="columnheader"
                            :class="HEADER_NUMBER"
                            data-testid="profitability-occupancy-month-header"
                            :data-month="month">
                            <span
                                class="block text-sm tabular-nums"
                                :class="isCurrent(month) ? 'font-semibold text-text-primary' : ''">
                                {{ formatMonth(month) }}
                            </span>
                            <span v-if="isCurrent(month)" class="block text-xs">
                                {{ label('common.this_month_suffix') }}
                            </span>
                        </div>
                    </TableHeading>

                    <div
                        v-for="{ row, cells } in tableRows"
                        :key="row.member_id"
                        role="row"
                        class="contents group"
                        data-testid="profitability-occupancy-row"
                        :data-member-id="row.member_id">
                        <div
                            role="cell"
                            :class="[
                                CELL,
                                'sticky left-0 z-10 bg-card-background flex items-center gap-2',
                            ]">
                            <span
                                class="truncate text-base text-text-primary"
                                :title="row.name"
                                data-testid="profitability-occupancy-name">
                                {{ row.name }}
                            </span>
                            <Badge
                                v-if="row.is_placeholder"
                                class="shrink-0"
                                data-testid="profitability-occupancy-former">
                                {{ label('common.former_member') }}
                            </Badge>
                        </div>
                        <div
                            v-for="cell in cells"
                            :key="cell.month"
                            role="cell"
                            :class="[CELL, 'text-right tabular-nums group-hover:bg-tertiary']"
                            data-testid="profitability-occupancy-cell"
                            :data-month="cell.month"
                            :data-status="cell.status.kind">
                            <div class="flex flex-col items-end gap-1">
                                <span class="text-base text-text-primary whitespace-nowrap">
                                    {{
                                        label('occupancy.cell.assigned_of', {
                                            assigned: cell.assigned,
                                            available: cell.available,
                                        })
                                    }}
                                </span>
                                <AllocationMeter
                                    size="sm"
                                    :value="cell.assignedSeconds"
                                    :capacity="cell.availableSeconds"
                                    :value-text="cell.meterText" />
                                <span
                                    v-if="cell.status.kind === 'over'"
                                    :class="[
                                        'inline-flex items-center gap-1 text-xs font-semibold',
                                        OVER,
                                    ]"
                                    data-testid="profitability-occupancy-over">
                                    <OctagonAlert class="size-3.5 shrink-0" aria-hidden="true" />
                                    <span>{{ cell.statusText }}</span>
                                </span>
                                <span
                                    v-else
                                    class="text-xs text-text-secondary"
                                    data-testid="profitability-occupancy-status">
                                    {{ cell.statusText }}
                                </span>
                                <span
                                    v-if="cell.logged !== null"
                                    class="text-xs text-text-secondary"
                                    data-testid="profitability-occupancy-logged">
                                    {{ cell.logged }}
                                </span>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </Card>
    </div>
</template>
