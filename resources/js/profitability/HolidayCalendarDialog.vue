<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import dayjs from 'dayjs';
import { CircleAlert, Plus, Trash2 } from '@lucide/vue';
import {
    AlertDialog,
    AlertDialogCancel,
    AlertDialogContent,
    AlertDialogDescription,
    AlertDialogFooter,
    AlertDialogHeader,
    AlertDialogTitle,
} from '@/Components/ui/alert-dialog';
import { Badge, Button } from '@/packages/ui/src';
import DialogModal from '@/packages/ui/src/DialogModal.vue';
import LoadingSpinner from '@/packages/ui/src/LoadingSpinner.vue';
import DangerButton from '@/packages/ui/src/Buttons/DangerButton.vue';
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
import { getLocalizedDayJs } from '@/packages/ui/src/utils/time';
import { useNotificationsStore } from '@/utils/notification';
import { t, useProfitabilityProps } from './labels';
import { pickerDate } from './settingsApi';
import {
    fieldError,
    useAddHoliday,
    useCalendarQuery,
    useDeleteHoliday,
    useRenameCalendar,
    type CalendarHoliday,
} from './calendarsApi';

// Editor of one holiday calendar (D-05, D-13, UI-SPEC 3c): one calendar per location holding every
// year, shown one year at a time. The rename, each holiday added and each holiday deleted save on
// their own with their own toast (UI-D26), so the footer only closes. Deleting a holiday changes the
// available hours of everyone on the calendar, so it is confirmed first (T-09-32).
const props = defineProps<{
    show: boolean;
    calendarId: string | null;
}>();

const emit = defineEmits<{
    close: [];
}>();

const profitability = useProfitabilityProps();
const labels = computed(() => profitability.value.labels ?? null);

function label(path: string, params?: Record<string, string | number>): string {
    return t(labels.value, path, params);
}

function toast(path: string) {
    useNotificationsStore().addNotification('success', label(path));
}

function saveError() {
    useNotificationsStore().addNotification('error', label('common.save_error'));
}

const NAME_MAX = 120;

const calendarId = computed(() => props.calendarId);
const { data: calendar, isPending, isError, refetch } = useCalendarQuery(calendarId);
const holidays = computed<CalendarHoliday[]>(() => calendar.value?.holidays ?? []);

/** A holiday date as "Fri 1 Jan 2027", read as a local date so no time zone shifts it. */
function holidayDate(date: string): string {
    return dayjs(date.slice(0, 10)).format('ddd D MMM YYYY');
}

// Rename
const nameDraft = ref('');
const nameError = ref<string | null>(null);
const rename = useRenameCalendar();
const renaming = computed(() => rename.isPending.value);
const nameChanged = computed(() => {
    const draft = nameDraft.value.trim();
    return calendar.value !== undefined && draft !== '' && draft !== calendar.value.name;
});

watch(
    () => [props.calendarId, calendar.value?.name] as const,
    ([, name]) => {
        nameDraft.value = name ?? '';
        nameError.value = null;
    },
    { immediate: true }
);

async function submitRename() {
    const id = props.calendarId;
    if (id === null || !nameChanged.value || renaming.value) return;
    nameError.value = null;
    try {
        await rename.mutateAsync({ calendarId: id, name: nameDraft.value.trim() });
        toast('admin.calendars.toasts.renamed');
    } catch (error) {
        const message = fieldError(error, 'name');
        if (message !== null) {
            nameError.value = message;
        } else {
            saveError();
        }
    }
}

// Year filter: the years that have holidays plus the current and the next one. It opens on the
// current year, or on the year of the first holiday when the current year has none.
const currentYear = getLocalizedDayJs().year();
const selectedYear = ref<string | null>(null);

function yearOf(date: string): string {
    return date.slice(0, 4);
}

const yearOptions = computed<string[]>(() => {
    const years = new Set<string>([String(currentYear), String(currentYear + 1)]);
    for (const holiday of holidays.value) years.add(yearOf(holiday.date));
    return [...years].sort();
});

