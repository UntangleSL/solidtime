<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue';
import { ChevronLeft, ChevronRight, OctagonAlert, Trash2, UserPlus, X } from '@lucide/vue';
import LoadingSpinner from '@/packages/ui/src/LoadingSpinner.vue';
import Button from '@/packages/ui/src/Buttons/Button.vue';
import PrimaryButton from '@/packages/ui/src/Buttons/PrimaryButton.vue';
import SecondaryButton from '@/packages/ui/src/Buttons/SecondaryButton.vue';
import { Badge } from '@/packages/ui/src';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/packages/ui/src/dialog';
import {
    Combobox,
    ComboboxAnchor,
    ComboboxInput,
    ComboboxItem,
    ComboboxList,
    ComboboxTrigger,
    ComboboxViewport,
} from '@/packages/ui/src/combobox';
import { FieldError } from '@/packages/ui/src/field';
import { NumberField, NumberFieldContent, NumberFieldInput } from '@/packages/ui/src/number-field';
import {
    Tooltip,
    TooltipContent,
    TooltipProvider,
    TooltipTrigger,
} from '@/packages/ui/src/tooltip';
import { useNotificationsStore } from '@/utils/notification';
import { useOrganizationQuery } from '@/utils/useOrganizationQuery';
import { getCurrentOrganizationId } from '@/utils/useUser';
import AllocationMeter from './AllocationMeter.vue';
import { formatHours, formatHoursNumber, formatMonth } from './format';
import { t, useProfitabilityProps } from './labels';
import {
    isCurrentMonth,
    isPastMonth,
    monthKey,
    shiftWindow,
    WINDOW_SIZE,
    windowLabel,
} from './monthWindow';
import { cellError, cellKey } from './assignmentsMath';
import { cellStatus, type CellStatus } from './occupancyApi';
import {
    changedProjectCells,
    personAssignmentsUrl,
    personCellErrorsFrom422,
    usePersonAssignmentsQuery,
    useSavePersonAssignments,
    type AssignableProject,
    type PersonCellEdit,
    type PersonMonth,
} from './personAssignmentsApi';
import { hoursFromSeconds, secondsFromHours } from './contractsApi';
import { useInvalidateProfitability } from './settingsApi';

// One person's assignments across projects (owner request 2026-12-03; PEOP-01, PEOP-02, PEOP-05), opened
// from a person's name in the Occupancy tab. A wide dialog (DC-5) that opens directly editable: current
// and future months of the rows the caller may edit (Owner, Admin, the project's manager; D-03) are
// inputs, past months and the other rows are text. Projects the caller cannot see are one bare "Other
// projects" row (DC-1). Hours only. "This month" and "past" come from the server's `meta.current_month`.
//
// Typed values live in `edits` (keyed by project and month), apart from the query data, so moving the
// window or a refetch never overwrites them; closing drops them. The browser mirrors the server's rule
// to warn early (D-04, D-12, DC-2): a raised cell must fit the person's available hours given the month
// total after every pending edit, so hours can move between projects of a full month. The server
// repeats the rule on the single batched save and its 422 messages replace the browser's per cell.
const props = defineProps<{
    show: boolean;
    memberId: string | null;
    memberName: string;
    /** `YYYY-MM` window start of the Occupancy tab; null = the server's current month. */
    initialFrom: string | null;
}>();

const emit = defineEmits<{ close: [] }>();

const profitability = useProfitabilityProps();
const labels = computed(() => profitability.value.labels ?? null);

function label(path: string, params?: Record<string, string | number>): string {
    return t(labels.value, path, params);
}

const { organization } = useOrganizationQuery(getCurrentOrganizationId() ?? '');
const numberFormat = computed(() => organization.value?.number_format ?? null);

function hours(seconds: number): string {
    return formatHours(Math.abs(seconds), numberFormat.value);
}

function hoursNumber(seconds: number): string {
    return formatHoursNumber(Math.abs(seconds), numberFormat.value);
}

// The panel's own window (DC-5): starts at the Occupancy window and is never written to the URL.
const from = ref<string | null>(props.initialFrom);

const { data, isPending, isError, isFetching, refetch } = usePersonAssignmentsQuery(
    () => (props.show ? props.memberId : null),
    from
);

const payload = computed(() => data.value ?? null);
const meta = computed(() => payload.value?.meta ?? null);
const months = computed(() => meta.value?.months ?? []);
const currentMonth = computed(() => meta.value?.current_month ?? '');
const refetching = computed(() => isFetching.value && !isPending.value);
const personName = computed(() => payload.value?.data.name ?? props.memberName);

