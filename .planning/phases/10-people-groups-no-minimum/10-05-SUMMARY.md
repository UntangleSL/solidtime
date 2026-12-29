---
phase: 10-people-groups-no-minimum
plan: 05
status: deployed, owner steps pending
requirements: [USER-01, USER-02, USER-03, FLEX-01, FLEX-02, FLEX-03, HRIS-01, HRIS-02, HRIS-03]
---

# 10-05: Release

- CI on `8f590585`: PHPUnit (PostgreSQL), PHPStan, Pint, Vitest, types, lint, format, build and image green. Playwright: shard 3 failed once in the holiday calendar test (the date picker closed while the create dialog was closing), passed on a rerun of the same commit; the test now waits for that dialog to be gone.
- Deployed 2026-12-29: `sha-8f59058`; about half a minute of 502/404 while the containers were replaced. Rollback: `sha-268cd34`.
- The connection is not configured yet: it has never read the real HR app from solidtime.

## Owner steps pending

1. `HR_API_TOKEN` in the solidtime Environment and Deploy (docs/deploy/CONEXION-RRHH.md).
2. Preview, check the list, Apply; roles in Members.

## Not done

- Visual check at 375 px and 1280 px, light and dark, of the new screens.
