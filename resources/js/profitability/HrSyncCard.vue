<script setup lang="ts">
import { computed, ref } from 'vue';
import { CircleAlert, TriangleAlert, Users } from '@lucide/vue';
import Card from '@/Components/Common/Card.vue';
import { CardTitle } from '@/packages/ui/src';
import PrimaryButton from '@/packages/ui/src/Buttons/PrimaryButton.vue';
import SecondaryButton from '@/packages/ui/src/Buttons/SecondaryButton.vue';
import LoadingSpinner from '@/packages/ui/src/LoadingSpinner.vue';
import { useNotificationsStore } from '@/utils/notification';
import { getLocalizedDayJs } from '@/packages/ui/src/utils/time';
import {
    hrFailureReason,
    previewHr,
    syncHr,
    useHrStatusQuery,
    type HrPreview,
    type HrReason,
} from './hrSyncApi';
import { t, useProfitabilityProps } from './labels';
import { useInvalidateProfitability, useSettingsOrganizationUrl } from './settingsApi';

// HR app connection (N-07, N-08): people, weekly hours, holidays and days off are kept there. The first
// time nothing is written until the preview is applied; from then on the server reads it every hour and
// this card shows the last read or why it failed. Owner and Admin only; the server re-checks.
const profitability = useProfitabilityProps();
const labels = computed(() => profitability.value.labels ?? null);

function label(path: string, params?: Record<string, string | number>): string {
    return t(labels.value, `admin.hr.${path}`, params);
}

function common(path: string): string {
    return t(labels.value, `common.${path}`);
}

const organizationUrl = useSettingsOrganizationUrl();
const invalidate = useInvalidateProfitability();
const { data, isPending, refetch } = useHrStatusQuery();

const preview = ref<HrPreview | null>(null);
const failure = ref<HrReason | null>(null);
const running = ref<'preview' | 'sync' | null>(null);

function moment(iso: string): string {
    return getLocalizedDayJs(iso).format('D MMM YYYY, HH:mm');
}

const statusLine = computed(() => {
    if (data.value?.enabled !== true) return null;
    const last = data.value.last_success_at;
    return last === null ? null : label('last_success', { date: moment(last) });
});

/** The failure of the button just pressed, else the one of the last hourly run. */
const failureLine = computed(() => {
    if (failure.value !== null) return label(`reasons.${failure.value}`);
    const last = data.value?.last_failure ?? null;
    if (last === null) return null;
    return `${label('last_failure', { date: moment(last.at) })} ${label(`reasons.${last.reason}`)}`;
});

const groups = computed(() => {
    const plan = preview.value;
    if (plan === null) return [];
    return [
        {
            key: 'new',
            title: label('preview.new', { n: plan.new.length }),
            help: label('preview.new_help'),
            lines: plan.new.map((row) =>
                row.email === null ? row.name : `${row.name} · ${row.email}`
            ),
        },
        {
            key: 'matched',
            title: label('preview.matched', { n: plan.matched.length }),
            help: null,
            lines: plan.matched.map((row) => `${row.name} · ${row.member_email}`),
        },
        {
            key: 'skipped',
            title: label('preview.skipped', { n: plan.skipped.length }),
            help: null,
            lines: plan.skipped.map((row) => `${row.name}: ${label(`skip.${row.reason}`)}`),
        },
        {
            key: 'without_hours',
            title: label('preview.without_hours', { n: plan.without_hours.length }),
            help: label('preview.without_hours_help'),
            lines: plan.without_hours,
        },
    ].filter((group) => group.lines.length > 0);
});

async function run(action: 'preview' | 'sync') {
    const url = organizationUrl.value;
    if (url === null || running.value !== null) return;
    running.value = action;
    failure.value = null;
    try {
        if (action === 'preview') {
            preview.value = await previewHr(url);
        } else {
            await syncHr(url);
            preview.value = null;
            useNotificationsStore().addNotification('success', label('synced'));
            await invalidate();
        }
    } catch (error) {
        failure.value = hrFailureReason(error);
        if (action === 'sync') await refetch();
    } finally {
        running.value = null;
    }
}
</script>

<template>
    <Card data-testid="profitability-settings-hr">
        <div class="px-4 pt-2">
            <CardTitle :title="label('title')" :icon="Users" />
        </div>
        <div
            v-if="isPending"
            class="flex justify-center items-center py-12"
            aria-busy="true"
            data-testid="profitability-settings-hr-loading">
            <LoadingSpinner />
        </div>
        <div
            v-else-if="data === undefined"
            class="p-4 flex flex-wrap items-center gap-3 text-sm text-text-secondary"
            data-testid="profitability-settings-hr-error">
            <CircleAlert class="size-4 shrink-0" aria-hidden="true" />
            <span>{{ common('load_error') }}</span>
            <SecondaryButton @click="refetch()">{{ common('try_again') }}</SecondaryButton>
        </div>
        <p
            v-else-if="!data.configured"
            class="px-4 pt-1 pb-4 text-[13px] text-text-secondary"
            data-testid="profitability-settings-hr-off">
            {{ label('not_connected') }}
        </p>
        <div v-else class="px-4 pt-1 pb-4 space-y-4">
            <p class="text-[13px] text-text-secondary">
                {{ label(data.enabled ? 'helper' : 'helper_first', { host: data.host ?? '' }) }}
            </p>

            <div role="status" aria-live="polite" class="space-y-2">
                <p
                    v-if="statusLine"
                    class="text-sm text-text-primary tabular-nums"
                    data-testid="profitability-settings-hr-last">
                    {{ statusLine }}
                </p>
                <p
                    v-if="failureLine"
                    class="flex items-start gap-2 text-[13px] text-amber-800 dark:text-amber-400"
                    data-testid="profitability-settings-hr-failure">
                    <TriangleAlert class="size-4 shrink-0 mt-0.5" aria-hidden="true" />
                    <span>{{ failureLine }}</span>
                </p>
                <div
                    v-if="preview"
                    class="space-y-3 text-sm"
                    data-testid="profitability-settings-hr-preview">
                    <div
                        v-for="group in groups"
                        :key="group.key"
                        :data-group="group.key"
                        class="space-y-1">
                        <p class="font-medium text-text-primary">{{ group.title }}</p>
                        <p v-if="group.help" class="text-[13px] text-text-secondary">
                            {{ group.help }}
                        </p>
                        <ul class="space-y-0.5 text-text-secondary">
                            <li v-for="line in group.lines" :key="line" class="break-words">
                                {{ line }}
                            </li>
                        </ul>
                    </div>
                    <p class="text-text-secondary">
                        {{
                            label('preview.totals', {
                                linked: preview.linked,
                                absences: preview.absences,
                                holidays: preview.holidays,
                            })
                        }}
                    </p>
                    <p class="text-[13px] text-text-secondary">{{ label('preview.effect') }}</p>
                </div>
            </div>

            <div class="flex flex-wrap items-center gap-2">
                <PrimaryButton
                    v-if="data.enabled || preview"
                    type="button"
                    :loading="running === 'sync'"
                    :disabled="running !== null"
                    data-testid="profitability-settings-hr-sync"
                    @click="run('sync')">
                    {{ label(preview ? 'apply' : 'sync_now') }}
                </PrimaryButton>
                <SecondaryButton
                    :loading="running === 'preview'"
                    :disabled="running !== null"
                    data-testid="profitability-settings-hr-preview-button"
                    @click="run('preview')">
                    {{ label('preview_button') }}
                </SecondaryButton>
            </div>
        </div>
    </Card>
</template>