const windowText = computed(() => windowLabel(months.value));
const atCurrentWindow = computed(
    () =>
        meta.value === null ||
        months.value.some((month) => isCurrentMonth(month, currentMonth.value))
);

function moveWindow(delta: number) {
    const start = meta.value?.from ?? from.value;
    if (!start) return;
    from.value = shiftWindow(start, delta);
}

function goToCurrentWindow() {
    if (!currentMonth.value) return;
    from.value = monthKey(currentMonth.value);
}

function isPast(month: string): boolean {
    return currentMonth.value !== '' && isPastMonth(month, currentMonth.value);
}

// ---- Figures cached across windows --------------------------------------------------------------

// Per month: the person's available and server total; per project and month: the stored seconds. Kept
// from every window loaded, so the Save gate and the Total row stay right for months no longer visible.
const monthFigures = ref<Record<string, PersonMonth>>({});
const stored = ref<Record<string, number>>({});

watch(
    payload,
    (current) => {
        if (!current) return;
        monthFigures.value = { ...monthFigures.value, ...current.data.months };
        const next = { ...stored.value };
        for (const month of current.meta.months) {
            for (const project of current.data.projects) {
                next[cellKey(project.project_id, month)] = project.months[month] ?? 0;
            }
        }
        stored.value = next;
    },
    { immediate: true }
);

// ---- Edit state --------------------------------------------------------------------------------

const edits = ref<Record<string, PersonCellEdit>>({});
const serverErrors = ref<Record<string, string>>({});
const generalError = ref<string | null>(null);
// Projects added from the picker (archived ones too, D-15) and persisted rows marked for removal
// (clears this person's hours on them from the current month on; past months stay).
const added = ref<AssignableProject[]>([]);
const removed = ref<string[]>([]);
const pickerOpen = ref(false);
const search = ref('');

function resetEdits() {
    edits.value = {};
    serverErrors.value = {};
    generalError.value = null;
    added.value = [];
    removed.value = [];
    pickerOpen.value = false;
}

// Closing drops every pending edit; reopening for another person starts over.
watch(
    () => [props.show, props.memberId] as const,
    ([show]) => {
        resetEdits();
        if (show) from.value = props.initialFrom;
    }
);

interface PanelRow {
    project_id: string;
    name: string;
    color: string;
    client_name: string | null;
    is_archived: boolean;
    can_edit: boolean;
    /** Added in this session from the picker (not stored yet). */
    is_new: boolean;
    loaded: Record<string, number>;
}

const rows = computed<PanelRow[]>(() => {
    const listed: PanelRow[] = (payload.value?.data.projects ?? []).map((project) => ({
        project_id: project.project_id,
        name: project.name,
        color: project.color,
        client_name: project.client_name,
        is_archived: project.is_archived,
        can_edit: project.can_edit,
        is_new: false,
        loaded: project.months,
    }));
    const known = new Set(listed.map((row) => row.project_id));
    const extra = added.value
        .filter((project) => !known.has(project.project_id))
        .map((project) => ({ ...project, can_edit: true, is_new: true, loaded: {} }));
    return [...listed, ...extra];
});

const otherMonths = computed(() => payload.value?.data.other_months ?? {});
const showOther = computed(() => months.value.some((month) => (otherMonths.value[month] ?? 0) > 0));

function isRemoved(row: PanelRow): boolean {
    return removed.value.includes(row.project_id);
}

function loadedSeconds(row: PanelRow, month: string): number {
    return row.loaded[month] ?? 0;
}

/** What the grid shows: cleared for a removed row from this month on, else typed, else loaded. */
function displaySeconds(row: PanelRow, month: string): number {
    if (isRemoved(row) && !isPast(month)) return 0;
    const edit = edits.value[cellKey(row.project_id, month)];
    return edit ? edit.value : loadedSeconds(row, month);
}

function isEditable(row: PanelRow, month: string): boolean {
    return row.can_edit && !isRemoved(row) && !isPast(month);
}

function rowTotal(row: PanelRow): number {
    return months.value.reduce((sum, month) => sum + displaySeconds(row, month), 0);
}

const otherTotal = computed(() =>
    months.value.reduce((sum, month) => sum + (otherMonths.value[month] ?? 0), 0)
);

