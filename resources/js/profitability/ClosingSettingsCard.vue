<script setup lang="ts">
import { computed, ref } from 'vue';
import { CalendarCheck, CircleAlert, Info, TriangleAlert } from '@lucide/vue';
import Card from '@/Components/Common/Card.vue';
import {
    AlertDialog,
    AlertDialogCancel,
    AlertDialogContent,
    AlertDialogDescription,
    AlertDialogFooter,
    AlertDialogHeader,
    AlertDialogTitle,
} from '@/Components/ui/alert-dialog';
import { CardTitle } from '@/packages/ui/src';
import DangerButton from '@/packages/ui/src/Buttons/DangerButton.vue';
import PrimaryButton from '@/packages/ui/src/Buttons/PrimaryButton.vue';
import SecondaryButton from '@/packages/ui/src/Buttons/SecondaryButton.vue';
import { FieldDescription, FieldError, FieldLabel } from '@/packages/ui/src/field';
import LoadingSpinner from '@/packages/ui/src/LoadingSpinner.vue';
import { NumberField, NumberFieldContent, NumberFieldInput } from '@/packages/ui/src/number-field';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/packages/ui/src/select';
import { useNotificationsStore } from '@/utils/notification';
import { formatDeadline } from './closingApi';
import { closingDates, closingEffects, type ClosingEffect } from './closingDates';
import { updateClosingSettings, useClosingSettingsQuery } from './closingSettingsApi';
import { formatMonth } from './format';
import { t, useProfitabilityProps } from './labels';
import {
    useInvalidateProfitability,
    useSettingsOrganizationUrl,
    validationErrors,
} from './settingsApi';

// Month closing (P-07, UI-SPEC Surface 5): how long people have to close a month, how long the project
// review lasts and the first month that closes. The card shows the resulting dates and what saving
// changes at once before anything is sent. Only a month that becomes final at once is confirmed,
// because that can't be undone (UI-D43). Owner and Admin only; the server re-checks every save.
const profitability = useProfitabilityProps();
const labels = computed(() => profitability.value.labels ?? null);

function label(path: string, params?: Record<string, string | number>): string {
    return t(labels.value, `admin.closing.${path}`, params);
}

function common(path: string): string {
    return t(labels.value, `common.${path}`);
}

const organizationUrl = useSettingsOrganizationUrl();
const invalidate = useInvalidateProfitability();
const { data, isPending, refetch } = useClosingSettingsQuery();

type Field = 'close_days' | 'review_days' | 'first_month';

const LIMITS = { close_days: [1, 28], review_days: [0, 90] } as const;

// Only what was changed here: everything else follows the server. A null length is an empty field.
const edits = ref<{
    close_days?: number | null;
    review_days?: number | null;
    first_month?: string;
}>({});
const serverErrors = ref<Partial<Record<Field, string>>>({});
const saving = ref(false);
const confirming = ref(false);

const closeDays = computed(() =>
    edits.value.close_days !== undefined ? edits.value.close_days : (data.value?.close_days ?? null)
);
const reviewDays = computed(() =>
    edits.value.review_days !== undefined
        ? edits.value.review_days
        : (data.value?.review_days ?? null)
);
const firstMonth = computed(() => edits.value.first_month ?? data.value?.first_month ?? null);

function isWholeInRange(value: number | null, field: 'close_days' | 'review_days'): boolean {
    const [min, max] = LIMITS[field];
    return value !== null && Number.isInteger(value) && value >= min && value <= max;
}

const closeValid = computed(() => isWholeInRange(closeDays.value, 'close_days'));
const reviewValid = computed(() => isWholeInRange(reviewDays.value, 'review_days'));

const errors = computed<Partial<Record<Field, string>>>(() => ({
    close_days: closeValid.value ? serverErrors.value.close_days : label('errors.close_days'),
    review_days: reviewValid.value ? serverErrors.value.review_days : label('errors.review_days'),
    first_month: serverErrors.value.first_month,
}));

