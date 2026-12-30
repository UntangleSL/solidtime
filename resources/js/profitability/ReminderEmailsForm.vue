<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { useQuery, useQueryClient } from '@tanstack/vue-query';
import ActionMessage from '@/Components/ActionMessage.vue';
import FormSection from '@/Components/FormSection.vue';
import SectionBorder from '@/Components/SectionBorder.vue';
import PrimaryButton from '@/packages/ui/src/Buttons/PrimaryButton.vue';
import { Checkbox } from '@/packages/ui/src';
import {
    Field,
    FieldContent,
    FieldDescription,
    FieldError,
    FieldLabel,
} from '@/packages/ui/src/field';
import { t, useWorkPlanningProps } from './labels';
import { fetchReminderEmails, saveReminderEmails } from './remindersApi';

// Profile section (R-06): which reminder emails the person wants. Hidden until the choice is loaded, so a
// save can never overwrite it with the defaults.
const workPlanning = useWorkPlanningProps();
const url = computed(() => workPlanning.value.urls?.reminder_emails ?? null);

function label(path: string): string {
    return t(workPlanning.value.labels, `reminders.${path}`);
}

const queryClient = useQueryClient();
const queryKey = ['reminder-emails'];
const { data } = useQuery({
    queryKey,
    queryFn: () => fetchReminderEmails(url.value as string),
    enabled: computed(() => url.value !== null),
});

const weekly = ref(true);
const closing = ref(true);
watch(
    data,
    (choice) => {
        if (choice === undefined) return;
        weekly.value = choice.weekly;
        closing.value = choice.closing;
    },
    { immediate: true }
);

const saving = ref(false);
const saved = ref(false);
const failed = ref(false);

async function save() {
    if (url.value === null || saving.value) return;
    saving.value = true;
    failed.value = false;
    try {
        const choice = { weekly: weekly.value, closing: closing.value };
        queryClient.setQueryData(queryKey, await saveReminderEmails(url.value, choice));
        saved.value = true;
        setTimeout(() => (saved.value = false), 2000);
    } catch {
        failed.value = true;
    } finally {
        saving.value = false;
    }
}
</script>

<template>
    <div v-if="data" data-testid="reminder-emails">
        <FormSection @submitted="save">
            <template #title>{{ label('emails.title') }}</template>

            <template #description>
                {{ label('emails.description') }}
                <template v-if="!data.enabled">{{ label('emails.off') }}</template>
            </template>

            <template #form>
                <div class="col-span-6 sm:col-span-4 space-y-4">
                    <Field orientation="horizontal">
                        <Checkbox
                            id="reminder_weekly_email"
                            v-model:checked="weekly"
                            :disabled="saving" />
                        <FieldContent>
                            <FieldLabel for="reminder_weekly_email">
                                {{ label('emails.weekly') }}
                            </FieldLabel>
                            <FieldDescription>{{ label('emails.weekly_help') }}</FieldDescription>
                        </FieldContent>
                    </Field>
                    <Field orientation="horizontal">
                        <Checkbox
                            id="reminder_closing_email"
                            v-model:checked="closing"
                            :disabled="saving" />
                        <FieldContent>
                            <FieldLabel for="reminder_closing_email">
                                {{ label('emails.closing') }}
                            </FieldLabel>
                            <FieldDescription>{{ label('emails.closing_help') }}</FieldDescription>
                        </FieldContent>
                    </Field>
                    <FieldError v-if="failed">{{ label('emails.save_error') }}</FieldError>
                </div>
            </template>

            <template #actions>
                <ActionMessage :on="saved" class="me-3">{{ label('emails.saved') }}</ActionMessage>
                <PrimaryButton :class="{ 'opacity-25': saving }" :disabled="saving">
                    {{ label('emails.save') }}
                </PrimaryButton>
            </template>
        </FormSection>

        <SectionBorder />
    </div>
</template>
