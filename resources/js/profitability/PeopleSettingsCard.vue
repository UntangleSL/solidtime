<script setup lang="ts">
import { computed, nextTick, ref } from 'vue';
import { CalendarOff, CircleAlert, Pencil, TriangleAlert, Users } from '@lucide/vue';
import Card from '@/Components/Common/Card.vue';
import { Badge, Button, CardTitle } from '@/packages/ui/src';
import LoadingSpinner from '@/packages/ui/src/LoadingSpinner.vue';
import SecondaryButton from '@/packages/ui/src/Buttons/SecondaryButton.vue';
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
import { capitalizeFirstLetter } from '@/utils/format';
import { useNotificationsStore } from '@/utils/notification';
import { useAssignPersonCalendar, useCalendarsQuery, type CalendarRow } from './calendarsApi';
import DaysOffDialog from './DaysOffDialog.vue';
import PersonSettingsDialog from './PersonSettingsDialog.vue';
import { readQueryParam, replaceQueryParam, t, useProfitabilityProps } from './labels';
import { usePeopleSettingsQuery, useSettingsFormat, type SettingsPerson } from './settingsApi';

// People card of the Settings tab (BUDG-05, CHRG-01): every member, placeholders included (their
// past hours still need a cost, A8), with the values in force today. Rows without an hourly cost or
// a working week are the focal point: "Not set" with the only amber icon of the view.
const profitability = useProfitabilityProps();
const labels = computed(() => profitability.value.labels ?? null);

function label(path: string, params?: Record<string, string | number>): string {
    return t(labels.value, path, params);
}

const format = useSettingsFormat();
const { data, isPending, isError, refetch } = usePeopleSettingsQuery();
const people = computed<SettingsPerson[]>(() => data.value ?? []);

// `?member=<id>` opens that person's dialog (the People view's "Set in Settings" link, 08-18).
const selectedId = ref<string | null>(readQueryParam('member'));
const selected = computed(
    () => people.value.find((person) => person.member_id === selectedId.value) ?? null
);

function edit(person: SettingsPerson) {
    selectedId.value = person.member_id;
}

function closeDialog() {
    selectedId.value = null;
    replaceQueryParam('member', null);
}

// Days off and overrides of one person (D-06, D-07): the days off dialog in admin mode. Closing it
// returns the focus to the row's button.
const daysOffPerson = ref<SettingsPerson | null>(null);
let daysOffTrigger: HTMLElement | null = null;

function openDaysOff(person: SettingsPerson, event: MouseEvent) {
    daysOffTrigger = event.currentTarget instanceof HTMLElement ? event.currentTarget : null;
    daysOffPerson.value = person;
}

function closeDaysOff() {
    daysOffPerson.value = null;
    const trigger = daysOffTrigger;
    daysOffTrigger = null;
    void nextTick(() => trigger?.focus());
}

// Holiday calendar per person (UI-D20, D-05, D-13): an inline select that saves on change. "No
// calendar" is a legal state (the person simply has no holidays), so it stays neutral: no amber icon
// and no "Not set". Reka's Select needs a non-empty value, hence the sentinel for "No calendar".
const NO_CALENDAR = 'none';
const calendarsQuery = useCalendarsQuery();
const calendars = computed<CalendarRow[]>(() => calendarsQuery.data.value?.calendars ?? []);
const hasCalendars = computed(() => calendars.value.length > 0);
const calendarOf = computed(() => {
    const links = new Map<string, string | null>();
    for (const link of calendarsQuery.data.value?.member_calendars ?? []) {
        links.set(link.member_id, link.calendar_id);
    }
    return links;
});

// The value chosen while its request runs; cleared once the server answers (a success refetches the
// calendars first, so the select never flickers back; an error returns to the server value).
const pendingCalendar = ref<Record<string, string | null>>({});
const assignCalendar = useAssignPersonCalendar();

function isSavingCalendar(memberId: string): boolean {
    return Object.prototype.hasOwnProperty.call(pendingCalendar.value, memberId);
}

function currentCalendar(memberId: string): string | null {
    if (isSavingCalendar(memberId)) return pendingCalendar.value[memberId] ?? null;
    const calendarId = calendarOf.value.get(memberId) ?? null;
    return calendars.value.some((calendar) => calendar.id === calendarId) ? calendarId : null;
}

/** The HR app says which calendar a linked person follows; the server refuses a change here. */
function isHrCalendar(person: SettingsPerson): boolean {
    const calendarId = calendarOf.value.get(person.member_id) ?? null;
    return (
        person.from_hr === true &&
        calendars.value.some((calendar) => calendar.id === calendarId && calendar.from_hr === true)
    );
}

function calendarValue(memberId: string): string | undefined {
    if (!hasCalendars.value) return undefined;
    return currentCalendar(memberId) ?? NO_CALENDAR;
}

