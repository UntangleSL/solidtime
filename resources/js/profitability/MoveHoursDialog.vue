<script setup lang="ts">
import { computed, nextTick, ref, useId, watch } from 'vue';
import dayjs from 'dayjs';
import { Check, ChevronDown, CircleCheck } from '@lucide/vue';
import DialogModal from '@/packages/ui/src/DialogModal.vue';
import LoadingSpinner from '@/packages/ui/src/LoadingSpinner.vue';
import Checkbox from '@/packages/ui/src/Input/Checkbox.vue';
import Button from '@/packages/ui/src/Buttons/Button.vue';
import PrimaryButton from '@/packages/ui/src/Buttons/PrimaryButton.vue';
import SecondaryButton from '@/packages/ui/src/Buttons/SecondaryButton.vue';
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
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/packages/ui/src/select';
import { useNotificationsStore } from '@/utils/notification';
import { useOrganizationQuery } from '@/utils/useOrganizationQuery';
import { getCurrentOrganizationId } from '@/utils/useUser';
import {
    formatDeadline,
    useMonthEntriesQuery,
    useMoveHours,
    type MoveEntry,
    type MoveHoursBody,
} from './closingApi';
import { movePreview, partSeconds, showsHours } from './closingMath';
import { formatHours, formatMonth } from './format';
import { t, useWorkPlanningProps } from './labels';
import { firstValidationMessage } from './settingsApi';

// "Move hours" (UI-SPEC Surface 2, P-03, UI-D33): during the review a person moves their own closed
// entries to another project, seeing each project before and after and their unchanged total first.
// One request moves all selected entries or none; part of an entry only with exactly one selected,
// and tasks only when the target has them. No confirmation and no reason: until the review ends they
// can be moved back. The server recomputes everything; the figures here are display only.
const props = defineProps<{
    show: boolean;
    /** `YYYY-MM-01`. */
    month: string;
}>();

const emit = defineEmits<{ close: [] }>();

const workPlanning = useWorkPlanningProps();

function label(path: string, params?: Record<string, string | number>): string {
    return t(workPlanning.value.labels ?? null, `my_assignments.${path}`, params);
}

const { organization } = useOrganizationQuery(getCurrentOrganizationId() ?? '');

function hours(seconds: number): string {
    return formatHours(seconds, organization.value?.number_format ?? null);
}

const query = useMonthEntriesQuery(
    () => props.month,
    () => props.show
);
const data = computed(() => query.data.value ?? null);
const failed = computed(() => query.isError.value);
// Entries of an earlier opening are never shown: wait for this dialog's own answer.
const loading = computed(
    () => !failed.value && (!query.isFetchedAfterMount.value || data.value === null)
);
const ready = computed(() => !loading.value && !failed.value);
const entries = computed(() => data.value?.entries ?? []);
const targets = computed(() => data.value?.targets ?? []);
const empty = computed(() => ready.value && entries.value.length === 0);
const monthName = computed(() => formatMonth(props.month));

// "From project" narrows the list; the values that are not project ids can never be one.
const ALL = 'all';
const NO_PROJECT = 'none';
const fromProject = ref(ALL);

const fromOptions = computed(() => {
    const names = new Map<string, string>();
    for (const entry of entries.value) {
        if (entry.project !== null) names.set(entry.project.id, entry.project.name);
    }
    const options = Array.from(names, ([value, name]) => ({ value, name })).sort((a, b) =>
        a.name.localeCompare(b.name)
    );
    if (entries.value.some((entry) => entry.project === null)) {
        options.push({ value: NO_PROJECT, name: label('move.no_project') });
    }
    return [{ value: ALL, name: label('move.all_projects') }, ...options];
});

const shown = computed(() => {
    if (fromProject.value === ALL) return entries.value;
    return entries.value.filter((entry) => (entry.project?.id ?? NO_PROJECT) === fromProject.value);
});

