<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { Info, Lock, Plus, Trash2 } from '@lucide/vue';
import { Badge, Button } from '@/packages/ui/src';
import DialogModal from '@/packages/ui/src/DialogModal.vue';
import LoadingSpinner from '@/packages/ui/src/LoadingSpinner.vue';
import SecondaryButton from '@/packages/ui/src/Buttons/SecondaryButton.vue';
import DatePicker from '@/packages/ui/src/Input/DatePicker.vue';
import TextInput from '@/packages/ui/src/Input/TextInput.vue';
import {
    FieldDescription,
    FieldError,
    FieldLabel,
    FieldLegend,
    FieldSet,
} from '@/packages/ui/src/field';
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
import { useNotificationsStore } from '@/utils/notification';
import { useOrganizationQuery } from '@/utils/useOrganizationQuery';
import { getCurrentOrganizationId } from '@/utils/useUser';
import { t, useProfitabilityProps, useWorkPlanningProps } from './labels';
import {
    formatDayDate,
    formatDayRange,
    nextWorkingDay,
    overAllocatedLines,
    pickerValue,
    useAddDaysOff,
    useAddOverride,
    useDaysOffQuery,
    useOverridesQuery,
    useRemoveDaysOff,
    useRemoveOverride,
    type AbsenceOverride,
    type DaysOffRange,
    type OverrideKind,
} from './daysOffApi';
import { pickerDate, validationErrors } from './settingsApi';

// Days off dialog (UI-SPEC Surface 4, D-06, D-10, PEOP-03, PEOP-06): "My days off" for every member,
// opened from the Dashboard card. Whole-day ranges, no approval; each add and each delete saves on its
// own with its own toast (UI-D26). Removal is not confirmed: adding the range again undoes it. A save
// that leaves months over-allocated keeps every assignment and only says so (D-04). A range in a closed
// month can't be removed by its owner: a lock with its reason takes the delete button's place (09.1,
// O-01); the server decides which ranges those are and refuses the writes.
// Admin mode ("{name}: days off and overrides", Owner/Admin from the Settings People table, D-06, D-07,
// D-11) manages that person's days off and the Overrides section; the self mode never renders
// overrides or a note (UI-D22, T-09-33), and the server never sends one there (09-09).
const props = defineProps<{
    show: boolean;
    mode: 'self' | 'admin';
    memberId?: string | null;
    memberName?: string | null;
}>();

const emit = defineEmits<{
    close: [];
}>();

const workPlanning = useWorkPlanningProps();
const profitability = useProfitabilityProps();

// Days-off copy travels in the workPlanning prop (UI-D23); the override copy is Owner/Admin copy of
// the profitability prop (`admin.days_off`).
function label(path: string, params?: Record<string, string | number>): string {
    return t(workPlanning.value.labels ?? null, path, params);
}

function adminLabel(path: string, params?: Record<string, string | number>): string {
    return t(profitability.value.labels ?? null, `admin.days_off.${path}`, params);
}

const isAdmin = computed(() => props.mode === 'admin');
const memberKey = computed(() => (isAdmin.value ? (props.memberId ?? '') : 'me'));

// Admin URLs hang off the organization URL; without a member or the URL the queries stay idle.
const personUrl = computed(() => {
    const organizationUrl = profitability.value.organization_url ?? null;
    if (!isAdmin.value || !props.memberId || organizationUrl === null) return null;
    return `${organizationUrl}/settings/people/${encodeURIComponent(props.memberId)}`;
});
const daysOffUrl = computed(() =>
    isAdmin.value
        ? personUrl.value === null
            ? null
            : `${personUrl.value}/days-off`
        : (workPlanning.value.urls?.days_off ?? null)
);
const overridesUrl = computed(() =>
    personUrl.value === null ? null : `${personUrl.value}/overrides`
);

// null asks the server for its current year; the select then holds an explicit year.
const year = ref<number | null>(null);

