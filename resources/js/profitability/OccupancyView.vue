<script setup lang="ts">
import { computed, nextTick, ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import { createReusableTemplate } from '@vueuse/core';
import {
    ChevronLeft,
    ChevronRight,
    CircleAlert,
    OctagonAlert,
    Search,
    TriangleAlert,
} from '@lucide/vue';
import Card from '@/Components/Common/Card.vue';
import StatCard from '@/Components/Common/StatCard.vue';
import TableHeading from '@/Components/Common/TableHeading.vue';
import { Badge, Button, TextInput } from '@/packages/ui/src';
import LoadingSpinner from '@/packages/ui/src/LoadingSpinner.vue';
import SecondaryButton from '@/packages/ui/src/Buttons/SecondaryButton.vue';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/packages/ui/src/select';
import {
    Tooltip,
    TooltipContent,
    TooltipProvider,
    TooltipTrigger,
} from '@/packages/ui/src/tooltip';
import { useOrganizationQuery } from '@/utils/useOrganizationQuery';
import { getCurrentOrganizationId } from '@/utils/useUser';
import AllocationMeter from './AllocationMeter.vue';
import PersonAssignmentsDialog from './PersonAssignmentsDialog.vue';
import { deviationOf, showsHours, type Deviation } from './closingMath';
import { formatHours, formatHoursNumber, formatMonth, formatPercent } from './format';
import {
    readQueryParam,
    replaceQueryParam,
    t,
    useProfitabilityProps,
    useViewToolbarTarget,
} from './labels';
import { isCurrentMonth, isPastMonth, monthKey, shiftWindow, windowLabel } from './monthWindow';
import {
    assignedShare,
    cellStatus,
    DEFAULT_OCCUPANCY_WINDOW_LENGTH,
    OCCUPANCY_WINDOW_LENGTHS,
    overMonthCount,
    parseWindowLength,
    pastDeviation,
    readStoredWindowLength,
    sortRows,
    storeWindowLength,
    useOccupancyQuery,
    type OccupancyWindowLength,
    type CellStatus,
    type OccupancyMonth,
    type OccupancyRow,
    type OccupancySort,
    type OccupancyTeam,
} from './occupancyApi';

// The Occupancy tab of the Profitability page (PEOP-05, D-09, UI-SPEC Surface 2): for the months the
// viewer picks (1, 3, 6 or 12, default 3, owner request 2026-12-03), each person's assigned share of
// their available hours, a meter, free or over hours and (current month) logged hours, under a Team row
// with the weighted team figures (UI-D39). Owner, Admin and every project manager: the page lists this tab only when the
// server's `views` carries `occupancy`, and the endpoint answers 404 to anybody else. Hours only, and
// the month cells never break hours down by project (UI-D18). Over capacity is red, always with icon
// and words (UI-D16). Past months show what happened instead (UI-D38): logged of assigned, the
// deviation in neutral text and, in amber, the missing hours (UI-D40). A person's name (not a placeholder's) is a button that opens the per-person
// editor, PersonAssignmentsDialog (owner request 2026-12-03); the month cells stay plain.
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

// Window length: ?months= first (a shared link), then the viewer's last choice in localStorage, else 3.
// A choice is remembered per browser and mirrored to ?months= (replaceState).
function initialWindowLength(): OccupancyWindowLength {
    return (
        parseWindowLength(readQueryParam('months')) ??
        readStoredWindowLength() ??
        DEFAULT_OCCUPANCY_WINDOW_LENGTH
    );
}

const windowLength = ref<OccupancyWindowLength>(initialWindowLength());

const windowLengthOptions = computed(() =>
    OCCUPANCY_WINDOW_LENGTHS.map((length) => ({
        value: String(length),
        text:
            length === 1
                ? label('occupancy.window_length_option_one')
                : label('occupancy.window_length_option', { count: length }),
    }))
);

function selectWindowLength(value: unknown): void {
    const length = parseWindowLength(value);
    if (length === null || length === windowLength.value) return;
    windowLength.value = length;
    storeWindowLength(length);
    replaceQueryParam('months', String(length));
}

const { data, isError, isFetching, refetch } = useOccupancyQuery(from, windowLength);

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
    setFrom(shiftWindow(start, direction * windowLength.value));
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

function isPast(month: string): boolean {
    return currentMonth.value !== null && isPastMonth(month, currentMonth.value);
}

/** The second header line of a past month that can still change (UI-SPEC "Month header"). */
function stateText(month: string): string | null {
    if (!isPast(month)) return null;
    const state = meta.value?.month_states[month];
    if (state === 'open') return label('occupancy.state.provisional');
    if (state === 'review') return label('occupancy.state.review');
    return null;
}

const kpi = computed(() => {
    const figures = meta.value?.kpi;
    if (!figures) return null;
    return {
        available: hours(figures.available_seconds),
        free: hours(figures.free_seconds),
        overCount: figures.over_count,
    };
});

function teamOf(month: string): OccupancyTeam | null {
    return meta.value?.team.find((team) => monthKey(team.month) === monthKey(month)) ?? null;
}

// "Assigned (team average)": the share of the first visible month; unknown without available hours.
const teamShare = computed(() => {
    const team = months.value[0] === undefined ? null : teamOf(months.value[0]);
    const share =
        team === null ? null : assignedShare(team.available_seconds, team.assigned_seconds);
    return share === null ? undefined : formatPercent(share);
});

const kpiCaption = computed(() => {
    const first = months.value[0];
    return first === undefined
        ? null
        : label('occupancy.kpi_caption', { month: formatMonth(first) });
});

/** The row's figures for one visible month (the server sends every month; a gap reads as no week). */
function cellOf(row: OccupancyRow, month: string): OccupancyMonth {
    return (
        row.months.find((cell) => monthKey(cell.month) === monthKey(month)) ?? {
            month,
            available_seconds: null,
            no_minimum: false,
            assigned_seconds: 0,
            logged_seconds: null,
            missing_seconds: null,
        }
    );
}

function statusOf(cell: OccupancyMonth): CellStatus {
    return cellStatus(cell.available_seconds, cell.assigned_seconds, cell.no_minimum);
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
        case 'no_minimum':
            return label('common.no_minimum');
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

/** The lines of a past month, for one person or for the team. */
interface PastFigures {
    /** Logged of assigned, or just what was logged without a plan. */
    summary: string;
    deviation: string;
    /** Only above zero. */
    missing: string | null;
    /** Says why nothing is missing when the person had no minimum hours all month. */
    noMinimum: string | null;
}

function deviationText({ kind, seconds }: Deviation): string {
    if (kind === 'match') return label('occupancy.cell.as_planned');
    const path = kind === 'over' ? 'occupancy.cell.above_plan' : 'occupancy.cell.below_plan';
    return label(path, { n: hoursNumber(seconds) });
}

function pastFigures(
    assigned: number,
    logged: number,
    deviation: Deviation,
    missing: number | null,
    noMinimum = false
): PastFigures {
    const planned = assigned > 0;
    return {
        summary: planned
            ? label('occupancy.cell.logged_of', {
                  logged: hours(logged),
                  assigned: hours(assigned),
              })
            : label('occupancy.cell.logged', { h: hours(logged) }),
        deviation: planned ? deviationText(deviation) : label('occupancy.cell.no_plan'),
        missing:
            missing !== null && showsHours(missing)
                ? label('occupancy.cell.missing', { n: hoursNumber(missing) })
                : null,
        noMinimum: noMinimum ? label('common.no_minimum') : null,
    };
}

const [DefinePastLines, PastLines] = createReusableTemplate<{ figures: PastFigures }>();

/** "75 % of 160 h", or null when nothing is available. */
function shareText(available: number | null, assigned: number): string | null {
    const share = assignedShare(available, assigned);
    return share === null
        ? null
        : label('occupancy.cell.percent_of', {
              pct: formatPercent(share),
              available: hours(available ?? 0),
          });
}

interface OccupancyCell {
    month: string;
    /** Set for a past month, which shows these lines instead of the ones below. */
    past: PastFigures | null;
    /** The assigned share of the available hours; null when nothing is available. */
    share: string | null;
    /** The assigned hours when there is no share to show; null without any. */
    planned: string | null;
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
    /** Current and coming months over capacity in the window (the row flag), 0 for none. */
    overMonths: number;
}

/** "12 h of 0 h", or just the hours without minimum hours. */
function plannedText(cell: OccupancyMonth): string | null {
    if (cell.assigned_seconds <= 0) return null;
    const assigned = hours(cell.assigned_seconds);
    return cell.no_minimum
        ? assigned
        : label('occupancy.cell.assigned_of', {
              assigned,
              available: hours(cell.available_seconds ?? 0),
          });
}

function buildCell(row: OccupancyRow, month: string): OccupancyCell {
    const cell = cellOf(row, month);
    const status = statusOf(cell);
    return {
        month,
        past: isPast(month)
            ? pastFigures(
                  cell.assigned_seconds,
                  cell.logged_seconds ?? 0,
                  pastDeviation(cell),
                  cell.missing_seconds,
                  cell.no_minimum && cell.available_seconds === null
              )
            : null,
        share: shareText(cell.available_seconds, cell.assigned_seconds),
        planned: plannedText(cell),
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

interface TeamCell {
    month: string;
    past: PastFigures | null;
    share: string | null;
    /** Free hours of a current or coming month. */
    free: string;
}

function buildTeamCell(team: OccupancyTeam): Omit<TeamCell, 'month'> {
    const logged = team.total_logged_seconds ?? 0;
    const share = shareText(team.available_seconds, team.assigned_seconds);
    let free = label('occupancy.cell.full');
    if (share === null) free = label('occupancy.cell.none');
    else if (team.free_seconds > 0) {
        free = label('occupancy.cell.free', { n: hoursNumber(team.free_seconds) });
    }
    return {
        past: isPast(team.month)
            ? pastFigures(
                  team.total_assigned_seconds,
                  logged,
                  deviationOf(team.total_assigned_seconds, logged),
                  team.missing_seconds
              )
            : null,
        share,
        free,
    };
}

// The Team row: from the server's figures for every listed person, so no filter or sort changes it.
const teamCells = computed<(TeamCell | { month: string })[]>(() => {
    if (!meta.value?.team.length) return [];
    return months.value.map((month) => {
        const team = teamOf(month);
        return team === null ? { month } : { month, ...buildTeamCell(team) };
    });
});

// The legend above the table explains the two kinds of cell that are in view.
const legends = computed(() => {
    const lines: string[] = [];
    if (months.value.some((month) => !isPast(month))) {
        lines.push(label('occupancy.legend_plan'));
    }
    if (months.value.some(isPast)) lines.push(label('occupancy.legend_past'));
    return lines;
});

// Sort: name ascending by default; a month header sorts by that month's free hours, most free first,
// so a project manager sees whom to assign, and a past one by deviation, most above plan first. A month
// that leaves the window falls back to name.
const sort = ref<OccupancySort>({ by: 'name' });

const activeSort = computed<OccupancySort>(() => {
    const current = sort.value;
    if (current.by === 'month' && !months.value.some((month) => month === current.month)) {
        return { by: 'name' };
    }
    return current;
});

function sortByMonth(month: string): void {
    sort.value = { by: 'month', month };
}

function sortByName(): void {
    sort.value = { by: 'name' };
}

function monthAriaSort(month: string): 'descending' | 'none' {
    const current = activeSort.value;
    return current.by === 'month' && current.month === month ? 'descending' : 'none';
}

// Filter by name, offered only above 10 people (UI-SPEC Surface 2).
const FILTER_THRESHOLD = 10;
const filter = ref('');
const showFilter = computed(() => rows.value.length > FILTER_THRESHOLD);
const filterText = computed(() =>
    showFilter.value ? filter.value.trim().toLocaleLowerCase() : ''
);

function clearFilter(): void {
    filter.value = '';
}

const visibleRows = computed<OccupancyRow[]>(() => {
    const needle = filterText.value;
    const matching =
        needle === ''
            ? rows.value
            : rows.value.filter((row) => row.name.toLocaleLowerCase().includes(needle));
    return sortRows(matching, activeSort.value, currentMonth.value);
});

// Nobody listed has a working week in any visible month: no available hours to show at all. People
// without minimum hours are shown: there is nothing to set for them.
const isEmpty = computed(
    () =>
        hasData.value &&
        !rows.value.some((row) =>
            row.months.some((cell) => cell.available_seconds !== null || cell.no_minimum)
        )
);

const filterEmpty = computed(() => filterText.value !== '' && visibleRows.value.length === 0);

const tableRows = computed<OccupancyTableRow[]>(() =>
    visibleRows.value.map((row) => ({
        row,
        cells: months.value.map((month) => buildCell(row, month)),
        overMonths: overMonthCount(row, currentMonth.value),
    }))
);

// Only Owner/Admin reach Settings (their `views` carry it); project managers see the text only.
const canOpenSettings = computed(() => (profitability.value.views ?? []).includes('settings'));

/**
 * The Settings tab with that person's dialog (`?view=settings&member=`), as in PeopleView. An Inertia
 * visit to the same page remounts it, so the page reads the new `?view=`.
 */
function settingsHref(memberId?: string): string {
    const url = new URL(window.location.href);
    url.searchParams.set('view', 'settings');
    url.searchParams.delete('from');
    url.searchParams.delete('months');
    if (memberId) {
        url.searchParams.set('member', memberId);
    } else {
        url.searchParams.delete('member');
    }
    return `${url.pathname}${url.search}`;
}

// The per-person editor (owner request 2026-12-03): one dialog for the selected person; closing it
// returns focus to the name that opened it.
const selected = ref<{ memberId: string; name: string } | null>(null);
let opener: HTMLElement | null = null;

function openPerson(row: OccupancyRow, event: MouseEvent): void {
    opener = event.currentTarget instanceof HTMLElement ? event.currentTarget : null;
    selected.value = { memberId: row.member_id, name: row.name };
}

function closePerson(): void {
    selected.value = null;
    const target = opener;
    opener = null;
    void nextTick(() => target?.focus());
}

const CELL = 'px-4 py-3 border-b border-row-separator min-w-0';
const HEADER = 'px-4 py-1.5 text-left text-text-tertiary';
const PERSON_BUTTON =
    'min-w-0 text-left rounded-sm hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring';
const HEADER_NUMBER = `${HEADER} text-right`;
const OVER = 'text-red-700 dark:text-red-400';
const MISSING =
    'inline-flex items-center gap-1 text-xs font-semibold text-amber-800 dark:text-amber-400';
const LINK = 'text-accent-500 dark:text-accent-400 hover:underline';
const SORT_BUTTON =
    'rounded-sm hover:text-text-primary focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring';

const gridTemplate = computed(
    () =>
        `grid-template-columns: minmax(200px, 2fr) repeat(${months.value.length || windowLength.value}, minmax(136px, 1fr));`
);

const toolbarTarget = useViewToolbarTarget();
const teleportTo = computed(() => toolbarTarget?.value ?? null);
</script>

<template>
    <div data-testid="profitability-occupancy-view" class="space-y-6">
        <DefinePastLines v-slot="{ figures }">
            <div class="flex flex-col items-end gap-1" data-testid="profitability-occupancy-past">
                <span
                    class="text-base text-text-primary"
                    data-testid="profitability-occupancy-summary">
                    {{ figures.summary }}
                </span>
                <span
                    class="text-xs text-text-secondary"
                    data-testid="profitability-occupancy-deviation">
                    {{ figures.deviation }}
                </span>
                <span
                    v-if="figures.missing"
                    :class="MISSING"
                    data-testid="profitability-occupancy-missing">
                    <TriangleAlert class="size-3.5 shrink-0" aria-hidden="true" />
                    <span>{{ figures.missing }}</span>
                </span>
                <span
                    v-if="figures.noMinimum"
                    class="text-xs text-text-secondary"
                    data-testid="profitability-occupancy-no-minimum">
                    {{ figures.noMinimum }}
                </span>
            </div>
        </DefinePastLines>

        <Teleport :to="teleportTo ?? 'body'" :disabled="teleportTo === null">
            <div class="flex items-center gap-2" data-testid="profitability-occupancy-toolbar">
                <LoadingSpinner
                    v-if="refreshing"
                    class="h-4 w-4 m-0"
                    data-testid="profitability-occupancy-refreshing" />
                <Select
                    :model-value="String(windowLength)"
                    @update:model-value="selectWindowLength">
                    <SelectTrigger
                        class="h-8 w-32"
                        :aria-label="label('occupancy.window_length')"
                        data-testid="profitability-occupancy-window-length">
                        <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                        <SelectItem
                            v-for="option in windowLengthOptions"
                            :key="option.value"
                            :value="option.value"
                            :data-testid="`profitability-occupancy-window-length-${option.value}`">
                            {{ option.text }}
                        </SelectItem>
                    </SelectContent>
                </Select>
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

        <Card v-if="isError" data-testid="profitability-occupancy-error">
            <div class="p-4 sm:p-6 flex flex-wrap items-center gap-3 text-sm text-text-secondary">
                <CircleAlert class="size-4 shrink-0" aria-hidden="true" />
                <span>{{ label('common.load_error') }}</span>
                <SecondaryButton data-testid="profitability-occupancy-retry" @click="refetch()">{{
                    label('common.try_again')
                }}</SecondaryButton>
            </div>
        </Card>

        <template v-else>
            <div class="space-y-2">
                <dl class="grid grid-cols-2 lg:grid-cols-4 gap-4 tabular-nums">
                    <StatCard :title="label('occupancy.kpi.available')" :value="kpi?.available" />
                    <StatCard :title="label('occupancy.kpi.assigned')" :value="teamShare" />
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

            <Card v-if="!hasData">
                <div
                    class="flex justify-center items-center py-12"
                    data-testid="profitability-occupancy-loading"
                    aria-busy="true">
                    <LoadingSpinner />
                </div>
            </Card>

            <Card v-else-if="isEmpty">
                <div
                    class="py-12 px-4 flex flex-col items-center text-center gap-1"
                    data-testid="profitability-occupancy-empty">
                    <p class="text-base font-semibold text-text-primary">
                        {{ label('occupancy.empty_title') }}
                    </p>
                    <template v-if="canOpenSettings">
                        <p
                            class="text-sm text-text-secondary max-w-md"
                            data-testid="profitability-occupancy-empty-body">
                            {{ label('occupancy.empty_body_admin') }}
                        </p>
                        <Link
                            :href="settingsHref()"
                            :class="['text-sm pt-2', LINK]"
                            data-testid="profitability-occupancy-go-to-settings">
                            {{ label('admin.people.go_to_settings') }}
                        </Link>
                    </template>
                    <p
                        v-else
                        class="text-sm text-text-secondary max-w-md"
                        data-testid="profitability-occupancy-empty-body">
                        {{ label('occupancy.empty_body_pm') }}
                    </p>
                </div>
            </Card>

            <template v-else>
                <div v-if="showFilter" class="flex items-center gap-3">
                    <div class="relative w-full max-w-xs">
                        <Search
                            class="absolute left-2.5 top-1/2 -translate-y-1/2 size-4 text-text-tertiary pointer-events-none"
                            aria-hidden="true" />
                        <TextInput
                            v-model="filter"
                            class="pl-8 w-full"
                            type="search"
                            :aria-label="label('occupancy.filter')"
                            :placeholder="label('occupancy.filter')"
                            data-testid="profitability-occupancy-filter" />
                    </div>
                </div>

                <Card v-if="filterEmpty">
                    <div
                        class="py-12 px-4 flex flex-col items-center text-center gap-1"
                        data-testid="profitability-occupancy-filter-empty">
                        <p class="text-sm text-text-secondary">
                            {{ label('occupancy.filter_empty') }}
                        </p>
                        <button
                            type="button"
                            :class="['text-sm pt-2', LINK]"
                            data-testid="profitability-occupancy-show-all"
                            @click="clearFilter()">
                            {{ label('common.show_all') }}
                        </button>
                    </div>
                </Card>

                <div v-else class="space-y-2">
                    <div
                        class="space-y-1 text-xs text-text-secondary"
                        data-testid="profitability-occupancy-legend">
                        <p v-for="line in legends" :key="line">{{ line }}</p>
                    </div>
                    <Card>
                        <TooltipProvider :delay-duration="300">
                            <div class="overflow-x-auto">
                                <div
                                    role="table"
                                    :aria-label="label('occupancy.table_aria')"
                                    class="grid min-w-full w-max lg:w-full"
                                    :style="gridTemplate"
                                    data-testid="profitability-occupancy-table">
                                    <TableHeading>
                                        <div
                                            role="columnheader"
                                            :class="[HEADER, 'sticky left-0 z-10']"
                                            :aria-sort="
                                                activeSort.by === 'name' ? 'ascending' : 'none'
                                            "
                                            data-testid="profitability-occupancy-person-header">
                                            <button
                                                type="button"
                                                :class="SORT_BUTTON"
                                                data-testid="profitability-occupancy-sort-name"
                                                @click="sortByName()">
                                                {{ label('occupancy.columns.person') }}
                                            </button>
                                        </div>
                                        <div
                                            v-for="month in months"
                                            :key="month"
                                            role="columnheader"
                                            :class="HEADER_NUMBER"
                                            :aria-sort="monthAriaSort(month)"
                                            data-testid="profitability-occupancy-month-header"
                                            :data-month="month">
                                            <Tooltip>
                                                <TooltipTrigger as-child>
                                                    <button
                                                        type="button"
                                                        :class="[SORT_BUTTON, 'w-full text-right']"
                                                        data-testid="profitability-occupancy-sort-month"
                                                        @click="sortByMonth(month)">
                                                        <span
                                                            class="block text-sm tabular-nums"
                                                            :class="
                                                                isCurrent(month)
                                                                    ? 'font-semibold text-text-primary'
                                                                    : ''
                                                            ">
                                                            {{ formatMonth(month) }}
                                                        </span>
                                                        <span
                                                            v-if="isCurrent(month)"
                                                            class="block text-xs">
                                                            {{ label('common.this_month_suffix') }}
                                                        </span>
                                                        <span
                                                            v-else-if="stateText(month)"
                                                            class="block text-xs"
                                                            data-testid="profitability-occupancy-month-state">
                                                            {{ stateText(month) }}
                                                        </span>
                                                    </button>
                                                </TooltipTrigger>
                                                <TooltipContent>
                                                    <p>
                                                        {{
                                                            label(
                                                                isPast(month)
                                                                    ? 'occupancy.sort_past_tooltip'
                                                                    : 'occupancy.sort_tooltip'
                                                            )
                                                        }}
                                                    </p>
                                                </TooltipContent>
                                            </Tooltip>
                                        </div>
                                    </TableHeading>

                                    <div
                                        v-if="teamCells.length > 0"
                                        role="row"
                                        class="contents"
                                        data-testid="profitability-occupancy-team">
                                        <div
                                            role="cell"
                                            :class="[
                                                CELL,
                                                'sticky left-0 z-10 bg-card-background flex items-center text-base font-semibold text-text-primary',
                                            ]">
                                            {{ label('occupancy.team') }}
                                        </div>
                                        <div
                                            v-for="cell in teamCells"
                                            :key="cell.month"
                                            role="cell"
                                            :class="[CELL, 'text-right tabular-nums']"
                                            data-testid="profitability-occupancy-team-cell"
                                            :data-month="cell.month">
                                            <template v-if="'free' in cell">
                                                <PastLines v-if="cell.past" :figures="cell.past" />
                                                <div v-else class="flex flex-col items-end gap-1">
                                                    <span
                                                        v-if="cell.share"
                                                        class="text-base text-text-primary"
                                                        data-testid="profitability-occupancy-share">
                                                        {{ cell.share }}
                                                    </span>
                                                    <span
                                                        class="text-xs text-text-secondary"
                                                        data-testid="profitability-occupancy-status">
                                                        {{ cell.free }}
                                                    </span>
                                                </div>
                                            </template>
                                        </div>
                                    </div>

                                    <div
                                        v-for="{ row, cells, overMonths } in tableRows"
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
                                            <button
                                                v-if="!row.is_placeholder"
                                                type="button"
                                                :class="PERSON_BUTTON"
                                                :aria-label="
                                                    label('occupancy.person.open_aria', {
                                                        name: row.name,
                                                    })
                                                "
                                                data-testid="profitability-occupancy-open-person"
                                                :data-member-id="row.member_id"
                                                @click="openPerson(row, $event)">
                                                <span
                                                    class="block truncate text-base text-text-primary"
                                                    :title="row.name"
                                                    data-testid="profitability-occupancy-name">
                                                    {{ row.name }}
                                                </span>
                                            </button>
                                            <span
                                                v-else
                                                class="truncate text-base text-text-primary"
                                                :title="row.name"
                                                data-testid="profitability-occupancy-name">
                                                {{ row.name }}
                                            </span>
                                            <Tooltip v-if="overMonths > 0">
                                                <TooltipTrigger as-child>
                                                    <span
                                                        tabindex="0"
                                                        role="img"
                                                        :class="['inline-flex shrink-0', OVER]"
                                                        :aria-label="
                                                            label('occupancy.row_flag', {
                                                                n: overMonths,
                                                            })
                                                        "
                                                        data-testid="profitability-occupancy-row-flag">
                                                        <OctagonAlert
                                                            class="size-3.5"
                                                            aria-hidden="true" />
                                                    </span>
                                                </TooltipTrigger>
                                                <TooltipContent>
                                                    <p>
                                                        {{
                                                            label('occupancy.row_flag', {
                                                                n: overMonths,
                                                            })
                                                        }}
                                                    </p>
                                                </TooltipContent>
                                            </Tooltip>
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
                                            :class="[
                                                CELL,
                                                'text-right tabular-nums group-hover:bg-tertiary',
                                            ]"
                                            data-testid="profitability-occupancy-cell"
                                            :data-month="cell.month"
                                            :data-status="cell.past ? 'past' : cell.status.kind">
                                            <PastLines v-if="cell.past" :figures="cell.past" />
                                            <div
                                                v-else-if="cell.status.kind === 'no_week'"
                                                class="flex flex-col items-end gap-1"
                                                data-testid="profitability-occupancy-no-working-week">
                                                <span class="text-sm text-text-secondary">
                                                    {{ label('occupancy.no_working_week') }}
                                                </span>
                                                <Link
                                                    v-if="canOpenSettings"
                                                    :href="settingsHref(row.member_id)"
                                                    :class="['text-xs', LINK]"
                                                    data-testid="profitability-occupancy-set-in-settings">
                                                    {{ label('admin.people.set_in_settings') }}
                                                </Link>
                                            </div>
                                            <div v-else class="flex flex-col items-end gap-1">
                                                <span
                                                    v-if="cell.share"
                                                    class="text-base text-text-primary"
                                                    data-testid="profitability-occupancy-share">
                                                    {{ cell.share }}
                                                </span>
                                                <span
                                                    v-else-if="cell.planned"
                                                    class="text-base text-text-primary"
                                                    data-testid="profitability-occupancy-share">
                                                    {{ cell.planned }}
                                                </span>
                                                <AllocationMeter
                                                    v-if="cell.status.kind !== 'no_minimum'"
                                                    size="sm"
                                                    :value="cell.assignedSeconds"
                                                    :capacity="cell.availableSeconds"
                                                    :value-text="cell.meterText" />
                                                <Tooltip v-if="cell.status.kind === 'over'">
                                                    <TooltipTrigger as-child>
                                                        <span
                                                            tabindex="0"
                                                            :class="[
                                                                'inline-flex items-center gap-1 text-xs font-semibold',
                                                                OVER,
                                                            ]"
                                                            data-testid="profitability-occupancy-over">
                                                            <OctagonAlert
                                                                class="size-3.5 shrink-0"
                                                                aria-hidden="true" />
                                                            <span>{{ cell.statusText }}</span>
                                                        </span>
                                                    </TooltipTrigger>
                                                    <TooltipContent>
                                                        <p class="max-w-xs">
                                                            {{ label('occupancy.over_tooltip') }}
                                                        </p>
                                                    </TooltipContent>
                                                </Tooltip>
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
                        </TooltipProvider>
                    </Card>
                </div>
            </template>
        </template>

        <PersonAssignmentsDialog
            v-if="selected"
            :show="true"
            :member-id="selected.memberId"
            :member-name="selected.name"
            :initial-from="meta?.from ?? from"
            @close="closePerson()" />
    </div>
</template>