const selection = ref<ReadonlySet<string>>(new Set());
// Only shown entries count as selected, so nothing hidden is ever moved.
const selected = computed(() => shown.value.filter((entry) => selection.value.has(entry.id)));
const selectedSeconds = computed(() =>
    selected.value.reduce((sum, entry) => sum + entry.seconds, 0)
);
const allSelected = computed(
    () => shown.value.length > 0 && selected.value.length === shown.value.length
);
const partlySelected = computed(() => selected.value.length > 0 && !allSelected.value);

const serverError = ref<string | null>(null);

function toggle(id: string, checked: boolean) {
    const next = new Set(selection.value);
    if (checked) next.add(id);
    else next.delete(id);
    selection.value = next;
    serverError.value = null;
}

function toggleShown(checked: boolean) {
    selection.value = new Set(checked ? shown.value.map((entry) => entry.id) : []);
    serverError.value = null;
}

function chooseFrom(value: unknown) {
    if (typeof value !== 'string' || value === fromProject.value) return;
    fromProject.value = value;
    selection.value = new Set();
    serverError.value = null;
}

const fromName = computed(
    () => fromOptions.value.find((option) => option.value === fromProject.value)?.name
);

// A project whose last entry moved away is no longer an option.
watch(fromOptions, () => {
    if (fromName.value !== undefined) return;
    fromProject.value = ALL;
    selection.value = new Set();
});

const targetId = ref<string | null>(null);
const target = computed(
    () => targets.value.find((project) => project.id === targetId.value) ?? null
);
const targetOpen = ref(false);
const search = ref('');

function setTargetOpen(value: boolean) {
    if (value) search.value = '';
    targetOpen.value = value;
}

function emptySearch() {
    return '';
}

const options = computed(() => {
    const term = search.value.trim().toLowerCase();
    if (term === '') return targets.value;
    return targets.value.filter((project) => project.name.toLowerCase().includes(term));
});

// Tasks belong to their project: another target starts again without one.
const NO_TASK = 'none';
const taskId = ref(NO_TASK);
const tasks = computed(() => target.value?.tasks ?? []);
const task = computed(() => tasks.value.find((option) => option.id === taskId.value) ?? null);

function chooseTarget(value: unknown) {
    if (typeof value !== 'string') return;
    if (value !== targetId.value) taskId.value = NO_TASK;
    targetId.value = value;
    targetOpen.value = false;
    serverError.value = null;
}

function chooseTask(value: unknown) {
    if (typeof value !== 'string') return;
    taskId.value = value;
    serverError.value = null;
}

// "Hours to move" (P-06): only for exactly one selected entry with more than the smallest part.
const MIN_PART_HOURS = 0.25;
const single = computed(() => {
    const entry = selected.value.length === 1 ? selected.value[0] : undefined;
    return entry !== undefined && entry.seconds > MIN_PART_HOURS * 3600 ? entry : null;
});
// null while untouched (the field shows the whole entry), undefined once emptied.
const typedHours = ref<number | null | undefined>(null);
watch(
    () => single.value?.id,
    () => (typedHours.value = null)
);
const fieldHours = computed(() => {
    if (typedHours.value !== null) return typedHours.value;
    return single.value === null ? undefined : single.value.seconds / 3600;
});

function typeHours(value: number | undefined) {
    typedHours.value = value;
    serverError.value = null;
}

// The seconds to send, null to move whole entries.
const part = computed(() => {
    const entry = single.value;
    if (entry === null || typedHours.value === undefined) return null;
    return partSeconds(typedHours.value, entry.seconds);
});
const partError = computed(() => {
    const entry = single.value;
    if (entry === null) return null;
    const outside =
        typedHours.value === undefined ||
        (part.value !== null && (part.value < MIN_PART_HOURS * 3600 || part.value > entry.seconds));
    return outside ? label('move.errors.part_range', { h: hours(entry.seconds) }) : null;
});

const preview = computed(() => {
    const month = data.value;
    if (month === null || target.value === null || selected.value.length === 0) return null;
    if (partError.value !== null) return null;
    return movePreview({
        entries: entries.value,
        selectedIds: selected.value.map((entry) => entry.id),
        seconds: part.value,
        targetId: target.value.id,
        recorded: month.recorded_seconds,
        available: month.available_seconds,
        logged: month.logged_seconds,
    });
});

