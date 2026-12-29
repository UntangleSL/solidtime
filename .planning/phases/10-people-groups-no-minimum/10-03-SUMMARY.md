---
phase: 10-people-groups-no-minimum
plan: 03
status: complete
requirements: [USER-01, USER-02, USER-03, HRIS-01, HRIS-02]
---

# 10-03: Read the HR app

- `config/hr.php` (`HR_API_URL`, `HR_API_TOKEN`) and `app/Profitability/Hr/`: a client that reads the four lists completely or fails with a fixed reason, pure rules (who is who, working weeks, days off) and the sync service (one transaction, one run at a time per organization).
- Migration `2026_12_30_000002`: `hr_people`, `hr_syncs`, `from_hr` on working weeks and days off, `hr_id` on calendars.
- `profitability:sync-hr` every hour at minute 10; it does nothing before the first apply.
- `MicrosoftUserProvisioner::create()` is shared by the first sign-in and the sync.

## Decisions while building

- Groups are not in the HR API: everybody enters as Employee and roles are set in Members.
- A failure stores its reason and changes nothing. Logs and command output hold counts and reasons only.
- An open-ended absence is cut at the end of the window (31 December of next year); each run extends it.
- A linked person without hours in the HR app keeps the hours typed here, which stay editable until the HR app has some.
- A calendar name already used by another calendar here is not taken twice.

Commit: `0e47f3fb`. Unit tests (25), Pint and PHPStan pass. `HrSyncTest` and the migration need PostgreSQL: see 10-05.