const daysOffQuery = useDaysOffQuery(daysOffUrl, year, memberKey);
const payload = computed(() => daysOffQuery.data.value ?? null);
const today = computed(() => payload.value?.meta.today ?? null);
const { organization } = useOrganizationQuery(getCurrentOrganizationId() ?? '');
const numberFormat = computed(() => organization.value?.number_format ?? null);
const shownYear = computed(() => year.value ?? payload.value?.meta.year ?? null);

// Previous, current and next year around the server's today, never the browser clock.
const yearOptions = computed(() => {
    const current = today.value === null ? shownYear.value : Number(today.value.slice(0, 4));
    if (current === null) return [];
    return [current - 1, current, current + 1];
});

function selectYear(value: unknown) {
    const next = Number(value);
    if (Number.isInteger(next)) year.value = next;
}

const title = computed(() =>
    isAdmin.value
        ? label('days_off.title_admin', { name: props.memberName ?? '' })
        : label('days_off.title_self')
);

const calendarLine = computed(() => {
    const calendar = payload.value?.calendar ?? null;
    return calendar === null
        ? label('days_off.no_calendar_line')
        : label('days_off.calendar_line', { calendar: calendar.name });
});

// Add row: From and To default to the next working day after the server's today.
const from = ref<string | null>(null);
const to = ref<string | null>(null);

// Override add row: "Works these days" by default, same date defaults, optional note.
const overrideKind = ref<OverrideKind>('works');
const overrideFrom = ref<string | null>(null);
const overrideTo = ref<string | null>(null);
const overrideNote = ref('');
const NOTE_MAX = 120;

function resetDates() {
    const value = today.value === null ? null : pickerValue(nextWorkingDay(today.value));
    from.value = value;
    to.value = value;
    overrideFrom.value = value;
    overrideTo.value = value;
}

function resetOverrideRow() {
    overrideKind.value = 'works';
    overrideNote.value = '';
}

watch(today, (value, previous) => {
    if (value !== null && (previous === null || from.value === null)) resetDates();
});

// Moving From past To moves To with it, so the range never turns around.
watch(from, (value) => {
    const start = pickerDate(value);
    const end = pickerDate(to.value);
    if (start !== null && (end === null || end < start)) to.value = value;
});

watch(overrideFrom, (value) => {
    const start = pickerDate(value);
    const end = pickerDate(overrideTo.value);
    if (start !== null && (end === null || end < start)) overrideTo.value = value;
});

// A new opening or another person starts from clean add rows and no notice.
watch(
    () => [props.show, memberKey.value] as const,
    ([open]) => {
        clearMessages();
        resetOverrideRow();
        if (open) resetDates();
    }
);

const addDaysOff = useAddDaysOff(daysOffUrl);
const removeDaysOff = useRemoveDaysOff(daysOffUrl);

// 422 message under the add row, and the non-blocking availability notice of the last add, shown
// under the add row (days off or override) that produced it.
const addError = ref<string | null>(null);
const notice = ref<string[]>([]);
const noticeSource = ref<'days_off' | 'override'>('days_off');

function showNotice(overAllocated: unknown, source: 'days_off' | 'override') {
    noticeSource.value = source;
    notice.value = overAllocatedLines(
        overAllocated,
        (params) => label('days_off.over_allocated_notice', params),
        numberFormat.value
    );
}

const canAdd = computed(() => pickerDate(from.value) !== null && pickerDate(to.value) !== null);
const adding = computed(() => addDaysOff.isPending.value);

function toast(type: 'success' | 'error', message: string) {
    useNotificationsStore().addNotification(type, message);
}

async function add() {
    const startsOn = pickerDate(from.value);
    const endsOn = pickerDate(to.value);
    if (startsOn === null || endsOn === null || adding.value) return;
    addError.value = null;
    notice.value = [];
    try {
        const result = await addDaysOff.mutateAsync({ starts_on: startsOn, ends_on: endsOn });
        toast('success', label('days_off.toasts.added'));
        showNotice(result.overAllocated, 'days_off');
    } catch (error) {
        // The typed dates stay so the user can correct them or try again.
        const fields = validationErrors(error);
        const message = fields?.starts_on ?? fields?.ends_on ?? null;
        if (message !== null) {
            addError.value = message;
        } else {
            toast('error', label('days_off.save_error'));
        }
    }
}