function setCell(row: PanelRow, month: string, value: number | null | undefined) {
    const key = cellKey(row.project_id, month);
    const seconds = Math.max(0, secondsFromHours(value) ?? 0);
    const existing = edits.value[key];
    edits.value = {
        ...edits.value,
        [key]: {
            project_id: row.project_id,
            month,
            original: existing ? existing.original : loadedSeconds(row, month),
            value: seconds,
        },
    };
    if (key in serverErrors.value) {
        const next = { ...serverErrors.value };
        delete next[key];
        serverErrors.value = next;
    }
}

function inputValue(row: PanelRow, month: string): number | null {
    const seconds = displaySeconds(row, month);
    return seconds > 0 ? hoursFromSeconds(seconds) : null;
}

// ---- Month totals after the pending edits (DC-2) -----------------------------------------------

/**
 * The person's total for a month once every pending edit is saved: the server's total, plus the delta
 * of each typed cell, minus the stored hours of removed rows from the current month on.
 */
function totalAfter(month: string): number {
    let total = monthFigures.value[month]?.assigned_seconds ?? 0;
    for (const edit of Object.values(edits.value)) {
        if (edit.month !== month || removed.value.includes(edit.project_id)) continue;
        total += edit.value - edit.original;
    }
    if (!isPast(month)) {
        for (const projectId of removed.value) {
            total -= stored.value[cellKey(projectId, month)] ?? 0;
        }
    }
    return total;
}

function availableOf(month: string): number | null {
    return monthFigures.value[month]?.available_seconds ?? null;
}

function hasNoMinimum(month: string): boolean {
    return monthFigures.value[month]?.no_minimum ?? false;
}

// Browser errors of every typed cell, visible or not (D-04: only raised cells can be blocked).
const clientErrors = computed<Record<string, string>>(() => {
    const errors: Record<string, string> = {};
    for (const [key, edit] of Object.entries(edits.value)) {
        if (removed.value.includes(edit.project_id)) continue;
        const problem = cellError({
            existing: edit.original,
            typed: edit.value,
            available: availableOf(edit.month),
            elsewhere: totalAfter(edit.month) - edit.value,
            noMinimum: hasNoMinimum(edit.month),
        });
        if (problem === null) continue;
        const params = {
            name: personName.value,
            month: formatMonth(edit.month),
            free: hours(problem.ceilingSeconds),
        };
        errors[key] =
            problem.kind === 'over'
                ? label('assignments.over_error', params)
                : label('assignments.no_free_error', params);
    }
    return errors;
});

function errorOf(row: PanelRow, month: string): string | null {
    const key = cellKey(row.project_id, month);
    return serverErrors.value[key] ?? clientErrors.value[key] ?? null;
}

const changed = computed(() => changedProjectCells(edits.value, removed.value));
const unsaved = computed(() => changed.value.length + removed.value.length);
const hasCellErrors = computed(
    () => Object.keys(clientErrors.value).length > 0 || Object.keys(serverErrors.value).length > 0
);

const { addNotification } = useNotificationsStore();
const invalidate = useInvalidateProfitability();
const { mutateAsync, isPending: saving } = useSavePersonAssignments();

const canSave = computed(() => unsaved.value > 0 && !hasCellErrors.value && !saving.value);

// ---- Footer rows -------------------------------------------------------------------------------