function defaultYear(): string {
    const current = String(currentYear);
    const list = holidays.value;
    if (list.length === 0 || list.some((holiday) => yearOf(holiday.date) === current)) {
        return current;
    }
    return yearOf(list[0]?.date ?? current);
}

const year = computed(() => selectedYear.value ?? defaultYear());

function selectYear(value: unknown) {
    if (typeof value === 'string' && /^\d{4}$/.test(value)) selectedYear.value = value;
}

const yearHolidays = computed(() =>
    holidays.value.filter((holiday) => yearOf(holiday.date) === year.value)
);

// Add row: after an add the name clears and the date stays, so a series can be typed quickly.
const newDate = ref<string | null>(null);
const newName = ref('');
const addError = ref<string | null>(null);
const add = useAddHoliday();
const adding = computed(() => add.isPending.value);
const canAdd = computed(
    () => pickerDate(newDate.value) !== null && newName.value.trim() !== '' && !adding.value
);

async function submitHoliday() {
    const id = props.calendarId;
    const date = pickerDate(newDate.value);
    const name = newName.value.trim();
    if (id === null || date === null || name === '' || adding.value) return;
    addError.value = null;
    try {
        await add.mutateAsync({ calendarId: id, date, name });
        toast('admin.calendars.toasts.holiday_added');
        newName.value = '';
        // Show the year the holiday went into, so it does not vanish from the list.
        selectedYear.value = yearOf(date);
    } catch (error) {
        const message = fieldError(error, 'date') ?? fieldError(error, 'name');
        if (message !== null) {
            addError.value = message;
        } else {
            saveError();
        }
    }
}

// A different calendar starts from a clean editor.
watch(
    () => props.calendarId,
    () => {
        selectedYear.value = null;
        newDate.value = null;
        newName.value = '';
        addError.value = null;
        pending.value = null;
    }
);

// Confirmed holiday delete
const pending = ref<CalendarHoliday | null>(null);
const remove = useDeleteHoliday();
const deleting = computed(() => remove.isPending.value);

function onConfirmOpen(open: boolean) {
    if (!open && !deleting.value) pending.value = null;
}

async function confirmDelete() {
    const holiday = pending.value;
    const id = props.calendarId;
    if (holiday === null || id === null || deleting.value) return;
    try {
        await remove.mutateAsync({ calendarId: id, holidayId: holiday.id });
        toast('admin.calendars.toasts.holiday_deleted');
        pending.value = null;
    } catch {
        saveError();
    }
}

const CELL = 'py-1.5 pr-3 border-t border-row-separator text-sm text-text-primary align-middle';
</script>