async function remove(row: DaysOffRange) {
    try {
        await removeDaysOff.mutateAsync(row.id);
        toast('success', label('days_off.toasts.removed'));
    } catch {
        toast('error', label('days_off.save_error'));
    }
}

interface ListRow {
    key: string;
    startsOn: string;
    endsOn: string;
    range: string;
    workingDays: number;
    past: boolean;
    /** The member's own range (removable); null for an Admin's "Extra days off" (read-only). */
    source: DaysOffRange | null;
    /** Self mode: the month of the range is closed, so it can't be removed. */
    locked: boolean;
}

// Own ranges and, in self mode, the Admin's extra days off in one ascending list. In admin mode the
// payload has no admin rows: the Admin sees them in Overrides, never twice.
const rows = computed<ListRow[]>(() => {
    const data = payload.value;
    if (data === null) return [];
    const own = data.days_off.map((row) => ({
        key: row.id,
        startsOn: row.starts_on,
        endsOn: row.ends_on,
        source: row as DaysOffRange | null,
        workingDays: row.working_days,
        locked: !isAdmin.value && row.locked,
    }));
    const adminSet = isAdmin.value
        ? []
        : data.admin_days_off.map((row, index) => ({
              key: `admin-${index}-${row.starts_on}`,
              startsOn: row.starts_on,
              endsOn: row.ends_on,
              source: null,
              workingDays: row.working_days,
              locked: false,
          }));
    return [...own, ...adminSet]
        .sort((a, b) => a.startsOn.localeCompare(b.startsOn) || a.endsOn.localeCompare(b.endsOn))
        .map((row) => ({
            ...row,
            range: formatDayRange(row.startsOn, row.endsOn),
            past: row.endsOn < data.meta.today,
        }));
});

const holidays = computed(() =>
    (payload.value?.holidays ?? []).map((holiday) => ({
        ...holiday,
        label: formatDayDate(holiday.date),
    }))
);

// Overrides (admin mode only; the query stays idle without the admin URL)
const overridesQuery = useOverridesQuery(overridesUrl, year, memberKey);
const addOverride = useAddOverride(overridesUrl);
const removeOverride = useRemoveOverride(overridesUrl);
const overrideError = ref<string | null>(null);
const addingOverride = computed(() => addOverride.isPending.value);
const canAddOverride = computed(
    () => pickerDate(overrideFrom.value) !== null && pickerDate(overrideTo.value) !== null
);

const overrideKinds = computed(() => [
    { value: 'works' as const, text: adminLabel('type_works') },
    { value: 'day_off' as const, text: adminLabel('type_day_off') },
]);

function selectOverrideKind(value: unknown) {
    if (value === 'works' || value === 'day_off') overrideKind.value = value;
}

function kindText(kind: OverrideKind): string {
    return adminLabel(kind === 'works' ? 'type_works' : 'type_day_off');
}

const overrides = computed(() =>
    (overridesQuery.data.value?.overrides ?? []).map((row) => ({
        ...row,
        range: formatDayRange(row.starts_on, row.ends_on),
        type: kindText(row.kind),
    }))
);
const overridesLoading = computed(
    () => overridesQuery.isLoading.value && overridesQuery.data.value === undefined
);
const overridesFailed = computed(
    () => overridesQuery.isError.value && overridesQuery.data.value === undefined
);

