<script setup lang="ts">
import AbsenceProjectsCard from './AbsenceProjectsCard.vue';
import ClosingSettingsCard from './ClosingSettingsCard.vue';
import HolidayCalendarsCard from './HolidayCalendarsCard.vue';
import HrSyncCard from './HrSyncCard.vue';
import ManagersSettingsCard from './ManagersSettingsCard.vue';
import PeopleSettingsCard from './PeopleSettingsCard.vue';
import ReminderSettingsCard from './ReminderSettingsCard.vue';

// The Settings tab of the Profitability page (D-12, D-16). ProfitabilityPage discovers this file by
// its `*View.vue` name and renders it only when the server lists the `settings` view, which it does
// for Owner and Admin alone; every endpoint behind it answers 404 to any other scope. People comes
// first: rows without a cost or working week are the focal point of the view. Holiday calendars
// (Phase 9, D-05) follow it, because each person is assigned one in the People table above. Month
// closing (Phase 9.1) and the reminder emails (Phase 11) come last: they are set once and rarely changed.
</script>

<template>
    <div data-testid="profitability-settings-view" class="space-y-6">
        <HrSyncCard />
        <PeopleSettingsCard />
        <HolidayCalendarsCard />
        <ManagersSettingsCard />
        <AbsenceProjectsCard />
        <ClosingSettingsCard />
        <ReminderSettingsCard />
    </div>
</template>