const changed = computed(
    () =>
        data.value !== undefined &&
        (closeDays.value !== data.value.close_days ||
            reviewDays.value !== data.value.review_days ||
            firstMonth.value !== data.value.first_month)
);

/** The values a save would send, or null while one is missing or invalid. */
const next = computed(() => {
    if (!closeValid.value || !reviewValid.value || firstMonth.value === null) return null;
    return {
        closeDays: closeDays.value as number,
        reviewDays: reviewDays.value as number,
        firstMonth: firstMonth.value,
    };
});

const canSave = computed(() => changed.value && next.value !== null && !saving.value);

const preview = computed(() => {
    const values = next.value;
    if (data.value === undefined || values === null) return null;
    const month =
        values.firstMonth > data.value.current_month ? values.firstMonth : data.value.current_month;
    const dates = closingDates(month, values.closeDays, values.reviewDays);
    return {
        title: label('preview.title', { month: formatMonth(month) }),
        close: label('preview.close', { date: formatDeadline(dates.closesOn) }),
        review:
            values.reviewDays > 0
                ? label('preview.review', { date: formatDeadline(dates.reviewEndsOn) })
                : null,
        final: label('preview.final', { date: formatDeadline(dates.finalFrom) }),
    };
});

const effects = computed<ClosingEffect[]>(() => {
    if (data.value === undefined || next.value === null || !changed.value) return [];
    return closingEffects({
        today: data.value.today,
        currentMonth: data.value.current_month,
        selectableMonths: data.value.selectable_months,
        saved: data.value.months,
        next: next.value,
    });
});

function effectText(effect: ClosingEffect): string {
    return label(`effect.${effect.kind}`, {
        month: formatMonth(effect.month),
        date: effect.until === undefined ? '' : formatDeadline(effect.until),
    });
}

const WARNING = 'text-amber-800 dark:text-amber-400';

function isWarning(effect: ClosingEffect): boolean {
    return effect.kind === 'closes' || effect.kind === 'final';
}

const finalMonths = computed(() =>
    effects.value
        .filter((effect) => effect.kind === 'final')
        .map((effect) => formatMonth(effect.month))
        .join(', ')
);

const firstMonthHelper = computed(() => {
    const saved = data.value?.first_month ?? null;
    if (data.value?.first_month_fixed === true && saved !== null) {
        return label('first_month_fixed', { month: formatMonth(saved) });
    }
    return label(firstMonth.value === null ? 'not_set' : 'first_month_helper');
});

function setDays(field: 'close_days' | 'review_days', value: number | null) {
    edits.value = { ...edits.value, [field]: value };
    serverErrors.value = { ...serverErrors.value, [field]: undefined };
}

// The number field reports its value only on blur or Enter: read the text so the dates follow the typing
function onType(field: 'close_days' | 'review_days', event: Event) {
    const text = (event.target as HTMLInputElement).value.trim();
    const value = text === '' ? null : Number(text);
    if (value === null || Number.isFinite(value)) setDays(field, value);
}

function chooseMonth(value: unknown) {
    if (typeof value !== 'string') return;
    edits.value = { ...edits.value, first_month: value };
    serverErrors.value = { ...serverErrors.value, first_month: undefined };
}

function discard() {
    edits.value = {};
    serverErrors.value = {};
}

function requestSave() {
    if (!canSave.value) return;
    if (finalMonths.value !== '') {
        confirming.value = true;
        return;
    }
    void save();
}

async function save() {
    confirming.value = false;
    const url = organizationUrl.value;
    const values = next.value;
    if (url === null || values === null || saving.value) return;
    saving.value = true;
    serverErrors.value = {};
    try {
        await updateClosingSettings(url, {
            close_days: values.closeDays,
            review_days: values.reviewDays,
            first_month: values.firstMonth.slice(0, 7),
        });
        useNotificationsStore().addNotification('success', label('saved'));
        await invalidate();
        edits.value = {};
    } catch (error) {
        const fields = validationErrors(error) ?? {};
        serverErrors.value = {
            close_days: fields.close_days,
            review_days: fields.review_days,
            first_month: fields.first_month,
        };
        if (Object.values(serverErrors.value).every((message) => message === undefined)) {
            useNotificationsStore().addNotification('error', common('save_error'));
        }
    } finally {
        saving.value = false;
    }
}
</script>

