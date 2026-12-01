<script setup lang="ts">
import { computed } from 'vue';
import { CircleAlert } from '@lucide/vue';
import DialogModal from '@/packages/ui/src/DialogModal.vue';
import LoadingSpinner from '@/packages/ui/src/LoadingSpinner.vue';
import SecondaryButton from '@/packages/ui/src/Buttons/SecondaryButton.vue';
import { t, useProfitabilityProps } from './labels';
import { useCalendarQuery } from './calendarsApi';

// Editor of one holiday calendar (D-05, D-13, UI-SPEC 3c): one calendar per location holding every
// year. Each change saves on its own with its own toast (UI-D26), so the footer only closes.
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

const calendarId = computed(() => props.calendarId);
const { data: calendar, isPending, isError, refetch } = useCalendarQuery(calendarId);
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
                    v-else-if="isError"
                    class="flex flex-wrap items-center gap-3 text-sm text-text-secondary"
                    data-testid="profitability-calendar-error">
                    <CircleAlert class="size-4 shrink-0" aria-hidden="true" />
                    <span>{{ label('common.load_error') }}</span>
                    <SecondaryButton @click="refetch()">
                        {{ label('common.try_again') }}
                    </SecondaryButton>
                </div>
            </div>
        </template>
        <template #footer>
            <SecondaryButton data-testid="profitability-calendar-close" @click="emit('close')">
                {{ label('admin.calendars.close') }}
            </SecondaryButton>
        </template>
    </DialogModal>
</template>