function withoutPending(memberId: string) {
    const next = { ...pendingCalendar.value };
    delete next[memberId];
    pendingCalendar.value = next;
}

// The PUT names the row's member id from the server list (T-09-35).
async function changeCalendar(person: SettingsPerson, value: unknown) {
    if (typeof value !== 'string' || isSavingCalendar(person.member_id)) return;
    const calendarId = value === NO_CALENDAR ? null : value;
    if (calendarId === currentCalendar(person.member_id)) return;
    pendingCalendar.value = { ...pendingCalendar.value, [person.member_id]: calendarId };
    try {
        await assignCalendar.mutateAsync({ memberId: person.member_id, calendarId });
        useNotificationsStore().addNotification(
            'success',
            label('admin.calendars.toasts.person_updated')
        );
    } catch {
        useNotificationsStore().addNotification('error', label('common.save_error'));
    } finally {
        withoutPending(person.member_id);
    }
}

const WARNING = 'text-amber-800 dark:text-amber-400';
const HEAD = 'px-4 py-2 text-left text-xs font-medium text-text-secondary whitespace-nowrap';
const CELL = 'px-4 py-3 border-t border-row-separator text-sm text-text-primary align-middle';
const NUMBER_CELL = `${CELL} tabular-nums whitespace-nowrap`;
</script>