<template>
    <Card data-testid="profitability-settings-closing">
        <div class="px-4 pt-2">
            <CardTitle :title="label('title')" :icon="CalendarCheck" />
        </div>
        <div
            v-if="isPending"
            class="flex justify-center items-center py-12"
            aria-busy="true"
            data-testid="profitability-settings-closing-loading">
            <LoadingSpinner />
        </div>
        <div
            v-else-if="data === undefined"
            class="p-4 flex flex-wrap items-center gap-3 text-sm text-text-secondary"
            data-testid="profitability-settings-closing-error">
            <CircleAlert class="size-4 shrink-0" aria-hidden="true" />
            <span>{{ common('load_error') }}</span>
            <SecondaryButton @click="refetch()">{{ common('try_again') }}</SecondaryButton>
        </div>
        <div v-else class="px-4 pt-1 pb-4 space-y-4">
            <p class="text-[13px] text-text-secondary">{{ label('helper') }}</p>

            <div class="flex flex-col gap-4 md:flex-row md:items-start md:gap-8">
                <div class="grid gap-1.5 content-start">
                    <FieldLabel for="closing-close-days" class="text-xs text-text-secondary">
                        {{ label('close_days') }}
                    </FieldLabel>
                    <div class="flex items-center gap-2">
                        <NumberField
                            id="closing-close-days"
                            class="w-20"
                            :model-value="closeDays"
                            :step-snapping="false"
                            :disabled="saving"
                            data-testid="profitability-closing-close-days"
                            @update:model-value="(value) => setDays('close_days', value ?? null)">
                            <NumberFieldContent>
                                <NumberFieldInput
                                    :aria-invalid="errors.close_days !== undefined"
                                    aria-describedby="closing-close-days-suffix"
                                    @input="(event: Event) => onType('close_days', event)" />
                            </NumberFieldContent>
                        </NumberField>
                        <span id="closing-close-days-suffix" class="text-sm text-text-secondary">
                            {{ label('close_days_suffix') }}
                        </span>
                    </div>
                    <FieldError
                        v-if="errors.close_days"
                        data-testid="profitability-closing-close-days-error">
                        {{ errors.close_days }}
                    </FieldError>
                </div>

                <div class="grid gap-1.5 content-start">
                    <FieldLabel for="closing-review-days" class="text-xs text-text-secondary">
                        {{ label('review_days') }}
                    </FieldLabel>
                    <div class="flex items-center gap-2">
                        <NumberField
                            id="closing-review-days"
                            class="w-20"
                            :model-value="reviewDays"
                            :step-snapping="false"
                            :disabled="saving"
                            data-testid="profitability-closing-review-days"
                            @update:model-value="(value) => setDays('review_days', value ?? null)">
                            <NumberFieldContent>
                                <NumberFieldInput
                                    :aria-invalid="errors.review_days !== undefined"
                                    aria-describedby="closing-review-days-suffix"
                                    @input="(event: Event) => onType('review_days', event)" />
                            </NumberFieldContent>
                        </NumberField>
                        <span id="closing-review-days-suffix" class="text-sm text-text-secondary">
                            {{ label('review_days_suffix') }}
                        </span>
                    </div>
                    <FieldError
                        v-if="errors.review_days"
                        data-testid="profitability-closing-review-days-error">
                        {{ errors.review_days }}
                    </FieldError>
                </div>

                <div class="grid gap-1.5 content-start">
                    <FieldLabel for="closing-first-month" class="text-xs text-text-secondary">
                        {{ label('first_month') }}
                    </FieldLabel>
                    <Select
                        :model-value="firstMonth ?? undefined"
                        :disabled="saving || data.first_month_fixed"
                        @update:model-value="chooseMonth">
                        <SelectTrigger
                            id="closing-first-month"
                            class="w-44"
                            aria-describedby="closing-first-month-helper"
                            data-testid="profitability-closing-first-month">
                            <SelectValue v-if="firstMonth">
                                {{ formatMonth(firstMonth) }}
                            </SelectValue>
                            <SelectValue v-else :placeholder="label('choose_month')" />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem
                                v-for="month in data.selectable_months"
                                :key="month"
                                :value="month">
                                {{ formatMonth(month) }}
                            </SelectItem>
                        </SelectContent>
                    </Select>
                    <FieldDescription
                        id="closing-first-month-helper"
                        class="text-xs"
                        data-testid="profitability-closing-first-month-helper">
                        {{ firstMonthHelper }}
                    </FieldDescription>
                    <FieldError
                        v-if="errors.first_month"
                        data-testid="profitability-closing-first-month-error">
                        {{ errors.first_month }}
                    </FieldError>
                </div>
            </div>

            <div role="status" aria-live="polite" class="space-y-3">
                <div
                    v-if="preview"
                    class="space-y-0.5 text-sm text-text-secondary"
                    data-testid="profitability-settings-closing-preview">
                    <p class="font-medium text-text-primary">{{ preview.title }}</p>
                    <p>{{ preview.close }}</p>
                    <p v-if="preview.review">{{ preview.review }}</p>
                    <p>{{ preview.final }}</p>
                </div>
                <ul v-if="effects.length > 0" class="space-y-1">
                    <li
                        v-for="effect in effects"
                        :key="effect.month"
                        :class="[
                            'flex items-start gap-2 text-[13px]',
                            isWarning(effect) ? WARNING : 'text-text-secondary',
                        ]"
                        :data-kind="effect.kind"
                        data-testid="profitability-settings-closing-effect">
                        <TriangleAlert
                            v-if="isWarning(effect)"
                            class="size-4 shrink-0 mt-0.5"
                            aria-hidden="true" />
                        <Info v-else class="size-4 shrink-0 mt-0.5" aria-hidden="true" />
                        <span>{{ effectText(effect) }}</span>
                    </li>
                </ul>
            </div>

            <p class="text-[13px] text-text-secondary">{{ label('rule') }}</p>

            <div class="flex flex-wrap items-center gap-2">
                <PrimaryButton
                    type="button"
                    :loading="saving"
                    :disabled="!canSave"
                    class="disabled:cursor-not-allowed disabled:opacity-50"
                    data-testid="profitability-settings-closing-save"
                    @click="requestSave">
                    {{ label('save') }}
                </PrimaryButton>
                <SecondaryButton
                    v-if="changed"
                    :disabled="saving"
                    data-testid="profitability-settings-closing-discard"
                    @click="discard">
                    {{ common('discard_changes') }}
                </SecondaryButton>
            </div>

            <AlertDialog :open="confirming" @update:open="(open: boolean) => (confirming = open)">
                <AlertDialogContent>
                    <AlertDialogHeader data-testid="profitability-settings-closing-confirm">
                        <AlertDialogTitle>
                            {{ label('confirm.title', { month: finalMonths }) }}
                        </AlertDialogTitle>
                        <AlertDialogDescription>
                            {{ label('confirm.body') }}
                        </AlertDialogDescription>
                    </AlertDialogHeader>
                    <AlertDialogFooter>
                        <AlertDialogCancel data-testid="profitability-settings-closing-keep">
                            {{ label('confirm.keep') }}
                        </AlertDialogCancel>
                        <DangerButton
                            data-testid="profitability-settings-closing-confirm-save"
                            @click="save">
                            {{ label('confirm.save') }}
                        </DangerButton>
                    </AlertDialogFooter>
                </AlertDialogContent>
            </AlertDialog>
        </div>
    </Card>
</template>
