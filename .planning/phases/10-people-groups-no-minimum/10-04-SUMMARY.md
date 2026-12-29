---
phase: 10-people-groups-no-minimum
plan: 04
status: complete
requirements: [USER-01, USER-03, HRIS-01, HRIS-03]
---

# 10-04: HR card and read-only data

- Routes `profitability.settings.hr` (GET), `.preview` and `.sync` (POST), Owner and Admin only, 404 otherwise; a failed read answers 503 with its reason.
- `HrSyncCard.vue` is the first card of Settings: preview, apply, last read, why it failed.
- Read-only in the server (422) and on screen: calendars of the HR app, days off and weekly hours of linked people. The chargeability target stays editable, from a date on. Overrides stay.
- The `from_hr` and `hr_url` keys are sent only while the connection is configured, so without it nothing changes and everything can be edited again.

Commits: `0e47f3fb` (server side), `1b72acf6`, `de78c51f`. Vitest and types pass; feature tests run in CI (10-05).
