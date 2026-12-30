<script setup lang="ts">
import { computed } from 'vue';
import { Link } from '@inertiajs/vue3';
import { Bell, CircleAlert, CircleCheck } from '@lucide/vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import Card from '@/Components/Common/Card.vue';
import PageTitle from '@/Components/Common/PageTitle.vue';
import MainContainer from '@/packages/ui/src/MainContainer.vue';
import SecondaryButton from '@/packages/ui/src/Buttons/SecondaryButton.vue';
import LoadingSpinner from '@/packages/ui/src/LoadingSpinner.vue';
import { t, useWorkPlanningProps } from './labels';
import { useRemindersQuery } from './remindersApi';

// The Notifications page (R-01): what the person has pending, each row opening the place to solve it.
// Nothing is marked as read: a solved item is simply not in the next answer.
const workPlanning = useWorkPlanningProps();

function label(path: string): string {
    return t(workPlanning.value.labels, `reminders.${path}`);
}

const { data, isPending, refetch } = useRemindersQuery({ fresh: true });
const items = computed(() => data.value ?? []);
</script>

<template>
    <AppLayout :title="label('title')">
        <div data-testid="reminders-page">
            <MainContainer class="py-5 border-b border-default-background-separator">
                <PageTitle :icon="Bell" :title="label('title')" />
            </MainContainer>
            <MainContainer class="pt-6 pb-12 space-y-4">
                <p class="text-sm text-text-secondary">{{ label('helper') }}</p>
                <div
                    v-if="isPending"
                    class="flex justify-center items-center py-12"
                    aria-busy="true"
                    data-testid="reminders-loading">
                    <LoadingSpinner />
                </div>
                <div
                    v-else-if="data === undefined"
                    role="alert"
                    class="flex flex-wrap items-center gap-3 text-sm text-text-secondary"
                    data-testid="reminders-error">
                    <CircleAlert class="size-4 shrink-0" aria-hidden="true" />
                    <span>{{ label('load_error') }}</span>
                    <SecondaryButton @click="refetch()">{{ label('try_again') }}</SecondaryButton>
                </div>
                <Card v-else-if="items.length > 0">
                    <ul class="divide-y divide-card-border">
                        <li
                            v-for="(item, index) in items"
                            :key="`${index}-${item.kind}`"
                            class="px-4 py-3 flex flex-wrap items-center justify-between gap-x-6 gap-y-2"
                            :data-kind="item.kind"
                            data-testid="reminder">
                            <div class="min-w-0">
                                <p class="text-sm font-medium text-text-primary break-words">
                                    {{ item.title }}
                                </p>
                                <p class="text-[13px] text-text-secondary break-words">
                                    {{ item.detail }}
                                </p>
                            </div>
                            <Link
                                :href="item.url"
                                :aria-label="`${item.action}: ${item.title}`"
                                class="text-sm font-medium text-text-primary underline underline-offset-4 shrink-0 rounded focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring">
                                {{ item.action }}
                            </Link>
                        </li>
                    </ul>
                </Card>
                <div
                    v-else
                    class="flex flex-col items-center gap-1 py-12 text-center"
                    data-testid="reminders-empty">
                    <CircleCheck class="size-6 text-icon-default" aria-hidden="true" />
                    <p class="text-sm font-medium text-text-primary">{{ label('empty_title') }}</p>
                    <p class="text-sm text-text-secondary">{{ label('empty_body') }}</p>
                </div>
            </MainContainer>
        </div>
    </AppLayout>
</template>