interface FootCell {
    month: string;
    total: number;
    available: number | null;
    /** Said instead of the available hours when there are none to show. */
    noAvailable: string;
    status: CellStatus;
    statusText: string;
    meterText: string;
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

const footCells = computed<FootCell[]>(() =>
    months.value.map((month) => {
        const total = totalAfter(month);
        const available = availableOf(month);
        const noMinimum = hasNoMinimum(month);
        const status = cellStatus(available, total, noMinimum);
        const text = statusText(status);
        return {
            month,
            total,
            available,
            noAvailable: label(noMinimum ? 'common.no_minimum' : 'occupancy.no_working_week'),
            status,
            statusText: text,
            meterText: label('occupancy.meter_valuetext', {
                assigned: hours(total),
                available: hours(available ?? 0),
                free:
                    status.kind === 'free' || status.kind === 'over'
                        ? text
                        : label('occupancy.meter_no_free'),
            }),
        };
    })
);

const windowTotal = computed(() => footCells.value.reduce((sum, cell) => sum + cell.total, 0));

const hasPastMonth = computed(() => months.value.some(isPast));
const hasReadOnlyRow = computed(() => showOther.value || rows.value.some((row) => !row.can_edit));
const isEditor = computed(
    () =>
        (payload.value?.data.assignable_projects.length ?? 0) > 0 ||
        rows.value.some((row) => row.can_edit)
);
const isEmpty = computed(() => rows.value.length === 0 && !showOther.value);

// ---- Add and remove projects -------------------------------------------------------------------

function setPickerOpen(value: boolean) {
    if (value) search.value = '';
    pickerOpen.value = value;
}

function emptySearch() {
    return '';
}

// Projects the caller may allocate that are not rows yet, in the server's order: active ones first,
// then archived ones (D-15, DC-4).
const pickerOptions = computed<AssignableProject[]>(() => {
    const inGrid = new Set(rows.value.map((row) => row.project_id));
    const needle = search.value.trim().toLowerCase();
    return (payload.value?.data.assignable_projects ?? []).filter(
        (project) =>
            !inGrid.has(project.project_id) &&
            (needle === '' ||
                project.name.toLowerCase().includes(needle) ||
                (project.client_name ?? '').toLowerCase().includes(needle))
    );
});

const grid = ref<HTMLElement | null>(null);

function rowInputs(projectId: string): HTMLInputElement[] {
    return Array.from(
        grid.value?.querySelectorAll<HTMLInputElement>('input[data-person-input]') ?? []
    ).filter(
        (input) => input.closest('[data-project-id]')?.getAttribute('data-project-id') === projectId
    );
}

function addProject(value: unknown) {
    if (typeof value !== 'string') return;
    const project = pickerOptions.value.find((option) => option.project_id === value);
    pickerOpen.value = false;
    if (!project) return;
    added.value = [...added.value, project];
    void nextTick(() => rowInputs(project.project_id)[0]?.focus());
}

function dropEditsOf(projectId: string) {
    const keep = (key: string) => !key.startsWith(`${projectId}|`);
    edits.value = Object.fromEntries(Object.entries(edits.value).filter(([key]) => keep(key)));
    serverErrors.value = Object.fromEntries(
        Object.entries(serverErrors.value).filter(([key]) => keep(key))
    );
}

// A pending edit, not a delete: no confirmation, Discard restores.
function removeRow(row: PanelRow) {
    if (row.is_new) {
        added.value = added.value.filter((project) => project.project_id !== row.project_id);
        dropEditsOf(row.project_id);
        return;
    }
    if (!isRemoved(row)) removed.value = [...removed.value, row.project_id];
}

function discard() {
    resetEdits();
}

async function save() {
    const organizationUrl = profitability.value.organization_url ?? null;
    if (!canSave.value || organizationUrl === null || props.memberId === null) return;
    const cells = changed.value;
    generalError.value = null;
    try {
        await mutateAsync({
            url: personAssignmentsUrl(organizationUrl, props.memberId),
            body: { cells, removed_project_ids: [...removed.value] },
        });
    } catch (failure) {
        const errors = personCellErrorsFrom422(failure, cells);
        if (errors === null) {
            addNotification('error', label('common.save_error'));
        } else {
            serverErrors.value = errors.cells;
            generalError.value = errors.general;
        }
        return;
    }
    addNotification('success', label('assignments.saved'));
    // The panel stays open and shows the saved figures once the fresh ones are in (no flicker).
    await invalidate();
    resetEdits();
}

function selectAll(event: FocusEvent) {
    const target = event.target;
    if (target instanceof HTMLInputElement) target.select();
}

// Enter moves to the same month in the next row that has an input (spreadsheet behaviour).
function focusBelow(month: string, event: KeyboardEvent) {
    const inputs = Array.from(
        grid.value?.querySelectorAll<HTMLInputElement>(
            `input[data-person-input][data-person-month="${month}"]`
        ) ?? []
    );
    const index = inputs.findIndex((input) => input === event.target);
    const next = index >= 0 ? inputs[index + 1] : undefined;
    if (!next) return;
    event.preventDefault();
    next.focus();
}

function onOpenChange(open: boolean) {
    if (!open) emit('close');
}

const EMPTY = '—';
const OVER_TONE = 'text-red-700 dark:text-red-400';

const gridTemplate = computed(() => ({
    gridTemplateColumns: `minmax(200px, 2fr) repeat(${months.value.length || WINDOW_SIZE}, minmax(112px, 1fr)) minmax(88px, auto)`,
}));

const CELL = 'px-4 py-3 border-b border-row-separator min-w-0';
const NUMBER_CELL = `${CELL} text-right tabular-nums text-base text-text-primary`;
const HEADER = 'px-4 py-1.5 text-left text-sm text-text-tertiary';
const HEADER_NUMBER = `${HEADER} text-right`;
const FOOT_LABEL = `${CELL} sticky left-0 z-10 bg-default-background text-sm text-text-secondary`;
const ROW_HEAD = `${CELL} sticky left-0 z-10 bg-default-background flex items-center gap-2`;
</script>

<template>
    <Dialog :open="show" @update:open="onOpenChange">
        <DialogContent class="sm:max-w-5xl p-0">
            <div class="min-w-0" data-testid="profitability-person-assignments-dialog">
                <DialogHeader class="px-4 lg:px-6 pt-4 pr-14 relative">
                    <DialogTitle class="text-lg font-medium text-text-primary">
                        {{ label('occupancy.person.title', { name: personName }) }}
                    </DialogTitle>
                    <DialogDescription class="text-sm text-text-secondary">
                        {{ label('occupancy.person.description') }}
                    </DialogDescription>
                    <Button
                        type="button"
                        variant="ghost"
                        size="icon"
                        class="absolute right-3 top-3 h-8 w-8"
                        :aria-label="label('occupancy.person.close')"
                        data-testid="profitability-person-assignments-close"
                        @click="emit('close')">
                        <X aria-hidden="true" />
                    </Button>
                </DialogHeader>