async function addOverrideRow() {
    const startsOn = pickerDate(overrideFrom.value);
    const endsOn = pickerDate(overrideTo.value);
    if (startsOn === null || endsOn === null || addingOverride.value) return;
    overrideError.value = null;
    notice.value = [];
    const note = overrideNote.value.trim().slice(0, NOTE_MAX);
    try {
        const result = await addOverride.mutateAsync({
            kind: overrideKind.value,
            starts_on: startsOn,
            ends_on: endsOn,
            note: note === '' ? null : note,
        });
        toast('success', adminLabel('toasts.override_added'));
        overrideNote.value = '';
        showNotice(result.overAllocated, 'override');
    } catch (error) {
        const fields = validationErrors(error);
        const message =
            fields?.starts_on ?? fields?.ends_on ?? fields?.kind ?? fields?.note ?? null;
        if (message !== null) {
            overrideError.value = message;
        } else {
            toast('error', label('days_off.save_error'));
        }
    }
}

async function removeOverrideRow(row: AbsenceOverride) {
    try {
        await removeOverride.mutateAsync(row.id);
        toast('success', adminLabel('toasts.override_removed'));
    } catch {
        toast('error', label('days_off.save_error'));
    }
}

const loading = computed(() => daysOffQuery.isLoading.value && payload.value === null);
const failed = computed(() => daysOffQuery.isError.value && payload.value === null);

function retry() {
    void daysOffQuery.refetch();
}

function retryOverrides() {
    void overridesQuery.refetch();
}

function clearMessages() {
    addError.value = null;
    overrideError.value = null;
    notice.value = [];
}

function close() {
    clearMessages();
    emit('close');
}
</script>