<template>
    <DialogModal :show="show" max-width="2xl" @close="emit('close')">
        <template #title>
            <span class="block truncate" :title="calendar?.name">{{ calendar?.name }}</span>
            <span
                v-if="calendar"
                class="block mt-1 text-xs font-normal text-text-secondary tabular-nums"
                data-testid="profitability-calendar-used-by">
                {{ label('admin.calendars.used_by', { n: calendar.people_count }) }}
            </span>
        </template>
        <template #content>
            <div data-testid="profitability-holiday-calendar-dialog">
                <div
                    v-if="isPending"
                    class="flex justify-center items-center py-12"
                    aria-busy="true"
                    data-testid="profitability-calendar-loading">
                    <LoadingSpinner />
                </div>
                <div
                    v-else-if="isError || !calendar"
                    class="flex flex-wrap items-center gap-3 text-sm text-text-secondary"
                    data-testid="profitability-calendar-error">
                    <CircleAlert class="size-4 shrink-0" aria-hidden="true" />
                    <span>{{ label('common.load_error') }}</span>
                    <SecondaryButton @click="refetch()">
                        {{ label('common.try_again') }}
                    </SecondaryButton>
                </div>
                <div v-else class="space-y-6">
                    <p
                        v-if="calendar.from_hr"
                        class="text-sm text-text-secondary"
                        data-testid="profitability-calendar-dialog-from-hr">
                        {{ label('admin.hr.calendar_read_only') }}
                    </p>
                    <div v-else class="grid gap-1.5">
                        <FieldLabel
                            for="profitability-calendar-rename"
                            class="text-xs text-text-secondary">
                            {{ label('admin.calendars.name') }}
                        </FieldLabel>
                        <div class="flex items-center gap-2">
                            <TextInput
                                id="profitability-calendar-rename"
                                v-model="nameDraft"
                                class="min-w-0 flex-1"
                                :maxlength="NAME_MAX"
                                :aria-invalid="nameError !== null"
                                data-testid="profitability-calendar-rename-input"
                                @keydown.enter.prevent="submitRename" />
                            <SecondaryButton
                                v-if="nameChanged"
                                :loading="renaming"
                                data-testid="profitability-calendar-rename"
                                @click="submitRename">
                                {{ label('admin.calendars.rename') }}
                            </SecondaryButton>
                        </div>
                        <FieldError
                            v-if="nameError"
                            data-testid="profitability-calendar-rename-error">
                            {{ nameError }}
                        </FieldError>
                    </div>

                    <FieldSet class="gap-3" data-testid="profitability-calendar-holidays">
                        <div class="flex items-center justify-between gap-3">
                            <FieldLegend variant="legend" class="mb-0 text-text-primary">
                                {{ label('admin.calendars.holidays_legend') }}
                            </FieldLegend>
                            <Select :model-value="year" @update:model-value="selectYear">
                                <SelectTrigger
                                    size="sm"
                                    class="w-28 tabular-nums"
                                    :aria-label="label('admin.calendars.year')"
                                    data-testid="profitability-calendar-year">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem
                                        v-for="option in yearOptions"
                                        :key="option"
                                        :value="option">
                                        {{ option }}
                                    </SelectItem>
                                </SelectContent>
                            </Select>
                        </div>

                        <div v-if="!calendar.from_hr" class="flex flex-wrap items-end gap-3">
                            <div class="grid gap-1.5 w-44">
                                <FieldLabel class="text-xs text-text-secondary">
                                    {{ label('admin.calendars.date') }}
                                </FieldLabel>
                                <DatePicker
                                    v-model="newDate"
                                    data-testid="profitability-holiday-date" />
                            </div>
                            <div class="grid gap-1.5 min-w-0 flex-1">
                                <FieldLabel
                                    for="profitability-holiday-name"
                                    class="text-xs text-text-secondary">
                                    {{ label('admin.calendars.holiday_name') }}
                                </FieldLabel>
                                <TextInput
                                    id="profitability-holiday-name"
                                    v-model="newName"
                                    :maxlength="NAME_MAX"
                                    :aria-invalid="addError !== null"
                                    data-testid="profitability-holiday-name"
                                    @keydown.enter.prevent="submitHoliday" />
                            </div>
                            <SecondaryButton
                                :icon="Plus"
                                :loading="adding"
                                :disabled="!canAdd"
                                data-testid="profitability-add-holiday"
                                @click="submitHoliday">
                                {{ label('admin.calendars.add_holiday') }}
                            </SecondaryButton>
                        </div>
                        <FieldError v-if="addError" data-testid="profitability-holiday-error">
                            {{ addError }}
                        </FieldError>
                        <FieldDescription v-if="!calendar.from_hr" class="text-text-secondary">
                            {{ label('admin.calendars.add_helper') }}
                        </FieldDescription>

                        <p
                            v-if="yearHolidays.length === 0"
                            class="text-sm text-text-secondary"
                            data-testid="profitability-holidays-empty">
                            {{ label('admin.calendars.holidays_empty', { year }) }}
                        </p>
                        <div v-else class="max-h-[60vh] overflow-y-auto">
                            <TooltipProvider>
                                <table
                                    class="w-full table-fixed"
                                    :aria-label="label('admin.calendars.holidays_legend')"
                                    data-testid="profitability-holidays">
                                    <tbody>
                                        <tr
                                            v-for="holiday in yearHolidays"
                                            :key="holiday.id"
                                            data-testid="profitability-holiday-row"
                                            :data-holiday-id="holiday.id">
                                            <td
                                                :class="[
                                                    CELL,
                                                    'w-40 tabular-nums whitespace-nowrap',
                                                ]">
                                                {{ holidayDate(holiday.date) }}
                                            </td>
                                            <td :class="CELL">
                                                <div class="flex items-center gap-2 min-w-0">
                                                    <span class="truncate" :title="holiday.name">
                                                        {{ holiday.name }}
                                                    </span>
                                                    <Tooltip v-if="holiday.is_weekend">
                                                        <TooltipTrigger as-child>
                                                            <span
                                                                tabindex="0"
                                                                class="shrink-0 rounded focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring">
                                                                <Badge
                                                                    tag="span"
                                                                    class="font-semibold text-text-secondary"
                                                                    data-testid="profitability-weekend-badge">
                                                                    {{
                                                                        label(
                                                                            'admin.calendars.weekend_badge'
                                                                        )
                                                                    }}
                                                                </Badge>
                                                            </span>
                                                        </TooltipTrigger>
                                                        <TooltipContent>
                                                            {{
                                                                label(
                                                                    'admin.calendars.weekend_tooltip'
                                                                )
                                                            }}
                                                        </TooltipContent>
                                                    </Tooltip>
                                                </div>
                                            </td>
                                            <td :class="[CELL, 'w-12 pr-0 text-right']">
                                                <Button
                                                    v-if="!calendar.from_hr"
                                                    variant="ghost"
                                                    size="icon"
                                                    type="button"
                                                    class="size-8"
                                                    :aria-label="
                                                        label(
                                                            'admin.calendars.delete_holiday_aria',
                                                            {
                                                                name: holiday.name,
                                                                date: holidayDate(holiday.date),
                                                            }
                                                        )
                                                    "
                                                    data-testid="profitability-delete-holiday"
                                                    @click="pending = holiday">
                                                    <Trash2 class="size-4" aria-hidden="true" />
                                                </Button>
                                            </td>
                                        </tr>
                                    </tbody>
                                </table>
                            </TooltipProvider>
                        </div>
                    </FieldSet>
                </div>
            </div>

            <AlertDialog :open="pending !== null" @update:open="onConfirmOpen">
                <AlertDialogContent data-testid="profitability-delete-holiday-confirm">
                    <AlertDialogHeader>
                        <AlertDialogTitle>
                            {{ label('admin.calendars.delete_holiday.title') }}
                        </AlertDialogTitle>
                        <AlertDialogDescription
                            data-testid="profitability-delete-holiday-confirm-body">
                            {{
                                label('admin.calendars.delete_holiday.body', {
                                    name: pending?.name ?? '',
                                    date: pending ? holidayDate(pending.date) : '',
                                })
                            }}
                        </AlertDialogDescription>
                    </AlertDialogHeader>
                    <AlertDialogFooter>
                        <AlertDialogCancel data-testid="profitability-delete-holiday-keep">
                            {{ label('admin.calendars.delete_holiday.keep') }}
                        </AlertDialogCancel>
                        <DangerButton
                            :disabled="deleting"
                            data-testid="profitability-delete-holiday-confirm-button"
                            @click="confirmDelete">
                            {{ label('admin.calendars.delete_holiday.confirm') }}
                        </DangerButton>
                    </AlertDialogFooter>
                </AlertDialogContent>
            </AlertDialog>
        </template>
        <template #footer>
            <SecondaryButton data-testid="profitability-calendar-close" @click="emit('close')">
                {{ label('admin.calendars.close') }}
            </SecondaryButton>
        </template>
    </DialogModal>
</template>