                <div class="px-4 lg:px-6 py-4 space-y-4 min-w-0">
                    <div v-if="meta" class="flex flex-wrap items-center gap-2">
                        <Button
                            type="button"
                            variant="ghost"
                            size="icon"
                            class="h-8 w-8"
                            :aria-label="label('common.previous_months')"
                            data-testid="profitability-person-assignments-previous"
                            @click="moveWindow(-WINDOW_SIZE)">
                            <ChevronLeft aria-hidden="true" />
                        </Button>
                        <span
                            class="text-sm text-text-primary tabular-nums whitespace-nowrap"
                            data-testid="profitability-person-assignments-window">
                            {{ windowText }}
                        </span>
                        <Button
                            type="button"
                            variant="ghost"
                            size="icon"
                            class="h-8 w-8"
                            :aria-label="label('common.next_months')"
                            data-testid="profitability-person-assignments-next"
                            @click="moveWindow(WINDOW_SIZE)">
                            <ChevronRight aria-hidden="true" />
                        </Button>
                        <Button
                            v-if="!atCurrentWindow"
                            type="button"
                            variant="ghost"
                            size="sm"
                            data-testid="profitability-person-assignments-this-month"
                            @click="goToCurrentWindow">
                            {{ label('common.this_month') }}
                        </Button>
                        <LoadingSpinner
                            v-if="refetching"
                            class="h-4 w-4 m-0"
                            data-testid="profitability-person-assignments-refetching" />
                    </div>

                    <div
                        v-if="isPending"
                        class="min-h-[160px] flex items-center justify-center py-12"
                        data-testid="profitability-person-assignments-loading"
                        aria-busy="true">
                        <LoadingSpinner />
                    </div>
                    <div
                        v-else-if="isError || !payload"
                        class="flex flex-wrap items-center gap-3 text-sm text-text-secondary"
                        data-testid="profitability-person-assignments-error">
                        <span>{{ label('occupancy.person.load_error') }}</span>
                        <Button
                            type="button"
                            variant="ghost"
                            size="sm"
                            data-testid="profitability-person-assignments-retry"
                            @click="refetch()">
                            {{ label('common.try_again') }}
                        </Button>
                    </div>
                    <template v-else>
                        <div
                            v-if="isEmpty"
                            class="py-8 px-4 flex flex-col items-center text-center gap-1"
                            data-testid="profitability-person-assignments-empty">
                            <p class="text-base font-semibold text-text-primary">
                                {{ label('occupancy.person.empty_title') }}
                            </p>
                            <p class="text-sm text-text-secondary max-w-md">
                                {{ label('occupancy.person.empty_body') }}
                            </p>
                        </div>