<template>
    <DialogModal :show="show" max-width="2xl" @close="close">
        <template #title>{{ title }}</template>
        <template #content>
            <div class="space-y-6" data-testid="profitability-days-off-dialog">
                <div class="flex flex-wrap items-end justify-between gap-3">
                    <p
                        class="text-sm text-text-secondary min-w-0"
                        data-testid="profitability-days-off-calendar">
                        <template v-if="payload">{{ calendarLine }}</template>
                    </p>
                    <div v-if="yearOptions.length > 0" class="grid gap-1.5 w-32">
                        <FieldLabel class="text-xs text-text-secondary">
                            {{ label('days_off.year') }}
                        </FieldLabel>
                        <Select
                            :model-value="shownYear === null ? undefined : String(shownYear)"
                            @update:model-value="selectYear">
                            <SelectTrigger
                                :aria-label="label('days_off.year')"
                                data-testid="profitability-days-off-year">
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem
                                    v-for="option in yearOptions"
                                    :key="option"
                                    :value="String(option)">
                                    {{ option }}
                                </SelectItem>
                            </SelectContent>
                        </Select>
                    </div>
                </div>

                <div
                    v-if="loading"
                    class="flex justify-center py-12"
                    aria-busy="true"
                    data-testid="profitability-days-off-loading">
                    <LoadingSpinner />
                </div>
                <div
                    v-else-if="failed"
                    class="py-12 text-center space-y-3"
                    data-testid="profitability-days-off-error">
                    <p class="text-sm text-text-secondary">{{ label('days_off.load_error') }}</p>
                    <SecondaryButton data-testid="profitability-days-off-retry" @click="retry">
                        {{ label('days_off.try_again') }}
                    </SecondaryButton>
                </div>
                <div v-else-if="payload" class="space-y-8 max-h-[60vh] overflow-y-auto">
                    <FieldSet class="gap-3" data-testid="profitability-days-off">
                        <FieldLegend variant="legend" class="mb-0 text-text-primary">
                            {{ label('days_off.legend') }}
                        </FieldLegend>
                        <p
                            v-if="payload.hr_url"
                            class="text-sm text-text-secondary"
                            data-testid="profitability-days-off-from-hr">
                            {{
                                label(isAdmin ? 'days_off.from_hr_admin' : 'days_off.from_hr_self')
                            }}
                            <a
                                :href="payload.hr_url"
                                target="_blank"
                                rel="noopener noreferrer"
                                class="underline text-text-primary">
                                {{ label('days_off.open_hr') }}
                            </a>
                        </p>
                        <div v-else class="flex flex-wrap items-end gap-3">
                            <div class="grid gap-1.5 w-44">
                                <FieldLabel class="text-xs text-text-secondary">
                                    {{ label('days_off.from') }}
                                </FieldLabel>
                                <DatePicker
                                    v-model="from"
                                    data-testid="profitability-days-off-from" />
                            </div>
                            <div class="grid gap-1.5 w-44">
                                <FieldLabel class="text-xs text-text-secondary">
                                    {{ label('days_off.to') }}
                                </FieldLabel>
                                <DatePicker v-model="to" data-testid="profitability-days-off-to" />
                            </div>
                            <SecondaryButton
                                :icon="Plus"
                                :loading="adding"
                                :disabled="!canAdd || adding"
                                data-testid="profitability-days-off-add"
                                @click="add">
                                {{ label('days_off.add') }}
                            </SecondaryButton>
                        </div>
                        <FieldError v-if="addError" data-testid="profitability-days-off-add-error">
                            {{ addError }}
                        </FieldError>
                        <div
                            v-if="notice.length > 0 && noticeSource === 'days_off'"
                            role="status"
                            class="flex items-start gap-2 text-sm text-text-secondary"
                            data-testid="profitability-days-off-notice">
                            <Info class="size-4 shrink-0 mt-0.5" aria-hidden="true" />
                            <div class="space-y-1">
                                <p
                                    v-for="line in notice"
                                    :key="line"
                                    class="tabular-nums"
                                    data-testid="profitability-days-off-notice-line">
                                    {{ line }}
                                </p>
                            </div>
                        </div>
                        <FieldDescription v-if="!payload.hr_url" class="text-text-secondary">
                            {{ label(isAdmin ? 'days_off.helper_admin' : 'days_off.helper_self') }}
                        </FieldDescription>
                        <p
                            v-if="rows.length === 0"
                            class="text-sm text-text-secondary"
                            data-testid="profitability-days-off-empty">
                            {{ label('days_off.empty', { year: shownYear ?? '' }) }}
                        </p>
                        <ul v-else data-testid="profitability-days-off-list">
                            <li
                                v-for="row in rows"
                                :key="row.key"
                                class="flex items-center gap-3 py-2 border-t border-row-separator"
                                :data-past="row.past ? 'true' : undefined"
                                data-testid="profitability-days-off-row">
                                <div class="min-w-0 flex-1">
                                    <p
                                        class="text-base tabular-nums"
                                        :class="
                                            row.past ? 'text-text-secondary' : 'text-text-primary'
                                        ">
                                        {{ row.range }}
                                    </p>
                                    <p class="text-xs text-text-secondary tabular-nums">
                                        {{ label('days_off.working_days', { n: row.workingDays }) }}
                                    </p>
                                </div>
                                <Badge
                                    v-if="row.source === null"
                                    class="shrink-0"
                                    data-testid="profitability-days-off-admin-badge">
                                    {{ label('days_off.admin_badge') }}
                                </Badge>
                                <TooltipProvider v-else-if="row.locked" :delay-duration="300">
                                    <Tooltip>
                                        <TooltipTrigger as-child>
                                            <span
                                                tabindex="0"
                                                role="img"
                                                :aria-label="label('days_off.month_closed_hint')"
                                                class="size-8 shrink-0 inline-flex items-center justify-center rounded text-text-tertiary focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                                                data-testid="profitability-days-off-locked">
                                                <Lock class="size-3.5" aria-hidden="true" />
                                            </span>
                                        </TooltipTrigger>
                                        <TooltipContent
                                            data-testid="profitability-days-off-closed-hint">
                                            <p class="max-w-xs">
                                                {{ label('days_off.month_closed_hint') }}
                                            </p>
                                        </TooltipContent>
                                    </Tooltip>
                                </TooltipProvider>
                                <Button
                                    v-else-if="!row.source.from_hr"
                                    variant="ghost"
                                    size="icon"
                                    type="button"
                                    class="size-8 shrink-0"
                                    :aria-label="
                                        label('days_off.remove_aria', { range: row.range })
                                    "
                                    data-testid="profitability-days-off-remove"
                                    @click="remove(row.source)">
                                    <Trash2 class="size-4" aria-hidden="true" />
                                </Button>
                            </li>
                        </ul>
                    </FieldSet>

                    <FieldSet class="gap-3" data-testid="profitability-days-off-holidays">
                        <FieldLegend variant="legend" class="mb-0 text-text-primary">
                            {{ label('days_off.holidays_legend', { year: shownYear ?? '' }) }}
                        </FieldLegend>
                        <p
                            v-if="holidays.length === 0"
                            class="text-sm text-text-secondary"
                            data-testid="profitability-days-off-holidays-empty">
                            {{
                                label(
                                    isAdmin
                                        ? 'days_off.holidays_empty_admin'
                                        : 'days_off.holidays_empty_self'
                                )
                            }}
                        </p>
                        <ul v-else>
                            <li
                                v-for="holiday in holidays"
                                :key="holiday.date"
                                class="flex items-center gap-3 py-2 border-t border-row-separator"
                                data-testid="profitability-days-off-holiday">
                                <span
                                    class="w-36 shrink-0 text-base text-text-primary tabular-nums">
                                    {{ holiday.label }}
                                </span>
                                <span
                                    class="min-w-0 flex-1 truncate text-base text-text-primary"
                                    :title="holiday.name">
                                    {{ holiday.name }}
                                </span>
                                <TooltipProvider v-if="holiday.works" :delay-duration="300">
                                    <Tooltip>
                                        <TooltipTrigger as-child>
                                            <span
                                                tabindex="0"
                                                class="shrink-0"
                                                data-testid="profitability-days-off-working-day">
                                                <Badge>
                                                    {{ label('days_off.working_day_badge') }}
                                                </Badge>
                                            </span>
                                        </TooltipTrigger>
                                        <TooltipContent
                                            data-testid="profitability-days-off-working-day-tooltip">
                                            <p class="max-w-xs">
                                                {{
                                                    label(
                                                        isAdmin
                                                            ? 'days_off.working_day_tooltip_admin'
                                                            : 'days_off.working_day_tooltip_self'
                                                    )
                                                }}
                                            </p>
                                        </TooltipContent>
                                    </Tooltip>
                                </TooltipProvider>
                            </li>
                        </ul>
                    </FieldSet>

                    <FieldSet
                        v-if="isAdmin"
                        class="gap-3"
                        data-testid="profitability-days-off-overrides">
                        <FieldLegend variant="legend" class="mb-0 text-text-primary">
                            {{ t(profitability.labels, 'admin.days_off.overrides_legend') }}
                        </FieldLegend>
                        <FieldDescription class="text-text-secondary">
                            {{ adminLabel('overrides_helper') }}
                        </FieldDescription>
                        <div class="flex flex-wrap items-end gap-3">
                            <div class="grid gap-1.5 w-44">
                                <FieldLabel class="text-xs text-text-secondary">
                                    {{ adminLabel('type') }}
                                </FieldLabel>
                                <Select
                                    :model-value="overrideKind"
                                    @update:model-value="selectOverrideKind">
                                    <SelectTrigger
                                        :aria-label="adminLabel('type')"
                                        data-testid="profitability-override-kind">
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem
                                            v-for="option in overrideKinds"
                                            :key="option.value"
                                            :value="option.value">
                                            {{ option.text }}
                                        </SelectItem>
                                    </SelectContent>
                                </Select>
                            </div>
                            <div class="grid gap-1.5 w-44">
                                <FieldLabel class="text-xs text-text-secondary">
                                    {{ label('days_off.from') }}
                                </FieldLabel>
                                <DatePicker
                                    v-model="overrideFrom"
                                    data-testid="profitability-override-from" />
                            </div>
                            <div class="grid gap-1.5 w-44">
                                <FieldLabel class="text-xs text-text-secondary">
                                    {{ label('days_off.to') }}
                                </FieldLabel>
                                <DatePicker
                                    v-model="overrideTo"
                                    data-testid="profitability-override-to" />
                            </div>
                            <div class="grid gap-1.5 min-w-0 flex-1 basis-48">
                                <FieldLabel class="text-xs text-text-secondary">
                                    {{ adminLabel('note') }}
                                </FieldLabel>
                                <TextInput
                                    v-model="overrideNote"
                                    :maxlength="NOTE_MAX"
                                    :placeholder="adminLabel('note_placeholder')"
                                    :aria-label="adminLabel('note')"
                                    data-testid="profitability-override-note" />
                            </div>
                            <SecondaryButton
                                :icon="Plus"
                                :loading="addingOverride"
                                :disabled="!canAddOverride || addingOverride"
                                data-testid="profitability-override-add"
                                @click="addOverrideRow">
                                {{ adminLabel('add_override') }}
                            </SecondaryButton>
                        </div>
                        <FieldError
                            v-if="overrideError"
                            data-testid="profitability-override-add-error">
                            {{ overrideError }}
                        </FieldError>
                        <div
                            v-if="notice.length > 0 && noticeSource === 'override'"
                            role="status"
                            class="flex items-start gap-2 text-sm text-text-secondary"
                            data-testid="profitability-override-notice">
                            <Info class="size-4 shrink-0 mt-0.5" aria-hidden="true" />
                            <div class="space-y-1">
                                <p
                                    v-for="line in notice"
                                    :key="line"
                                    class="tabular-nums"
                                    data-testid="profitability-override-notice-line">
                                    {{ line }}
                                </p>
                            </div>
                        </div>
                        <div
                            v-if="overridesLoading"
                            class="flex justify-center py-6"
                            aria-busy="true"
                            data-testid="profitability-overrides-loading">
                            <LoadingSpinner />
                        </div>
                        <div
                            v-else-if="overridesFailed"
                            class="space-y-2"
                            data-testid="profitability-overrides-error">
                            <p class="text-sm text-text-secondary">
                                {{ label('days_off.load_error') }}
                            </p>
                            <SecondaryButton
                                data-testid="profitability-overrides-retry"
                                @click="retryOverrides">
                                {{ label('days_off.try_again') }}
                            </SecondaryButton>
                        </div>
                        <p
                            v-else-if="overrides.length === 0"
                            class="text-sm text-text-secondary"
                            data-testid="profitability-overrides-empty">
                            {{ adminLabel('overrides_empty') }}
                        </p>
                        <ul v-else data-testid="profitability-overrides-list">
                            <li
                                v-for="row in overrides"
                                :key="row.id"
                                class="flex items-center gap-3 py-2 border-t border-row-separator"
                                :data-kind="row.kind"
                                data-testid="profitability-override-row">
                                <Badge class="shrink-0">{{ row.type }}</Badge>
                                <div class="min-w-0 flex-1">
                                    <p class="text-base text-text-primary tabular-nums">
                                        {{ row.range }}
                                    </p>
                                    <p
                                        v-if="row.note"
                                        class="text-xs text-text-secondary truncate"
                                        :title="row.note"
                                        data-testid="profitability-override-note-text">
                                        {{ row.note }}
                                    </p>
                                </div>
                                <Button
                                    variant="ghost"
                                    size="icon"
                                    type="button"
                                    class="size-8 shrink-0"
                                    :aria-label="
                                        adminLabel('remove_override_aria', { range: row.range })
                                    "
                                    data-testid="profitability-override-remove"
                                    @click="removeOverrideRow(row)">
                                    <Trash2 class="size-4" aria-hidden="true" />
                                </Button>
                            </li>
                        </ul>
                    </FieldSet>
                </div>
            </div>
        </template>
        <template #footer>
            <SecondaryButton data-testid="profitability-days-off-close" @click="close">
                {{ label('days_off.close') }}
            </SecondaryButton>
        </template>
    </DialogModal>
</template>
