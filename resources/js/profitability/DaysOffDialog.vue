<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { Plus, Trash2 } from '@lucide/vue';
import { Button } from '@/packages/ui/src';
import DialogModal from '@/packages/ui/src/DialogModal.vue';
import LoadingSpinner from '@/packages/ui/src/LoadingSpinner.vue';
import SecondaryButton from '@/packages/ui/src/Buttons/SecondaryButton.vue';
import DatePicker from '@/packages/ui/src/Input/DatePicker.vue';
import { FieldDescription, FieldLabel, FieldLegend, FieldSet } from '@/packages/ui/src/field';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/packages/ui/src/select';
import { useNotificationsStore } from '@/utils/notification';
import { t, useWorkPlanningProps } from './labels';
import {
    formatDayRange,
    nextWorkingDay,
    pickerValue,
    useAddDaysOff,
    useDaysOffQuery,
    useRemoveDaysOff,
    type DaysOffRange,
} from './daysOffApi';
import { pickerDate } from './settingsApi';

// Days off dialog (UI-SPEC Surface 4, D-06, D-10, PEOP-03, PEOP-06): "My days off" for every member,
// opened from the Dashboard card. Whole-day ranges, no approval; each add and each delete saves on its
// own with its own toast (UI-D26). Removal is not confirmed: adding the range again undoes it.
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

// Days-off copy travels in the workPlanning prop (UI-D23).
function label(path: string, params?: Record<string, string | number>): string {
    return t(workPlanning.value.labels ?? null, path, params);
}

const memberKey = computed(() => 'me');
const daysOffUrl = computed(() => workPlanning.value.urls?.days_off ?? null);

// null asks the server for its current year; the select then holds an explicit year.
const year = ref<number | null>(null);

const daysOffQuery = useDaysOffQuery(daysOffUrl, year, memberKey);
const payload = computed(() => daysOffQuery.data.value ?? null);
const today = computed(() => payload.value?.meta.today ?? null);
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

const title = computed(() => label('days_off.title_self'));

const calendarLine = computed(() => {
    const calendar = payload.value?.calendar ?? null;
    return calendar === null
        ? label('days_off.no_calendar_line')
        : label('days_off.calendar_line', { calendar: calendar.name });
});

// Add row: From and To default to the next working day after the server's today.
const from = ref<string | null>(null);
const to = ref<string | null>(null);

function resetDates() {
    const value = today.value === null ? null : pickerValue(nextWorkingDay(today.value));
    from.value = value;
    to.value = value;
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

watch(
    () => props.show,
    (open) => {
        if (open) resetDates();
    }
);

const addDaysOff = useAddDaysOff(daysOffUrl);
const removeDaysOff = useRemoveDaysOff(daysOffUrl);

const canAdd = computed(() => pickerDate(from.value) !== null && pickerDate(to.value) !== null);
const adding = computed(() => addDaysOff.isPending.value);

function toast(type: 'success' | 'error', message: string) {
    useNotificationsStore().addNotification(type, message);
}

async function add() {
    const startsOn = pickerDate(from.value);
    const endsOn = pickerDate(to.value);
    if (startsOn === null || endsOn === null || adding.value) return;
    try {
        await addDaysOff.mutateAsync({ starts_on: startsOn, ends_on: endsOn });
        toast('success', label('days_off.toasts.added'));
    } catch {
        // The typed dates stay so the user can try again.
        toast('error', label('days_off.save_error'));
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
    range: string;
    workingDays: number;
    past: boolean;
    source: DaysOffRange;
}

const rows = computed<ListRow[]>(() => {
    const data = payload.value;
    if (data === null) return [];
    return data.days_off.map((row) => ({
        key: row.id,
        range: formatDayRange(row.starts_on, row.ends_on),
        workingDays: row.working_days,
        past: row.ends_on < data.meta.today,
        source: row,
    }));
});

const loading = computed(() => daysOffQuery.isLoading.value && payload.value === null);
const failed = computed(() => daysOffQuery.isError.value && payload.value === null);

function retry() {
    void daysOffQuery.refetch();
}

function close() {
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
                        <div class="flex flex-wrap items-end gap-3">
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
                        <FieldDescription class="text-text-secondary">
                            {{ label('days_off.helper_self') }}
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
                                <Button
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