                        <div v-else ref="grid" class="overflow-x-auto">
                            <div
                                role="table"
                                :aria-label="label('occupancy.person.title', { name: personName })"
                                class="grid min-w-full w-max lg:w-full"
                                :style="gridTemplate"
                                data-testid="profitability-person-assignments-table">
                                <div
                                    role="row"
                                    class="contents [&>*]:border-row-separator [&>*]:border-b [&>*]:bg-row-heading-background">
                                    <div
                                        role="columnheader"
                                        :class="[HEADER, 'sticky left-0 z-10']">
                                        {{ label('occupancy.person.columns.project') }}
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
                                        data-testid="profitability-person-assignments-month">
                                        <span class="block">{{ formatMonth(month) }}</span
                                        >{{ ' ' }}
                                        <span
                                            v-if="isCurrentMonth(month, currentMonth)"
                                            class="block text-xs font-normal text-text-secondary">
                                            {{ label('common.this_month_suffix') }}
                                        </span>
                                    </div>
                                    <div role="columnheader" :class="HEADER_NUMBER">
                                        {{ label('common.total') }}
                                    </div>
                                </div>

                                <div
                                    v-for="row in rows"
                                    :key="row.project_id"
                                    role="row"
                                    class="contents"
                                    data-testid="profitability-person-assignments-row"
                                    :data-project-id="row.project_id">
                                    <div role="cell" :class="ROW_HEAD">
                                        <span
                                            class="size-2.5 shrink-0 rounded-full"
                                            :style="{ backgroundColor: row.color || undefined }"
                                            aria-hidden="true" />
                                        <div class="min-w-0">
                                            <span
                                                class="block truncate text-base"
                                                :class="
                                                    isRemoved(row)
                                                        ? 'text-text-secondary line-through'
                                                        : 'text-text-primary'
                                                "
                                                :title="row.name"
                                                data-testid="profitability-person-assignments-name">
                                                {{ row.name }}
                                            </span>
                                            <span
                                                v-if="row.client_name"
                                                class="block truncate text-xs text-text-secondary">
                                                {{ row.client_name }}
                                            </span>
                                        </div>
                                        <Badge
                                            v-if="row.is_archived"
                                            class="shrink-0"
                                            data-testid="profitability-person-assignments-archived">
                                            {{ label('occupancy.person.archived') }}
                                        </Badge>
                                        <TooltipProvider
                                            v-if="row.can_edit && !isRemoved(row)"
                                            :delay-duration="300">
                                            <Tooltip>
                                                <TooltipTrigger as-child>
                                                    <Button
                                                        type="button"
                                                        variant="ghost"
                                                        size="icon"
                                                        class="ml-auto h-8 w-8 shrink-0"
                                                        :aria-label="
                                                            label('occupancy.person.remove_aria', {
                                                                project: row.name,
                                                                name: personName,
                                                            })
                                                        "
                                                        data-testid="profitability-person-assignments-remove"
                                                        @click="removeRow(row)">
                                                        <Trash2 aria-hidden="true" />
                                                    </Button>
                                                </TooltipTrigger>
                                                <TooltipContent>
                                                    <p>
                                                        {{
                                                            label('occupancy.person.remove_aria', {
                                                                project: row.name,
                                                                name: personName,
                                                            })
                                                        }}
                                                    </p>
                                                </TooltipContent>
                                            </Tooltip>
                                        </TooltipProvider>
                                    </div>
                                    <div
                                        v-for="month in months"
                                        :key="month"
                                        role="cell"
                                        :class="NUMBER_CELL"
                                        :data-month="month">
                                        <div
                                            v-if="isEditable(row, month)"
                                            class="flex flex-col items-end gap-1">
                                            <NumberField
                                                :model-value="inputValue(row, month)"
                                                :step="0.5"
                                                :min="0"
                                                @update:model-value="setCell(row, month, $event)">
                                                <NumberFieldContent>
                                                    <NumberFieldInput
                                                        class="w-24 text-right tabular-nums"
                                                        placeholder="0"
                                                        :aria-label="
                                                            label('occupancy.person.cell_aria', {
                                                                project: row.name,
                                                                month: formatMonth(month),
                                                            })
                                                        "
                                                        :aria-invalid="
                                                            errorOf(row, month) ? 'true' : undefined
                                                        "
                                                        data-testid="profitability-person-assignments-cell"
                                                        data-person-input
                                                        :data-person-month="month"
                                                        @focus="selectAll"
                                                        @keydown.enter="
                                                            focusBelow(month, $event)
                                                        " />
                                                </NumberFieldContent>
                                            </NumberField>
                                            <FieldError
                                                v-if="errorOf(row, month)"
                                                :class="['max-w-48 text-xs text-right', OVER_TONE]"
                                                data-testid="profitability-person-assignments-cell-error">
                                                {{ errorOf(row, month) }}
                                            </FieldError>
                                        </div>
                                        <span
                                            v-else
                                            :class="
                                                isPast(month) || !row.can_edit
                                                    ? 'text-text-secondary'
                                                    : ''
                                            "
                                            data-testid="profitability-person-assignments-value">
                                            {{
                                                displaySeconds(row, month) > 0
                                                    ? hours(displaySeconds(row, month))
                                                    : EMPTY
                                            }}
                                        </span>
                                    </div>
                                    <div role="cell" :class="[NUMBER_CELL, 'font-semibold']">
                                        {{ hours(rowTotal(row)) }}
                                    </div>
                                </div>