<template>
    <Card data-testid="profitability-settings-people">
        <div class="px-4 pt-2">
            <CardTitle :title="label('admin.settings.people_title')" :icon="Users" />
        </div>
        <div
            v-if="isPending"
            class="flex justify-center items-center py-12"
            aria-busy="true"
            data-testid="profitability-settings-people-loading">
            <LoadingSpinner />
        </div>
        <div
            v-else-if="isError"
            class="p-4 flex flex-wrap items-center gap-3 text-sm text-text-secondary"
            data-testid="profitability-settings-people-error">
            <CircleAlert class="size-4 shrink-0" aria-hidden="true" />
            <span>{{ label('common.load_error') }}</span>
            <SecondaryButton @click="refetch()">{{ label('common.try_again') }}</SecondaryButton>
        </div>
        <div v-else class="overflow-x-auto">
            <TooltipProvider>
                <table class="w-full" data-testid="profitability-settings-people-table">
                    <thead>
                        <tr>
                            <th :class="HEAD">
                                {{ label('admin.settings.people_columns.person') }}
                            </th>
                            <th :class="HEAD">{{ label('admin.settings.people_columns.role') }}</th>
                            <th :class="HEAD">
                                {{ label('admin.settings.people_columns.hourly_cost') }}
                            </th>
                            <th :class="HEAD">
                                {{ label('admin.settings.people_columns.working_week') }}
                            </th>
                            <th :class="HEAD">
                                {{ label('admin.settings.people_columns.target') }}
                            </th>
                            <th :class="HEAD">
                                {{ label('admin.settings.people_columns.since') }}
                            </th>
                            <th :class="HEAD">
                                {{ label('admin.calendars.person_column') }}
                            </th>
                            <th class="w-24"></th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="person in people"
                            :key="person.member_id"
                            data-testid="profitability-settings-person-row"
                            :data-member-id="person.member_id">
                            <td :class="CELL">
                                <div class="flex items-center gap-2 min-w-0">
                                    <span class="truncate" :title="person.name">{{
                                        person.name
                                    }}</span>
                                    <Badge
                                        v-if="person.is_placeholder"
                                        data-testid="profitability-former-member">
                                        {{ label('common.former_member') }}
                                    </Badge>
                                </div>
                            </td>
                            <td :class="[CELL, 'text-text-secondary']">
                                {{ capitalizeFirstLetter(person.role) }}
                            </td>
                            <td :class="NUMBER_CELL">
                                <template v-if="person.hourly_cost_cents !== null">
                                    {{
                                        label('admin.settings.per_hour', {
                                            value: format.money(person.hourly_cost_cents),
                                        })
                                    }}
                                </template>
                                <span
                                    v-else
                                    class="inline-flex items-center gap-1.5 text-text-secondary"
                                    data-testid="profitability-settings-not-set">
                                    {{ label('admin.settings.not_set') }}
                                    <Tooltip>
                                        <TooltipTrigger as-child>
                                            <TriangleAlert
                                                :class="['size-4', WARNING]"
                                                tabindex="0"
                                                :aria-label="
                                                    label('admin.settings.not_set_tooltip')
                                                " />
                                        </TooltipTrigger>
                                        <TooltipContent>
                                            {{ label('admin.settings.not_set_tooltip') }}
                                        </TooltipContent>
                                    </Tooltip>
                                </span>
                            </td>
                            <td :class="NUMBER_CELL">
                                <template v-if="person.no_minimum">
                                    {{ label('common.no_minimum') }}
                                </template>
                                <template v-else-if="person.weekly_seconds !== null">
                                    {{ format.hours(person.weekly_seconds) }}
                                </template>
                                <span
                                    v-else
                                    class="inline-flex items-center gap-1.5 text-text-secondary"
                                    data-testid="profitability-settings-not-set">
                                    {{ label('admin.settings.not_set') }}
                                    <Tooltip>
                                        <TooltipTrigger as-child>
                                            <TriangleAlert
                                                :class="['size-4', WARNING]"
                                                tabindex="0"
                                                :aria-label="
                                                    label('admin.settings.not_set_tooltip')
                                                " />
                                        </TooltipTrigger>
                                        <TooltipContent>
                                            {{ label('admin.settings.not_set_tooltip') }}
                                        </TooltipContent>
                                    </Tooltip>
                                </span>
                            </td>
                            <td :class="NUMBER_CELL">
                                <template v-if="person.target_percent !== null">
                                    {{ person.target_percent }} %
                                </template>
                                <template
                                    v-else-if="person.no_minimum || person.weekly_seconds !== null">
                                    --
                                </template>
                            </td>
                            <td :class="NUMBER_CELL">
                                <template v-if="person.since">{{
                                    format.date(person.since)
                                }}</template>
                            </td>
                            <td :class="CELL">
                                <Tooltip :disabled="hasCalendars">
                                    <TooltipTrigger as-child>
                                        <span
                                            class="inline-flex"
                                            :tabindex="hasCalendars ? undefined : 0"
                                            data-testid="profitability-settings-calendar-cell">
                                            <Select
                                                :model-value="calendarValue(person.member_id)"
                                                :disabled="
                                                    !hasCalendars ||
                                                    isHrCalendar(person) ||
                                                    isSavingCalendar(person.member_id)
                                                "
                                                @update:model-value="
                                                    changeCalendar(person, $event)
                                                ">
                                                <SelectTrigger
                                                    size="sm"
                                                    :class="[
                                                        'w-44',
                                                        currentCalendar(person.member_id) === null
                                                            ? 'text-text-secondary'
                                                            : 'text-text-primary',
                                                    ]"
                                                    :aria-label="
                                                        label(
                                                            'admin.calendars.person_select_aria',
                                                            { name: person.name }
                                                        )
                                                    "
                                                    data-testid="profitability-settings-person-calendar">
                                                    <SelectValue
                                                        class="truncate"
                                                        :placeholder="
                                                            label('admin.calendars.no_calendar')
                                                        " />
                                                </SelectTrigger>
                                                <SelectContent>
                                                    <SelectItem
                                                        :value="NO_CALENDAR"
                                                        class="text-text-secondary">
                                                        {{ label('admin.calendars.no_calendar') }}
                                                    </SelectItem>
                                                    <SelectItem
                                                        v-for="calendar in calendars"
                                                        :key="calendar.id"
                                                        :value="calendar.id">
                                                        {{ calendar.name }}
                                                    </SelectItem>
                                                </SelectContent>
                                            </Select>
                                        </span>
                                    </TooltipTrigger>
                                    <TooltipContent>
                                        {{ label('admin.calendars.create_first') }}
                                    </TooltipContent>
                                </Tooltip>
                            </td>
                            <td :class="[CELL, 'text-right']">
                                <div class="flex items-center justify-end gap-1">
                                    <Tooltip>
                                        <TooltipTrigger as-child>
                                            <Button
                                                variant="ghost"
                                                size="icon"
                                                class="size-8"
                                                :aria-label="
                                                    label('admin.days_off.open_aria', {
                                                        name: person.name,
                                                    })
                                                "
                                                data-testid="profitability-settings-days-off"
                                                @click="openDaysOff(person, $event)">
                                                <CalendarOff class="size-4" aria-hidden="true" />
                                            </Button>
                                        </TooltipTrigger>
                                        <TooltipContent>
                                            {{
                                                label('admin.days_off.open_aria', {
                                                    name: person.name,
                                                })
                                            }}
                                        </TooltipContent>
                                    </Tooltip>
                                    <Button
                                        variant="ghost"
                                        size="icon"
                                        class="size-8"
                                        :aria-label="
                                            label('admin.settings.edit_aria', { name: person.name })
                                        "
                                        data-testid="profitability-settings-edit-person"
                                        @click="edit(person)">
                                        <Pencil class="size-4" aria-hidden="true" />
                                    </Button>
                                </div>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </TooltipProvider>
        </div>
        <PersonSettingsDialog :show="selected !== null" :person="selected" @close="closeDialog" />
        <DaysOffDialog
            :show="daysOffPerson !== null"
            mode="admin"
            :member-id="daysOffPerson?.member_id ?? null"
            :member-name="daysOffPerson?.name ?? null"
            @close="closeDaysOff" />
    </Card>
</template>