function projectName(id: string): string {
    const source = entries.value.find((entry) => entry.project?.id === id)?.project;
    return source?.name ?? targets.value.find((project) => project.id === id)?.name ?? '';
}

const resultRows = computed(() =>
    (preview.value?.projects ?? []).map((row) => ({
        id: row.id,
        name: projectName(row.id),
        before: hours(row.before),
        after: hours(row.after),
    }))
);
const missingRow = computed(() => {
    const missing = preview.value?.missing ?? null;
    if (missing === null || !showsHours(missing.before - missing.after)) return null;
    return { before: hours(missing.before), after: hours(missing.after) };
});

const rows = computed(() =>
    shown.value.map((entry: MoveEntry) => ({
        id: entry.id,
        date: dayjs(entry.date).format('ddd D MMM'),
        project: entry.project?.name ?? label('move.no_project'),
        color: entry.project?.color ?? null,
        description: entry.description || label('close.no_description'),
        hours: hours(entry.seconds),
    }))
);

// Why "Move hours" can not be pressed, as visible text linked to the button.
const reason = computed(() => {
    if (!ready.value || empty.value) return null;
    const project = target.value;
    if (selected.value.length === 0 || project === null) return label('move.not_ready');
    if (selected.value.some((entry) => entry.project?.id === project.id)) {
        return label('move.same_project', { project: project.name });
    }
    return null;
});

const moveHours = useMoveHours();
// From the click until the refetched list has arrived: a partial move sent twice would move twice.
const moving = ref(false);
const canMove = computed(
    () =>
        ready.value &&
        !empty.value &&
        !query.isFetching.value &&
        !moving.value &&
        reason.value === null &&
        partError.value === null
);

const root = ref<HTMLElement | null>(null);
const toId = useId();
const toValueId = useId();
const reasonId = useId();
const partId = useId();
const partHelperId = useId();
const partErrorId = useId();

// The visible text that says why the button is disabled.
const describedBy = computed(() => {
    if (reason.value !== null) return reasonId;
    return partError.value !== null ? partErrorId : undefined;
});

function toast(type: 'success' | 'error', message: string) {
    useNotificationsStore().addNotification(type, message);
}

/** The message of a refusal (422, or 400 for a domain rule), null for anything else. */
function refusal(error: unknown): string | null {
    const message = firstValidationMessage(error, [
        'month',
        'seconds',
        'project_id',
        'task_id',
        'entry_ids',
    ]);
    if (message !== null) return message;
    const response = (error as { response?: { status?: number; data?: { message?: unknown } } })
        .response;
    return response?.status === 400 && typeof response.data?.message === 'string'
        ? response.data.message
        : null;
}

async function confirm() {
    const project = target.value;
    if (project === null || !canMove.value) return;
    const body: MoveHoursBody = {
        entry_ids: selected.value.map((entry) => entry.id),
        project_id: project.id,
    };
    if (task.value !== null) body.task_id = task.value.id;
    if (part.value !== null) body.seconds = part.value;
    const moved = part.value ?? selectedSeconds.value;
    serverError.value = null;
    moving.value = true;
    try {
        await moveHours.mutateAsync({ month: props.month, body });
    } catch (error) {
        const message = refusal(error);
        if (message === null) toast('error', label('move.save_error'));
        else serverError.value = message;
        moving.value = false;
        return;
    }
    selection.value = new Set();
    targetId.value = null;
    taskId.value = NO_TASK;
    typedHours.value = null;
    moving.value = false;
    toast('success', label('move.moved', { h: hours(moved), project: project.name }));
    await nextTick();
    root.value
        ?.querySelector<HTMLButtonElement>('[data-testid="profitability-move-hours-from"]')
        ?.focus();
}

function dismiss() {
    if (!moving.value) emit('close');
}

const CELL = 'py-1 pl-4 text-right whitespace-nowrap';
</script>