                                <div
                                    v-if="showOther"
                                    role="row"
                                    class="contents"
                                    data-testid="profitability-person-assignments-other-row">
                                    <div role="cell" :class="ROW_HEAD">
                                        <TooltipProvider :delay-duration="300">
                                            <Tooltip>
                                                <TooltipTrigger as-child>
                                                    <span
                                                        tabindex="0"
                                                        class="truncate text-base text-text-secondary">
                                                        {{
                                                            label('occupancy.person.other_projects')
                                                        }}
                                                    </span>
                                                </TooltipTrigger>
                                                <TooltipContent>
                                                    <p>
                                                        {{
                                                            label(
                                                                'occupancy.person.other_projects_tooltip'
                                                            )
                                                        }}
                                                    </p>
                                                </TooltipContent>
                                            </Tooltip>
                                        </TooltipProvider>
                                    </div>
                                    <div
                                        v-for="month in months"
                                        :key="month"
                                        role="cell"
                                        :class="[NUMBER_CELL, 'text-text-secondary']"
                                        :data-month="month">
                                        <span data-testid="profitability-person-assignments-value">
                                            {{
                                                (otherMonths[month] ?? 0) > 0
                                                    ? hours(otherMonths[month] ?? 0)
                                                    : EMPTY
                                            }}
                                        </span>
                                    </div>
                                    <div role="cell" :class="[NUMBER_CELL, 'font-semibold']">
                                        {{ hours(otherTotal) }}
                                    </div>
                                </div>

                                <div role="row" class="contents">
                                    <div role="rowheader" :class="FOOT_LABEL">
                                        {{ label('occupancy.person.rows.total') }}
                                    </div>
                                    <div
                                        v-for="cell in footCells"
                                        :key="cell.month"
                                        role="cell"
                                        :class="NUMBER_CELL"
                                        data-testid="profitability-person-assignments-total"
                                        :data-month="cell.month"
                                        :data-status="cell.status.kind">
                                        <div class="flex flex-col items-end gap-1">
                                            <span class="whitespace-nowrap">{{
                                                hours(cell.total)
                                            }}</span>
                                            <AllocationMeter
                                                v-if="
                                                    cell.available !== null &&
                                                    cell.status.kind !== 'no_minimum'
                                                "
                                                size="sm"
                                                :value="cell.total"
                                                :capacity="cell.available"
                                                :value-text="cell.meterText" />
                                            <span
                                                class="inline-flex items-center gap-1 text-xs"
                                                :class="
                                                    cell.status.kind === 'over'
                                                        ? [OVER_TONE, 'font-semibold']
                                                        : 'text-text-secondary'
                                                "
                                                data-testid="profitability-person-assignments-status">
                                                <OctagonAlert
                                                    v-if="cell.status.kind === 'over'"
                                                    class="size-3.5 shrink-0"
                                                    aria-hidden="true" />
                                                {{ cell.statusText }}
                                            </span>
                                        </div>
                                    </div>
                                    <div role="cell" :class="[NUMBER_CELL, 'font-semibold']">
                                        {{ hours(windowTotal) }}
                                    </div>
                                </div>
                                <div role="row" class="contents">
                                    <div role="rowheader" :class="FOOT_LABEL">
                                        {{ label('occupancy.person.rows.available') }}
                                    </div>
                                    <div
                                        v-for="cell in footCells"
                                        :key="cell.month"
                                        role="cell"
                                        :class="NUMBER_CELL"
                                        data-testid="profitability-person-assignments-available"
                                        :data-month="cell.month">
                                        <span
                                            v-if="cell.available === null"
                                            class="text-sm text-text-secondary">
                                            {{ cell.noAvailable }}
                                        </span>
                                        <span v-else>{{ hours(cell.available) }}</span>
                                    </div>
                                    <div role="cell" :class="CELL"></div>
                                </div>
                            </div>
                        </div>

