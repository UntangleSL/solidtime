<script setup lang="ts">
import { computed, nextTick, ref, watch, type ComponentPublicInstance } from 'vue';
import {
    ChevronLeft,
    ChevronRight,
    CircleCheck,
    Info,
    OctagonAlert,
    Pencil,
    Trash2,
    TriangleAlert,
    UserPlus,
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
import Card from '@/Components/Common/Card.vue';
import { useNotificationsStore } from '@/utils/notification';
import { useOrganizationQuery } from '@/utils/useOrganizationQuery';
import { getCurrentOrganizationId } from '@/utils/useUser';
import { formatHours, formatHoursNumber, formatMonth } from './format';
import { readQueryParam, replaceQueryParam, t, useProfitabilityProps } from './labels';
import {
    isCurrentMonth,
    isPastMonth,
    monthKey,
    shiftWindow,
    WINDOW_SIZE,
    windowLabel,
} from './monthWindow';
import ProjectMonthReview from './ProjectMonthReview.vue';
import {
    cellErrorsFrom422,
    isNotFound,
    useProjectAssignmentsQuery,
    useSaveAssignments,
    type AssignmentCandidate,
    type CandidateMonth,
} from './assignmentsApi';
import {
    cellError,
    cellKey,
    changedCells,
    freeSeconds,
    monthTotals,
    planCheck,
    rowTotal,
    unsavedCount,
    type CellEdit,
    type PlanCheckStatus,
} from './assignmentsMath';
import { hoursFromSeconds, secondsFromHours } from './contractsApi';
import { useInvalidateProfitability } from './settingsApi';

// Team assignments card on the project page (PEOP-01, PEOP-02, UI-SPEC "Surface 1"). It exists only
// when the server shares `project.assignments_url` (project managers of the project, Owner, Admin,
// D-03) and the endpoint answers; a 404 renders nothing. Hours only: no money is ever shown. "This
// month" and "past" come from the server's `meta.current_month`, never from the browser clock.
//
// Edit mode (UI-D14, UI-D17, UI-D26): current and future months become inputs in place, past months
// stay read-only. Typed values live in `edits` (keyed by person and month), apart from the query
// data, so moving the window or a background refetch never overwrites them. A raised cell above the
// person's free hours blocks Save (D-04); the plan check never does (D-02). The server repeats the
// rule and its 422 messages replace the browser's per cell.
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

function hoursNumber(seconds: number): string {
    return formatHoursNumber(Math.abs(seconds), numberFormat.value);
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

function isPast(month: string): boolean {
    return currentMonth.value !== '' && isPastMonth(month, currentMonth.value);
}

// ---- Edit state -------------------------------------------------------------------------------

const editing = ref(false);
const edits = ref<Record<string, CellEdit>>({});
const serverErrors = ref<Record<string, string>>({});
const generalError = ref<string | null>(null);
// People added from the picker in this edit (D-01: members only) and people marked for removal
// (D-14: clears their hours from the current month on; past months stay).
const added = ref<{ member_id: string; name: string }[]>([]);
const removed = ref<string[]>([]);
const pickerOpen = ref(false);
const search = ref('');

// Availability per person and month as last loaded, kept across window moves so a typed cell in a
// month that is no longer visible still counts for the Save gate.
const availability = ref<Record<string, CandidateMonth>>({});
const names = ref<Record<string, string>>({});

watch(
    payload,
    (current) => {
        if (!current) return;
        const nextAvailability = { ...availability.value };
        const nextNames = { ...names.value };
        for (const candidate of current.data.candidates) {
            nextNames[candidate.member_id] = candidate.name;
            for (const [month, entry] of Object.entries(candidate.months)) {
                nextAvailability[cellKey(candidate.member_id, month)] = entry;
            }
        }
        for (const person of current.data.people) nextNames[person.member_id] = person.name;
        availability.value = nextAvailability;
        names.value = nextNames;
    },
    { immediate: true }
);

interface GridRow {
    member_id: string;
    name: string;
    is_placeholder: boolean;
    /** This project's seconds per window month as loaded. */
    loaded: Record<string, number>;
}

const rows = computed<GridRow[]>(() => {
    const people: GridRow[] = (payload.value?.data.people ?? []).map((person) => ({
        member_id: person.member_id,
        name: person.name,
        is_placeholder: person.is_placeholder,
        loaded: person.months,
    }));
    const known = new Set(people.map((person) => person.member_id));
    const extra = added.value
        .filter((person) => !known.has(person.member_id))
        .map((person) => ({ ...person, is_placeholder: false, loaded: {} }));
    return [...people, ...extra];
});

function isRemoved(row: GridRow): boolean {
    return removed.value.includes(row.member_id);
}

const isEmpty = computed(() => rows.value.length === 0 && !editing.value);

function loadedSeconds(row: GridRow, month: string): number {
    return row.loaded[month] ?? 0;
}

/** What the grid shows: cleared for a removed person from this month on, else typed, else loaded. */
function displaySeconds(row: GridRow, month: string): number {
    if (isRemoved(row) && !isPast(month)) return 0;
    const edit = edits.value[cellKey(row.member_id, month)];
    return edit ? edit.value : loadedSeconds(row, month);
}

function isEditable(row: GridRow, month: string): boolean {
    return editing.value && !row.is_placeholder && !isRemoved(row) && !isPast(month);
}

function shownMonths(row: GridRow): Record<string, number> {
    const shown: Record<string, number> = {};
    for (const month of months.value) shown[month] = displaySeconds(row, month);
    return shown;
}

function personTotal(row: GridRow): number {
    return rowTotal(shownMonths(row), months.value);
}

function setCell(row: GridRow, month: string, value: number | null | undefined) {
    const key = cellKey(row.member_id, month);
    const seconds = Math.max(0, secondsFromHours(value) ?? 0);
    const existing = edits.value[key];
    edits.value = {
        ...edits.value,
        [key]: {
            member_id: row.member_id,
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

function inputValue(row: GridRow, month: string): number | null {
    const seconds = displaySeconds(row, month);
    return seconds > 0 ? hoursFromSeconds(seconds) : null;
}

function availabilityOf(memberId: string, month: string): CandidateMonth {
    return (
        availability.value[cellKey(memberId, month)] ?? {
            available_seconds: null,
            no_minimum: false,
            assigned_elsewhere_seconds: 0,
        }
    );
}

/**
 * The live free-hours caption under an input: "{n} h free" or, below zero, "{n} h over". A person without
 * minimum hours has no limit, and the caption says so instead.
 */
function freeCaption(row: GridRow, month: string): { over: boolean; text: string } {
    const info = availabilityOf(row.member_id, month);
    const free = freeSeconds(
        info.available_seconds,
        info.assigned_elsewhere_seconds,
        displaySeconds(row, month),
        info.no_minimum
    );
    if (free === null) return { over: false, text: label('common.no_minimum') };
    return free < 0
        ? { over: true, text: label('assignments.over', { n: hoursNumber(free) }) }
        : { over: false, text: label('assignments.free', { n: hoursNumber(free) }) };
}

// Browser errors of every typed cell, visible or not (D-04: only raised cells can be blocked).
const clientErrors = computed<Record<string, string>>(() => {
    const errors: Record<string, string> = {};
    for (const [key, edit] of Object.entries(edits.value)) {
        if (removed.value.includes(edit.member_id)) continue;
        const info = availabilityOf(edit.member_id, edit.month);
        const problem = cellError({
            existing: edit.original,
            typed: edit.value,
            available: info.available_seconds,
            elsewhere: info.assigned_elsewhere_seconds,
            noMinimum: info.no_minimum,
        });
        if (problem === null) continue;
        const params = {
            name: names.value[edit.member_id] ?? '',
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

function errorOf(row: GridRow, month: string): string | null {
    const key = cellKey(row.member_id, month);
    return serverErrors.value[key] ?? clientErrors.value[key] ?? null;
}

const changed = computed(() => changedCells(edits.value, removed.value));
const unsaved = computed(() => unsavedCount(changed.value, removed.value));
const hasCellErrors = computed(
    () => Object.keys(clientErrors.value).length > 0 || Object.keys(serverErrors.value).length > 0
);

const { addNotification } = useNotificationsStore();
const invalidate = useInvalidateProfitability();
const { mutateAsync, isPending: saving } = useSaveAssignments();

const canSave = computed(
    () => editing.value && unsaved.value > 0 && !hasCellErrors.value && !saving.value
);

const editButton = ref<ComponentPublicInstance | null>(null);

function focusEditButton() {
    void nextTick(() => {
        const element = editButton.value?.$el;
        if (element instanceof HTMLElement) element.focus();
    });
}

function resetEdits() {
    edits.value = {};
    serverErrors.value = {};
    generalError.value = null;
    added.value = [];
    removed.value = [];
    pickerOpen.value = false;
}

function startEditing(openPicker = false) {
    resetEdits();
    editing.value = true;
    pickerOpen.value = openPicker;
}

// ---- Add and remove people ---------------------------------------------------------------------

function setPickerOpen(value: boolean) {
    if (value) search.value = '';
    pickerOpen.value = value;
}

function emptySearch() {
    return '';
}

// Members not yet in the grid; placeholders are never offered (D-01), even if one were listed.
const pickerOptions = computed<AssignmentCandidate[]>(() => {
    const inGrid = new Set(rows.value.map((row) => row.member_id));
    const query = search.value.trim().toLowerCase();
    return (payload.value?.data.candidates ?? []).filter(
        (candidate) =>
            !inGrid.has(candidate.member_id) &&
            (query === '' || candidate.name.toLowerCase().includes(query))
    );
});

const grid = ref<HTMLElement | null>(null);

function rowInputs(memberId: string): HTMLInputElement[] {
    return Array.from(
        grid.value?.querySelectorAll<HTMLInputElement>('input[data-assign-input]') ?? []
    ).filter(
        (input) => input.closest('[data-member-id]')?.getAttribute('data-member-id') === memberId
    );
}

function addPerson(value: unknown) {
    if (typeof value !== 'string') return;
    const candidate = pickerOptions.value.find((option) => option.member_id === value);
    pickerOpen.value = false;
    if (!candidate) return;
    added.value = [...added.value, { member_id: candidate.member_id, name: candidate.name }];
    void nextTick(() => rowInputs(candidate.member_id)[0]?.focus());
}

function dropEditsOf(memberId: string) {
    const keep = (key: string) => !key.startsWith(`${memberId}|`);
    edits.value = Object.fromEntries(Object.entries(edits.value).filter(([key]) => keep(key)));
    serverErrors.value = Object.fromEntries(
        Object.entries(serverErrors.value).filter(([key]) => keep(key))
    );
}

// A pending edit, not a delete: no confirmation, Discard restores (UI-SPEC "Remove person").
function removePerson(row: GridRow) {
    if (added.value.some((person) => person.member_id === row.member_id)) {
        added.value = added.value.filter((person) => person.member_id !== row.member_id);
        dropEditsOf(row.member_id);
        return;
    }
    if (!isRemoved(row)) removed.value = [...removed.value, row.member_id];
}

function discard() {
    resetEdits();
    editing.value = false;
    focusEditButton();
}

async function save() {
    const url = assignmentsUrl.value;
    if (!canSave.value || url === null) return;
    const cells = changed.value;
    generalError.value = null;
    try {
        await mutateAsync({ url, body: { cells, removed_member_ids: [...removed.value] } });
    } catch (failure) {
        const errors = cellErrorsFrom422(failure, cells);
        if (errors === null) {
            addNotification('error', label('common.save_error'));
        } else {
            serverErrors.value = errors.cells;
            generalError.value = errors.general;
        }
        return;
    }
    addNotification('success', label('assignments.saved'));
    // The grid leaves edit mode once the fresh figures are in, so the saved values never flicker.
    await invalidate();
    resetEdits();
    editing.value = false;
    focusEditButton();
}

function selectAll(event: FocusEvent) {
    const target = event.target;
    if (target instanceof HTMLInputElement) target.select();
}

// Enter moves to the same month in the next row that has an input (spreadsheet behaviour).
function focusBelow(month: string, event: KeyboardEvent) {
    const inputs = Array.from(
        grid.value?.querySelectorAll<HTMLInputElement>(
            `input[data-assign-input][data-assign-month="${month}"]`
        ) ?? []
    );
    const index = inputs.findIndex((input) => input === event.target);
    const next = index >= 0 ? inputs[index + 1] : undefined;
    if (!next) return;
    event.preventDefault();
    next.focus();
}

// ---- Foot rows --------------------------------------------------------------------------------

const assignedByMonth = computed<Record<string, number>>(() =>
    monthTotals(rows.value.map(shownMonths), months.value)
);

const assignedTotal = computed(() => rowTotal(assignedByMonth.value, months.value));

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

// Plan check per month (D-02): a difference is a warning and never blocks saving.
const CHECK_STYLE: Record<PlanCheckStatus, { icon: typeof Info; tone: string }> = {
    match: { icon: CircleCheck, tone: 'text-green-800 dark:text-green-400' },
    under: { icon: TriangleAlert, tone: 'text-amber-800 dark:text-amber-400' },
    over: { icon: TriangleAlert, tone: 'text-amber-800 dark:text-amber-400' },
    no_plan: { icon: Info, tone: 'text-text-secondary' },
};

const checks = computed(() =>
    months.value.map((month) => {
        const check = planCheck(assignedByMonth.value[month] ?? 0, plannedOf(month));
        return {
            month,
            status: check.status,
            text: label(`assignments.check.${check.status}`, { n: hoursNumber(check.seconds) }),
            ...CHECK_STYLE[check.status],
        };
    })
);

const hasPastMonth = computed(() => months.value.some(isPast));

const EMPTY = '—';
const OVER_TONE = 'text-red-700 dark:text-red-400';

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
                        v-if="canEdit && !editing"
                        ref="editButton"
                        :icon="Pencil"
                        data-testid="profitability-assignments-edit"
                        @click="startEditing()">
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
                    data-testid="profitability-assignments-assign-people"
                    @click="startEditing(true)">
                    {{ label('assignments.assign_people') }}
                </PrimaryButton>
            </div>
            <div v-else class="p-4 sm:p-6 space-y-4">
                <div ref="grid" class="overflow-x-auto">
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
                            v-for="row in rows"
                            :key="row.member_id"
                            role="row"
                            class="contents"
                            data-testid="profitability-assignments-row"
                            :data-member-id="row.member_id">
                            <div
                                role="cell"
                                :class="[
                                    CELL,
                                    'sticky left-0 z-10 bg-card-background flex items-center gap-2',
                                ]">
                                <span
                                    class="truncate text-base"
                                    :class="
                                        isRemoved(row)
                                            ? 'text-text-secondary line-through'
                                            : 'text-text-primary'
                                    "
                                    :title="row.name">
                                    {{ row.name }}
                                </span>
                                <Badge
                                    v-if="row.is_placeholder"
                                    class="shrink-0"
                                    data-testid="profitability-assignments-former">
                                    {{ label('common.former_member') }}
                                </Badge>
                                <TooltipProvider
                                    v-if="editing && !isRemoved(row)"
                                    :delay-duration="300">
                                    <Tooltip>
                                        <TooltipTrigger as-child>
                                            <Button
                                                type="button"
                                                variant="ghost"
                                                size="icon"
                                                class="ml-auto h-8 w-8 shrink-0"
                                                :aria-label="
                                                    label('assignments.remove_aria', {
                                                        name: row.name,
                                                    })
                                                "
                                                data-testid="profitability-assignments-remove"
                                                @click="removePerson(row)">
                                                <Trash2 aria-hidden="true" />
                                            </Button>
                                        </TooltipTrigger>
                                        <TooltipContent>
                                            <p>
                                                {{
                                                    label('assignments.remove_aria', {
                                                        name: row.name,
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
                                                    label('assignments.cell_aria', {
                                                        name: row.name,
                                                        month: formatMonth(month),
                                                    })
                                                "
                                                :aria-invalid="
                                                    errorOf(row, month) ? 'true' : undefined
                                                "
                                                data-testid="profitability-assignments-cell"
                                                data-assign-input
                                                :data-assign-month="month"
                                                @focus="selectAll"
                                                @keydown.enter="focusBelow(month, $event)" />
                                        </NumberFieldContent>
                                    </NumberField>
                                    <span
                                        class="inline-flex items-center gap-1 text-xs"
                                        :class="
                                            freeCaption(row, month).over
                                                ? OVER_TONE
                                                : 'text-text-secondary'
                                        "
                                        :data-over="freeCaption(row, month).over"
                                        data-testid="profitability-assignments-free">
                                        <OctagonAlert
                                            v-if="freeCaption(row, month).over"
                                            class="size-3.5 shrink-0"
                                            aria-hidden="true" />
                                        {{ freeCaption(row, month).text }}
                                    </span>
                                    <FieldError
                                        v-if="errorOf(row, month)"
                                        :class="['max-w-48 text-xs text-right', OVER_TONE]"
                                        data-testid="profitability-assignments-cell-error">
                                        {{ errorOf(row, month) }}
                                    </FieldError>
                                </div>
                                <span
                                    v-else
                                    :class="editing && isPast(month) ? 'text-text-secondary' : ''"
                                    data-testid="profitability-assignments-value">
                                    {{
                                        displaySeconds(row, month) > 0
                                            ? hours(displaySeconds(row, month))
                                            : EMPTY
                                    }}
                                </span>
                            </div>
                            <div role="cell" :class="[NUMBER_CELL, 'font-semibold']">
                                {{ hours(personTotal(row)) }}
                            </div>
                        </div>

                        <div v-if="editing" role="row" class="contents">
                            <div
                                role="cell"
                                :class="[CELL, 'col-span-full space-y-2']"
                                data-testid="profitability-assignments-picker">
                                <Combobox
                                    :model-value="null"
                                    :open="pickerOpen"
                                    :ignore-filter="true"
                                    data-testid="profitability-assignments-add-person"
                                    @update:open="setPickerOpen"
                                    @update:model-value="addPerson">
                                    <ComboboxAnchor class="w-auto">
                                        <ComboboxTrigger as-child>
                                            <!-- aria-label replaces Reka's hardcoded "Show popup" name -->
                                            <Button
                                                type="button"
                                                variant="input"
                                                class="gap-2 font-normal"
                                                :aria-label="label('assignments.add_person')">
                                                <UserPlus aria-hidden="true" />
                                                {{ label('assignments.add_person') }}
                                            </Button>
                                        </ComboboxTrigger>
                                    </ComboboxAnchor>
                                    <ComboboxList>
                                        <ComboboxInput
                                            v-model="search"
                                            :display-value="emptySearch"
                                            auto-focus
                                            :aria-label="label('assignments.search_people')"
                                            :placeholder="label('assignments.search_people')" />
                                        <ComboboxViewport class="p-1 max-h-72">
                                            <ComboboxItem
                                                v-for="candidate in pickerOptions"
                                                :key="candidate.member_id"
                                                :value="candidate.member_id"
                                                :text-value="candidate.name"
                                                data-testid="profitability-assignments-person-option">
                                                <span class="min-w-0 truncate">{{
                                                    candidate.name
                                                }}</span>
                                            </ComboboxItem>
                                            <p
                                                v-if="pickerOptions.length === 0"
                                                class="px-2 py-1.5 text-sm text-text-secondary"
                                                data-testid="profitability-assignments-picker-empty">
                                                {{ label('assignments.picker_empty') }}
                                            </p>
                                        </ComboboxViewport>
                                    </ComboboxList>
                                </Combobox>
                                <p
                                    class="text-xs text-text-secondary"
                                    data-testid="profitability-assignments-remove-helper">
                                    {{ label('assignments.remove_helper') }}
                                </p>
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
                    v-if="editing && hasPastMonth"
                    class="text-xs text-text-secondary"
                    data-testid="profitability-assignments-past-note">
                    {{ label('assignments.past_note') }}
                </p>
                <p
                    class="text-xs text-text-secondary"
                    data-testid="profitability-assignments-caption">
                    {{ label('assignments.plan_caption') }}
                </p>
                <div
                    v-if="editing"
                    class="flex flex-wrap items-center gap-2 border-t border-card-background-separator pt-4"
                    data-testid="profitability-assignments-footer">
                    <p
                        class="mr-auto text-sm tabular-nums"
                        :class="hasCellErrors ? OVER_TONE : 'text-text-secondary'"
                        aria-live="polite"
                        data-testid="profitability-assignments-status">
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
                        data-testid="profitability-assignments-general-error">
                        {{ generalError }}
                    </p>
                    <SecondaryButton
                        data-testid="profitability-assignments-discard"
                        @click="discard">
                        {{ label('common.discard_changes') }}
                    </SecondaryButton>
                    <PrimaryButton
                        type="button"
                        :loading="saving"
                        :disabled="!canSave"
                        data-testid="profitability-assignments-save"
                        @click="save">
                        {{ label('assignments.save') }}
                    </PrimaryButton>
                </div>
            </div>
        </Card>
        <!-- Actual hours, also while editing: they are what the manager rebalances from -->
        <ProjectMonthReview :project-id="projectId" />
    </MainContainer>
</template>
