<script setup lang="ts">
import { computed, ref } from 'vue';
import { useQueryClient } from '@tanstack/vue-query';
import { Bell, CircleAlert, TriangleAlert } from '@lucide/vue';
import Card from '@/Components/Common/Card.vue';
import { CardTitle } from '@/packages/ui/src';
import PrimaryButton from '@/packages/ui/src/Buttons/PrimaryButton.vue';
import SecondaryButton from '@/packages/ui/src/Buttons/SecondaryButton.vue';
import LoadingSpinner from '@/packages/ui/src/LoadingSpinner.vue';
import { getLocalizedDayJs } from '@/packages/ui/src/utils/time';
import { useNotificationsStore } from '@/utils/notification';
import { t, useProfitabilityProps } from './labels';
import { sendReminderTest, updateReminderSettings, useReminderSettingsQuery } from './remindersApi';
import { useSettingsOrganizationUrl } from './settingsApi';

// Reminder emails of the organization (R-07): off until somebody turns them on. The test goes only to the
// person who presses it, so the mail settings of the server can be checked first. Owner and Admin only.
const profitability = useProfitabilityProps();
const labels = computed(() => profitability.value.labels ?? null);

function label(path: string, params?: Record<string, string>): string {
    return t(labels.value, `admin.reminders.${path}`, params);
}

function common(path: string): string {
    return t(labels.value, `common.${path}`);
}

const organizationUrl = useSettingsOrganizationUrl();
const queryClient = useQueryClient();
const { data, isPending, refetch } = useReminderSettingsQuery();

const running = ref<'test' | 'switch' | null>(null);
const failure = ref<string | null>(null);

const status = computed(() => {
    const since = data.value?.enabled_at ?? null;
    return since === null
        ? label('is_off')
        : label('is_on', { date: getLocalizedDayJs(since).format('D MMM YYYY') });
});

async function run(action: 'test' | 'switch') {
    const url = organizationUrl.value;
    if (url === null || running.value !== null || data.value === undefined) return;
    const enable = data.value.enabled_at === null;
    running.value = action;
    failure.value = null;
    const { addNotification } = useNotificationsStore();
    try {
        if (action === 'test') {
            const email = await sendReminderTest(url);
            addNotification('success', label('test_sent', { email }));
        } else {
            await updateReminderSettings(url, enable);
            addNotification('success', label(enable ? 'turned_on' : 'turned_off'));
            await Promise.all([
                refetch(),
                queryClient.invalidateQueries({ queryKey: ['reminder-emails'] }),
            ]);
        }
    } catch {
        failure.value = action === 'test' ? label('test_failed') : common('save_error');
    } finally {
        running.value = null;
    }
}
</script>

<template>
    <Card data-testid="profitability-settings-reminders">
        <div class="px-4 pt-2">
            <CardTitle :title="label('title')" :icon="Bell" />
        </div>
        <div v-if="isPending" class="flex justify-center items-center py-12" aria-busy="true">
            <LoadingSpinner />
        </div>
        <div
            v-else-if="data === undefined"
            class="p-4 flex flex-wrap items-center gap-3 text-sm text-text-secondary">
            <CircleAlert class="size-4 shrink-0" aria-hidden="true" />
            <span>{{ common('load_error') }}</span>
            <SecondaryButton @click="refetch()">{{ common('try_again') }}</SecondaryButton>
        </div>
        <div v-else class="px-4 pt-1 pb-4 space-y-4">
            <p class="text-[13px] text-text-secondary">{{ label('helper') }}</p>
            <div role="status" aria-live="polite" class="space-y-2">
                <p
                    class="text-sm text-text-primary"
                    data-testid="profitability-settings-reminders-status">
                    {{ status }}
                </p>
                <p
                    v-if="failure"
                    class="flex items-start gap-2 text-[13px] text-amber-800 dark:text-amber-400"
                    data-testid="profitability-settings-reminders-failure">
                    <TriangleAlert class="size-4 shrink-0 mt-0.5" aria-hidden="true" />
                    <span>{{ failure }}</span>
                </p>
            </div>
            <div class="flex flex-wrap items-center gap-2">
                <SecondaryButton
                    :loading="running === 'test'"
                    :disabled="running !== null"
                    data-testid="profitability-settings-reminders-test"
                    @click="run('test')">
                    {{ label('test') }}
                </SecondaryButton>
                <PrimaryButton
                    v-if="data.enabled_at === null"
                    type="button"
                    :loading="running === 'switch'"
                    :disabled="running !== null"
                    data-testid="profitability-settings-reminders-switch"
                    @click="run('switch')">
                    {{ label('turn_on') }}
                </PrimaryButton>
                <SecondaryButton
                    v-else
                    :loading="running === 'switch'"
                    :disabled="running !== null"
                    data-testid="profitability-settings-reminders-switch"
                    @click="run('switch')">
                    {{ label('turn_off') }}
                </SecondaryButton>
            </div>
        </div>
    </Card>
</template>