                        <div v-if="isEditor" class="space-y-2">
                            <Combobox
                                :model-value="null"
                                :open="pickerOpen"
                                :ignore-filter="true"
                                data-testid="profitability-person-assignments-add-project"
                                @update:open="setPickerOpen"
                                @update:model-value="addProject">
                                <ComboboxAnchor class="w-auto">
                                    <ComboboxTrigger as-child>
                                        <!-- aria-label replaces Reka's hardcoded "Show popup" name -->
                                        <Button
                                            type="button"
                                            variant="input"
                                            class="gap-2 font-normal"
                                            :aria-label="label('occupancy.person.add_project')"
                                            data-testid="profitability-person-assignments-add-project-trigger">
                                            <UserPlus aria-hidden="true" />
                                            {{ label('occupancy.person.add_project') }}
                                        </Button>
                                    </ComboboxTrigger>
                                </ComboboxAnchor>
                                <ComboboxList>
                                    <ComboboxInput
                                        v-model="search"
                                        :display-value="emptySearch"
                                        auto-focus
                                        :aria-label="label('occupancy.person.search_projects')"
                                        :placeholder="label('occupancy.person.search_projects')" />
                                    <ComboboxViewport class="p-1 max-h-72">
                                        <ComboboxItem
                                            v-for="project in pickerOptions"
                                            :key="project.project_id"
                                            :value="project.project_id"
                                            :text-value="project.name"
                                            :data-project-id="project.project_id"
                                            data-testid="profitability-person-assignments-project-option">
                                            <span class="min-w-0 flex-1 truncate">
                                                {{ project.name }}
                                                <span
                                                    v-if="project.client_name"
                                                    class="text-xs text-text-secondary">
                                                    {{ project.client_name }}
                                                </span>
                                            </span>
                                            <Badge v-if="project.is_archived" class="shrink-0">
                                                {{ label('occupancy.person.archived') }}
                                            </Badge>
                                        </ComboboxItem>
                                        <p
                                            v-if="pickerOptions.length === 0"
                                            class="px-2 py-1.5 text-sm text-text-secondary"
                                            data-testid="profitability-person-assignments-picker-empty">
                                            {{ label('occupancy.person.picker_empty') }}
                                        </p>
                                    </ComboboxViewport>
                                </ComboboxList>
                            </Combobox>
                            <p class="text-xs text-text-secondary">
                                {{ label('occupancy.person.remove_helper') }}
                            </p>
                        </div>

                        <p
                            v-if="hasReadOnlyRow"
                            class="text-xs text-text-secondary"
                            data-testid="profitability-person-assignments-read-only-note">
                            {{ label('occupancy.person.read_only_note') }}
                        </p>
                        <p
                            v-if="hasPastMonth"
                            class="text-xs text-text-secondary"
                            data-testid="profitability-person-assignments-past-note">
                            {{ label('assignments.past_note') }}
                        </p>
                    </template>
                </div>

                <DialogFooter
                    class="flex flex-wrap items-center gap-2 px-4 lg:px-6 py-4 border-t border-card-background-separator">
                    <p
                        class="mr-auto text-sm tabular-nums"
                        :class="hasCellErrors ? OVER_TONE : 'text-text-secondary'"
                        aria-live="polite"
                        data-testid="profitability-person-assignments-unsaved">
                        {{
                            hasCellErrors
                                ? label('assignments.save_disabled_reason')
                                : label('assignments.unsaved', { n: unsaved })
                        }}
                    </p>
                    <p
                        v-if="generalError"
                        role="alert"
                        :class="['w-full text-xs', OVER_TONE]"
                        data-testid="profitability-person-assignments-general-error">
                        {{ generalError }}
                    </p>
                    <SecondaryButton
                        :disabled="unsaved === 0"
                        data-testid="profitability-person-assignments-discard"
                        @click="discard">
                        {{ label('common.discard_changes') }}
                    </SecondaryButton>
                    <PrimaryButton
                        type="button"
                        :loading="saving"
                        :disabled="!canSave"
                        data-testid="profitability-person-assignments-save"
                        @click="save">
                        {{ label('assignments.save') }}
                    </PrimaryButton>
                </DialogFooter>
            </div>
        </DialogContent>
    </Dialog>
</template>