<template>
    <DialogModal :show="show" max-width="2xl" :closeable="!moving" @close="dismiss">
        <template #title>
            {{ label('move.title', { month: monthName }) }}
        </template>
        <template #content>
            <div ref="root" class="space-y-4" data-testid="profitability-move-hours-dialog">
                <div
                    v-if="loading"
                    class="flex justify-center py-12"
                    aria-busy="true"
                    data-testid="profitability-move-hours-loading">
                    <LoadingSpinner />
                </div>
                <div
                    v-else-if="failed"
                    class="flex flex-wrap items-center gap-3"
                    data-testid="profitability-move-hours-load-error">
                    <span>{{ label('move.load_error') }}</span>
                    <Button type="button" variant="ghost" size="sm" @click="query.refetch()">
                        {{ label('try_again') }}
                    </Button>
                </div>
                <div
                    v-else-if="empty"
                    class="py-6 space-y-1 text-center"
                    data-testid="profitability-move-hours-empty">
                    <p class="text-base font-semibold text-text-primary">
                        {{ label('move.empty_title', { month: monthName }) }}
                    </p>
                    <p>{{ label('move.empty_body') }}</p>
                </div>
                <template v-else-if="data">
                    <p data-testid="profitability-move-hours-intro">
                        {{ label('move.intro', { date: formatDeadline(data.review_ends_on) }) }}
                    </p>
                    <div class="flex flex-wrap items-end justify-between gap-2">
                        <div class="grid gap-1.5 w-full sm:w-64">
                            <span class="text-xs" aria-hidden="true">
                                {{ label('move.from_project') }}
                            </span>
                            <Select
                                :model-value="fromProject"
                                :disabled="moving"
                                @update:model-value="chooseFrom">
                                <SelectTrigger
                                    :aria-label="label('move.from_project')"
                                    :title="fromName"
                                    data-testid="profitability-move-hours-from">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem
                                        v-for="option in fromOptions"
                                        :key="option.value"
                                        :value="option.value">
                                        {{ option.name }}
                                    </SelectItem>
                                </SelectContent>
                            </Select>
                        </div>
                        <p
                            class="text-text-primary tabular-nums"
                            aria-live="polite"
                            data-testid="profitability-move-hours-selected">
                            {{ label('move.selected', { h: hours(selectedSeconds) }) }}
                        </p>
                    </div>
                    <div
                        role="group"
                        :aria-label="label('move.entries_aria', { month: monthName })"
                        class="max-h-[40vh] overflow-y-auto rounded-md border border-card-background-separator"
                        data-testid="profitability-move-hours-list">
                        <label
                            class="flex items-center gap-3 px-3 py-2 border-b border-card-background-separator"
                            data-testid="profitability-move-hours-select-all">
                            <Checkbox
                                :checked="allSelected"
                                :indeterminate.prop="partlySelected"
                                :disabled="moving"
                                @update:checked="toggleShown" />
                            <span class="text-text-primary">{{ label('move.select_all') }}</span>
                        </label>
                        <label
                            v-for="row in rows"
                            :key="row.id"
                            class="flex items-start sm:items-center gap-3 px-3 py-2 border-b border-card-background-separator last:border-b-0"
                            data-testid="profitability-move-hours-entry">
                            <Checkbox
                                class="shrink-0"
                                :checked="selection.has(row.id)"
                                :disabled="moving"
                                @update:checked="toggle(row.id, $event)" />
                            <span
                                class="flex min-w-0 flex-1 flex-col gap-0.5 sm:flex-row sm:items-center sm:gap-3">
                                <span class="shrink-0 tabular-nums sm:w-24">{{ row.date }}</span>
                                <span class="flex min-w-0 items-center gap-2 sm:w-40">
                                    <span
                                        class="w-3 h-3 rounded-full shrink-0 bg-text-tertiary"
                                        :style="{ backgroundColor: row.color ?? undefined }"
                                        aria-hidden="true"></span>
                                    <span class="truncate text-text-primary" :title="row.project">
                                        {{ row.project }}
                                    </span>
                                </span>
                                <span
                                    class="min-w-0 truncate text-xs sm:flex-1"
                                    :title="row.description">
                                    {{ row.description }}
                                </span>
                            </span>
                            <span class="shrink-0 text-right text-text-primary tabular-nums">
                                {{ row.hours }}
                            </span>
                        </label>
                    </div>
                    <div class="grid gap-4 sm:grid-cols-2">
                        <div class="grid gap-1.5 content-start min-w-0">
                            <span :id="toId" class="text-xs">{{ label('move.to_project') }}</span>
                            <Combobox
                                :model-value="targetId ?? undefined"
                                :open="targetOpen"
                                :ignore-filter="true"
                                :disabled="moving"
                                @update:open="setTargetOpen"
                                @update:model-value="chooseTarget">
                                <ComboboxAnchor>
                                    <ComboboxTrigger as-child>
                                        <Button
                                            type="button"
                                            variant="input"
                                            class="w-full justify-between gap-2 font-normal"
                                            :aria-labelledby="`${toId} ${toValueId}`"
                                            data-testid="profitability-move-hours-target">
                                            <span
                                                :id="toValueId"
                                                class="truncate"
                                                :title="target?.name">
                                                {{ target?.name ?? label('move.choose_project') }}
                                            </span>
                                            <ChevronDown
                                                class="shrink-0 text-icon-default"
                                                aria-hidden="true" />
                                        </Button>
                                    </ComboboxTrigger>
                                </ComboboxAnchor>
                                <ComboboxList>
                                    <ComboboxInput
                                        v-model="search"
                                        :display-value="emptySearch"
                                        auto-focus
                                        :aria-label="label('move.search_projects')"
                                        :placeholder="label('move.search_projects')" />
                                    <ComboboxViewport class="p-1 max-h-72">
                                        <ComboboxItem
                                            v-for="project in options"
                                            :key="project.id"
                                            :value="project.id"
                                            :text-value="project.name"
                                            class="justify-between gap-2"
                                            data-testid="profitability-move-hours-option">
                                            <span class="flex min-w-0 items-center gap-2">
                                                <span
                                                    class="w-3 h-3 rounded-full shrink-0 bg-text-tertiary"
                                                    :style="{
                                                        backgroundColor: project.color ?? undefined,
                                                    }"
                                                    aria-hidden="true"></span>
                                                <span class="truncate" :title="project.name">
                                                    {{ project.name }}
                                                </span>
                                            </span>
                                            <Check
                                                v-if="project.id === targetId"
                                                class="size-4 shrink-0"
                                                aria-hidden="true" />
                                        </ComboboxItem>
                                        <p v-if="options.length === 0" class="px-2 py-1.5 text-sm">
                                            {{ label('move.picker_empty') }}
                                        </p>
                                    </ComboboxViewport>
                                </ComboboxList>
                            </Combobox>
                        </div>
                        <div
                            v-if="tasks.length > 0"
                            class="grid gap-1.5 content-start min-w-0"
                            data-testid="profitability-move-hours-task">
                            <span class="text-xs" aria-hidden="true">{{ label('move.task') }}</span>
                            <Select
                                :model-value="task?.id ?? NO_TASK"
                                :disabled="moving"
                                @update:model-value="chooseTask">
                                <SelectTrigger
                                    class="min-w-0"
                                    :aria-label="label('move.task')"
                                    :title="task?.name">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem :value="NO_TASK">
                                        {{ label('move.no_task') }}
                                    </SelectItem>
                                    <SelectItem
                                        v-for="option in tasks"
                                        :key="option.id"
                                        :value="option.id">
                                        {{ option.name }}
                                    </SelectItem>
                                </SelectContent>
                            </Select>
                        </div>
                    </div>
                    <div v-if="single" class="grid gap-1.5">
                        <label :for="partId" class="text-xs">{{ label('move.part') }}</label>
                        <div class="flex flex-wrap items-center gap-2">
                            <!-- No min, max or step snapping on the root: reka would silently turn
                                 7.83 into 7.75 and 20 into the whole entry. -->
                            <NumberField
                                :id="partId"
                                :key="single.id"
                                class="w-24"
                                :model-value="fieldHours"
                                :step="MIN_PART_HOURS"
                                :step-snapping="false"
                                :disabled="moving"
                                @update:model-value="typeHours">
                                <NumberFieldContent>
                                    <NumberFieldInput
                                        class="w-24 text-right tabular-nums"
                                        :aria-valuemin="MIN_PART_HOURS"
                                        :aria-valuemax="single.seconds / 3600"
                                        :aria-invalid="partError ? 'true' : undefined"
                                        :aria-describedby="
                                            partError
                                                ? `${partHelperId} ${partErrorId}`
                                                : partHelperId
                                        "
                                        data-testid="profitability-move-hours-part" />
                                </NumberFieldContent>
                            </NumberField>
                            <p :id="partHelperId" class="min-w-0 flex-1 text-xs">
                                {{ label('move.part_helper', { h: hours(single.seconds) }) }}
                            </p>
                        </div>
                        <FieldError
                            v-if="partError"
                            :id="partErrorId"
                            data-testid="profitability-move-hours-part-error">
                            {{ partError }}
                        </FieldError>
                    </div>
                    <div aria-live="polite">
                        <table
                            v-if="preview"
                            class="w-full text-text-primary tabular-nums"
                            data-testid="profitability-move-hours-result">
                            <thead>
                                <tr class="text-xs text-text-secondary">
                                    <th scope="col" class="py-1 text-left font-normal">
                                        {{ label('move.result') }}
                                    </th>
                                    <th scope="col" class="font-normal" :class="CELL">
                                        {{ label('move.before') }}
                                    </th>
                                    <th scope="col" class="font-normal" :class="CELL">
                                        {{ label('move.after') }}
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="row in resultRows" :key="row.id">
                                    <th
                                        scope="row"
                                        class="w-full max-w-0 truncate py-1 text-left font-normal"
                                        :title="row.name">
                                        {{ row.name }}
                                    </th>
                                    <td :class="CELL">{{ row.before }}</td>
                                    <td :class="CELL">{{ row.after }}</td>
                                </tr>
                                <tr v-if="missingRow">
                                    <th scope="row" class="py-1 text-left font-normal">
                                        {{ label('move.missing') }}
                                    </th>
                                    <td :class="CELL">{{ missingRow.before }}</td>
                                    <td :class="CELL">{{ missingRow.after }}</td>
                                </tr>
                                <tr class="font-semibold border-t border-card-background-separator">
                                    <th scope="row" class="py-1 text-left">
                                        <span class="flex items-center gap-1.5">
                                            <span>{{ label('move.total') }}</span>
                                            <CircleCheck
                                                class="size-4 shrink-0 text-green-800 dark:text-green-400"
                                                aria-hidden="true" />
                                        </span>
                                    </th>
                                    <td :class="CELL">{{ hours(preview.total) }}</td>
                                    <td :class="CELL">{{ hours(preview.total) }}</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </template>
                <FieldError v-if="serverError" data-testid="profitability-move-hours-server-error">
                    {{ serverError }}
                </FieldError>
            </div>
        </template>
        <template #footer>
            <div class="flex w-full flex-wrap items-center justify-end gap-2">
                <p
                    v-if="reason"
                    :id="reasonId"
                    class="mr-auto min-w-0 text-left text-sm text-text-secondary"
                    data-testid="profitability-move-hours-reason">
                    {{ reason }}
                </p>
                <SecondaryButton
                    :disabled="moving"
                    data-testid="profitability-move-hours-back"
                    @click="dismiss">
                    {{ label('move.back') }}
                </SecondaryButton>
                <PrimaryButton
                    v-if="!empty"
                    type="button"
                    class="disabled:opacity-25"
                    :loading="moving"
                    :disabled="!canMove"
                    :aria-describedby="describedBy"
                    data-testid="profitability-move-hours-confirm"
                    @click="confirm">
                    {{ label('move.confirm') }}
                </PrimaryButton>
            </div>
        </template>
    </DialogModal>
</template>
