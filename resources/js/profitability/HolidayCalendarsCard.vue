<script setup lang="ts">
import { computed, nextTick, ref } from 'vue';
import { CalendarDays, Plus } from '@lucide/vue';
import Card from '@/Components/Common/Card.vue';
import { CardTitle } from '@/packages/ui/src';
import DialogModal from '@/packages/ui/src/DialogModal.vue';
import LoadingSpinner from '@/packages/ui/src/LoadingSpinner.vue';
import PrimaryButton from '@/packages/ui/src/Buttons/PrimaryButton.vue';
import SecondaryButton from '@/packages/ui/src/Buttons/SecondaryButton.vue';
import TextInput from '@/packages/ui/src/Input/TextInput.vue';
import { FieldError, FieldLabel } from '@/packages/ui/src/field';
import { useNotificationsStore } from '@/utils/notification';
import HolidayCalendarDialog from './HolidayCalendarDialog.vue';
import { t, useProfitabilityProps } from './labels';
import { fieldError, useCalendarsQuery, useCreateCalendar, type CalendarRow } from './calendarsApi';

// Holiday calendars card of the Settings tab (PEOP-03, D-05, D-13): one calendar per location with
// every year's holidays; each person follows one calendar (set in the People table above). Creating
// a calendar goes straight on to its editor so the first holidays can be added at once (UI-SPEC 3b).
const profitability = useProfitabilityProps();
const labels = computed(() => profitability.value.labels ?? null);

function label(path: string, params?: Record<string, string | number>): string {
    return t(labels.value, path, params);
}

const { data, isPending } = useCalendarsQuery();
const calendars = computed<CalendarRow[]>(() => data.value?.calendars ?? []);

// Editor
const editingId = ref<string | null>(null);

function closeEditor() {
    editingId.value = null;
}

// Create dialog
const NAME_MAX = 120;
const createOpen = ref(false);
const newName = ref('');
const createError = ref<string | null>(null);
const create = useCreateCalendar();
const creating = computed(() => create.isPending.value);
const canCreate = computed(() => newName.value.trim() !== '' && !creating.value);
const nameInput = ref<InstanceType<typeof TextInput> | null>(null);

async function openCreate() {
    newName.value = '';
    createError.value = null;
    createOpen.value = true;
    await nextTick();
    nameInput.value?.focus();
}

function closeCreate() {
    if (creating.value) return;
    createOpen.value = false;
}

async function submitCreate() {
    const name = newName.value.trim();
    if (name === '' || creating.value) return;
    createError.value = null;
    try {
        const row = await create.mutateAsync(name);
        useNotificationsStore().addNotification('success', label('admin.calendars.toasts.created'));
        // The create dialog becomes the editor of the new calendar (UI-SPEC 3b).
        createOpen.value = false;
        editingId.value = row.id;
    } catch (error) {
        const message = fieldError(error, 'name');
        if (message !== null) {
            createError.value = message;
        } else {
            useNotificationsStore().addNotification('error', label('common.save_error'));
        }
    }
}

const HEAD = 'px-4 py-2 text-left text-xs font-medium text-text-secondary whitespace-nowrap';
const CELL = 'px-4 py-3 border-t border-row-separator text-sm text-text-primary align-middle';
const NUMBER_HEAD = `${HEAD} text-right`;
const NUMBER_CELL = `${CELL} text-right tabular-nums whitespace-nowrap`;
</script>

<template>
    <Card data-testid="profitability-holiday-calendars-card">
        <div class="px-4 pt-2">
            <CardTitle :title="label('admin.calendars.title')" :icon="CalendarDays">
                <template #actions>
                    <SecondaryButton
                        :icon="Plus"
                        data-testid="profitability-add-calendar"
                        @click="openCreate">
                        {{ label('admin.calendars.add') }}
                    </SecondaryButton>
                </template>
            </CardTitle>
        </div>
        <div
            v-if="isPending"
            class="flex justify-center items-center py-12"
            aria-busy="true"
            data-testid="profitability-calendars-loading">
            <LoadingSpinner />
        </div>
        <div v-else class="pb-2">
            <p class="px-4 pt-1 pb-3 text-sm text-text-secondary">
                {{ label('admin.calendars.helper') }}
            </p>
            <div class="overflow-x-auto">
                <table
                    class="w-full table-fixed"
                    :aria-label="label('admin.calendars.title')"
                    data-testid="profitability-calendars-table">
                    <thead>
                        <tr>
                            <th :class="HEAD">{{ label('admin.calendars.columns.calendar') }}</th>
                            <th :class="[NUMBER_HEAD, 'w-28']">
                                {{ label('admin.calendars.columns.holidays') }}
                            </th>
                            <th :class="[NUMBER_HEAD, 'w-28']">
                                {{ label('admin.calendars.columns.people') }}
                            </th>
                            <th class="w-24"></th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="calendar in calendars"
                            :key="calendar.id"
                            data-testid="profitability-calendar-row"
                            :data-calendar-id="calendar.id">
                            <td :class="CELL">
                                <span class="block truncate text-base" :title="calendar.name">
                                    {{ calendar.name }}
                                </span>
                            </td>
                            <td :class="NUMBER_CELL">{{ calendar.holidays_count }}</td>
                            <td :class="NUMBER_CELL">{{ calendar.people_count }}</td>
                            <td :class="[CELL, 'text-right whitespace-nowrap']"></td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

        <DialogModal :show="createOpen" max-width="lg" @close="closeCreate">
            <template #title>{{ label('admin.calendars.create_title') }}</template>
            <template #content>
                <form
                    id="profitability-create-calendar-form"
                    class="grid gap-1.5"
                    data-testid="profitability-create-calendar"
                    @submit.prevent="submitCreate">
                    <FieldLabel for="profitability-calendar-name" class="text-text-primary">
                        {{ label('admin.calendars.name') }}
                    </FieldLabel>
                    <TextInput
                        id="profitability-calendar-name"
                        ref="nameInput"
                        v-model="newName"
                        :maxlength="NAME_MAX"
                        required
                        :placeholder="label('admin.calendars.name_placeholder')"
                        :aria-invalid="createError !== null"
                        data-testid="profitability-calendar-name-input" />
                    <FieldError
                        v-if="createError"
                        data-testid="profitability-create-calendar-error">
                        {{ createError }}
                    </FieldError>
                </form>
            </template>
            <template #footer>
                <div class="flex items-center gap-2">
                    <SecondaryButton
                        data-testid="profitability-create-calendar-discard"
                        @click="closeCreate">
                        {{ label('common.discard_changes') }}
                    </SecondaryButton>
                    <PrimaryButton
                        type="submit"
                        form="profitability-create-calendar-form"
                        :loading="creating"
                        :disabled="!canCreate"
                        data-testid="profitability-create-calendar-submit">
                        {{ label('admin.calendars.create') }}
                    </PrimaryButton>
                </div>
            </template>
        </DialogModal>

        <HolidayCalendarDialog
            :show="editingId !== null"
            :calendar-id="editingId"
            @close="closeEditor" />
    </Card>
</template>
