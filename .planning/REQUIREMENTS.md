# Requirements: solidtime × Microsoft 365 (Untangle fork)

**Defined:** 2026-10-19
**Core Value:** A user opens the solidtime calendar and their Outlook meetings are already there, so logging meeting time to the right project takes one click instead of re-typing it from Outlook.

## v1 Requirements

### Setup & Verification (SETUP)

- [x] **SETUP-01**: An Entra ID app registration exists for the Untangle tenant (Web platform, single tenant, tenant-wide access ("assignment required" = No; decision 2026-10-19: no Entra P1, Business Standard licences), redirect URIs for local + Dokploy, delegated scopes `openid profile email offline_access User.Read Calendars.Read`, admin consent granted) and its setup is documented in a runbook including client-secret expiry date
- [x] **SETUP-02**: Real Graph `calendarView` responses from an Untangle mailbox are recorded as test fixtures covering: single meeting, recurring series occurrences + exception, cancelled meeting, declined meeting, moved meeting, private meeting, all-day event, personal block without attendees
- [x] **SETUP-03**: A written decision documents the occurrence key, series key (`seriesMasterId` vs alternatives) and how cancelled/moved meetings appear, based on the fixtures

### Sign-in with Microsoft (AUTH)

- [x] **AUTH-01**: User can click "Sign in with Microsoft" on the login page and authenticate with their Untangle M365 account; email/password login keeps working unchanged
- [x] **AUTH-02**: Sign-in rejects accounts from other tenants, guest (B2B/#EXT#) users, and email domains outside the configured allowlist (default: `untanglegrowth.com` (primary) and `untangle.es`), with a clear error message
- [x] **AUTH-03**: On first Microsoft sign-in with no existing account, a solidtime user is created automatically (email verified, no password) and joined to the configured Untangle organization with the lowest (employee) role
- [x] **AUTH-04**: On first Microsoft sign-in where a verified non-placeholder solidtime user with the same email (case-insensitive) exists, the Microsoft identity is linked to that user instead of creating a duplicate; unverified password accounts are never silently linked
- [x] **AUTH-05**: Subsequent sign-ins match the user by Microsoft identity (`tid` + `oid`), not by email; concurrent first sign-ins never produce duplicate users
- [x] **AUTH-06**: Microsoft sign-in works even when public registration is disabled (`APP_ENABLE_REGISTRATION=off`/invite-only); Entra MFA is the second factor for Microsoft sign-ins
- [x] **AUTH-07**: User can see their Microsoft connection status in their profile and disconnect it; disconnecting deletes stored Microsoft tokens but keeps all time entries already created

### Token Security (SEC)

- [x] **SEC-01**: Microsoft access and refresh tokens are stored encrypted at rest in a dedicated table, never in `users`, the session, cache, logs, audits, API responses or Inertia props
- [x] **SEC-02**: Tokens are refreshed automatically before expiry; if refresh fails (revoked, expired, conditional access), the user sees a "reconnect Microsoft" prompt instead of an error
- [x] **SEC-03**: Deleting a user (or organization) removes their Microsoft identity, tokens, cached meetings, links and rules
- [x] **SEC-04**: An admin impersonating a user cannot trigger Graph calls with that user's Microsoft token

### Outlook Sync (SYNC)

- [x] **SYNC-01**: When the user opens the calendar, their Outlook meetings for the visible range are fetched from Microsoft Graph (read-only) without blocking the display of existing time entries
- [x] **SYNC-02**: User can press a "Sync" button to refresh meetings for the visible range; repeated presses/navigation are debounced and do not trigger Graph throttling
- [x] **SYNC-03**: Every timed meeting in the user's calendar is shown as a suggestion regardless of response status (organized, accepted, tentative, not responded); excluded: declined (Graph removes them), cancelled (`isCancelled`), all-day, and meetings marked private/confidential in Outlook. (Revised 2026-10-19: owner wants all meetings, not only accepted.)
- [x] **SYNC-04**: Meeting times are correct in the user's timezone, including across DST changes
- [x] **SYNC-05**: If Graph is unavailable, slow or throttled, the calendar still works and shows a non-blocking status message (last synced time / retry later)

### Meeting Suggestions in Calendar (CAL)

- [x] **CAL-01**: Eligible meetings render in the calendar week/day views as visually distinct "ghost" suggestion blocks that are not counted in tracked time, totals, reports or exports
- [x] **CAL-02**: Ghost blocks cannot be dragged/resized and do not interfere with creating or editing normal time entries in the calendar
- [x] **CAL-03**: Meetings are visible only to their owner (never to other members or managers) until converted to a time entry
- [x] **CAL-04**: User can dismiss a meeting suggestion so it stops appearing, and can show dismissed suggestions again to undo it

### Assign Meetings to Projects (ASGN)

- [x] **ASGN-01**: User can select a meeting suggestion and assign it to a project (from the hover tooltip or detail panel) (optionally task, tags, billable, description prefilled from the meeting subject), which creates a real time entry with the meeting's start/end
- [x] **ASGN-02**: Time entries created from meetings follow the same rules as manual entries (permissions, billable rates, rounding, overlap checks, project totals recalculation)
- [x] **ASGN-03**: A meeting occurrence can only be converted once; after conversion it no longer shows as a suggestion, and double clicks/concurrent requests never create duplicate entries
- [x] **ASGN-04**: User can multi-select several meeting suggestions and assign them all to a project in one action, seeing which succeeded and which failed
- [x] **ASGN-05**: Time entries created from meetings remain normal, fully editable/deletable time entries (deleting one makes the meeting a suggestion again)

### Smart Meeting Suggestions (RULE)

Revised 2026-11-17 (owner): instead of rules the user must create, assignments are learned from the user's own conversions. An AI "propose my week" button is deferred to v2 (PROD-05).

- [x] **RULE-01**: An occurrence of a recurring series in which the user already converted another occurrence shows pre-assigned with that series' last project, task, tags and billable, with no rule setup; the mini form opens prefilled with it
- [x] **RULE-02**: A pre-assigned meeting becomes a time entry only when the user confirms it: one click per meeting, or several at once (e.g. all pre-assigned meetings visible in the day/week)
- [x] **RULE-03**: For meetings without series history, the system suggests a project (and its client) learned from the user's own past conversions, using the organizer, attendee emails/domains and subject words; the mini form opens prefilled with the best suggestion and offers the next alternatives; suggestions never leave the server
- [x] **RULE-04**: From an occurrence of a recurring meeting, user can choose "always ignore this series" so its occurrences stop appearing as suggestions, and can undo it
- [x] **RULE-05**: User can see why a meeting is pre-assigned/suggested, change a series' assignment or make the system forget it; none of this ever changes time entries already created

### Out-of-Sync Detection (OSYNC)

- [x] **OSYNC-01**: For entries created from meetings whose recorded start is in the future or within the last 60 days, Outlook changes are checked on calendar sync and by a daily background job. A meeting that had already started is never flagged and its entry is never changed. If such a meeting was moved, it shows again at its new slot, where the user can create a second entry or move the existing one there.
- [x] **OSYNC-02**: For a meeting that had not started:
  - If it is moved and the entry still has the meeting's original times, the entry follows the new Outlook time automatically.
  - If the user had edited the entry's times, or the meeting was cancelled or removed, the entry is flagged "out of sync" with what changed, and a toolbar counter shows the number of flagged entries.
  - Entries are never deleted automatically. Subject or attendee changes, the user's own edits, and Graph errors never flag or change anything.

  (Revised 2026-11-23, owner.)
- [x] **OSYNC-03**: For a flagged entry, user can choose: keep as is (clears flag), adjust to the new Outlook time, or delete the entry

### Operations (OPS)

- [x] **OPS-01**: The M365 integration is configured entirely via environment variables (tenant, client id/secret, redirect URI, allowed domains list, target organization) and documented for the Dokploy deployment (HTTPS redirect URI behind proxy, trusted proxies)
- [x] **OPS-02**: The integration is disabled cleanly (no login button, no calendar overlay) when M365 env vars are not set
- [x] **OPS-03**: Fork code is isolated in its own module with a documented list of touched core files, and an upstream solidtime merge can be performed without conflicts beyond that list

### Calendar UX (UX)

Added by the owner after the Phase 3 UAT (2026-11-10); refined in Phase 3.1 discuss-phase.

- [x] **UX-01**: User can set persistent calendar view options: show/hide weekends and the visible start/end hour
- [x] **UX-02**: Meeting blocks are high-contrast and show more of the subject and time (reference: Clockify)
- [x] **UX-03**: On desktop, hovering a meeting shows its details in a tooltip (click still opens the panel; touch stays click-only)
- [x] **UX-04**: The right-click context menu is never hidden behind a tooltip/panel (it closes them or renders above)
- [x] **UX-05**: Mouse wheel / trackpad scroll and zoom navigate the calendar predictably
- [x] **UX-06**: After a manual Sync the remaining cooldown is visible, and automatic navigation syncs do not keep the Sync button disabled

### Appearance & Branding (BRAND)

Added by the owner 2026-11-10; refined in Phase 3.2 discuss-phase.

- [x] **BRAND-01**: Untangle brand colours are the default theme
- [x] **BRAND-02**: User can switch light/dark theme and choose a highlight (accent) colour, persisted per user
- [x] **BRAND-03**: Organization admin can upload/change the organization icon in workspace settings
- [x] **BRAND-04**: Theme/colour choices keep text and calendar blocks readable (contrast in light and dark)

### Project Hour Budgets (BUDG)

Added by the owner 2026-11-05; refined in Phase 8 discuss-phase 2026-11-27 (see 08-CONTEXT.md).

- [x] **BUDG-01**: An account manager (or Owner/Admin) can set a project's contract terms: service, amount sold (EUR) and hours per period, one-off or renewing monthly, quarterly or annually, with start date and optional end date
- [x] **BUDG-02**: A renewing project starts a new period automatically with the same terms until an end date is set or the project is archived; each period starts clean (no carry-over) and future-period terms can be changed
- [x] **BUDG-03**: Time entries on the project count against the period they fall into with no extra step; on a billable project every entry is billable
- [x] **BUDG-04**: A project manager can distribute a period's hours across its months (uneven allowed) and see planned vs consumed per month and the projection to the period close
- [x] **BUDG-05**: An Admin can set each person's hourly cost with an effective date; margins of past months keep the cost that applied then
- [x] **BUDG-06**: Account managers see, per client, money sold, cost, margin and hours of their clients' projects; Owner/Admin see all; employees see nothing new
- [x] **BUDG-07**: Project managers and account managers are assignments on projects and clients, without new core roles

### Chargeability (CHRG)

Added 2026-11-27 (owner merged it into Phase 8).

- [x] **CHRG-01**: An Admin can set each person's working week (hours) and chargeability target with an effective date
- [x] **CHRG-02**: Chargeability per person and period = billable hours / available hours, where time on the "Vacaciones" and "Festivo" projects reduces available hours
- [x] **CHRG-03**: A "Rentabilidad" page shows views by project, by client and by person (chargeability vs target), plus a summary on each project page

### People Assignment & Occupancy (PEOP)

Defined 2026-12-01 (Phase 9 discussion, owner).

- [x] **PEOP-01**: A project manager of a project (or Owner/Admin) assigns organization members to the project with planned hours per calendar month; the month's assigned total is compared with the project's monthly plan and a mismatch is shown as a warning
- [x] **PEOP-02**: An assignment that would put a person's total assigned hours for a month above their available hours for that month is rejected, stating the free hours; months that become over-allocated later are flagged, not changed
- [x] **PEOP-03**: An Admin creates holiday calendars (named dates) and assigns one to each person; each person marks their own days off without approval and Admin can edit anyone's
- [x] **PEOP-04**: A person's absent days are the holidays of their calendar plus their days off, minus per-person overrides that make a day a working day; available hours = working-week hours on weekdays minus absent days, and chargeability uses this instead of time logged on absence projects
- [x] **PEOP-05**: An "Occupancy" tab on the Profitability page shows, per person and month, available, assigned, logged and free/over hours (hours only); Owner/Admin and all project managers see every person
- [x] **PEOP-06**: An employee sees on their Dashboard, per project assigned to them this month, assigned, logged and remaining hours, and can manage their days off

### Way of Working (WORK)

- [x] **WORK-01**: Each person closes their own month, early or automatically when the close period ends (default 7 calendar days after month end, Europe/Madrid), and can reopen it until then; closed time cannot be created, deleted or resized by anyone except Owner/Admin
- [x] **WORK-02**: During the project review (default 23 calendar days after the close period) a person can move closed hours, or part of an entry, to another project without changing their total and without approval; afterwards only Owner/Admin can change them
- [x] **WORK-03**: Owner/Admin configure the close period, the review period and the first month the locks apply to; earlier months stay editable
- [x] **WORK-04**: Hours a person did not report (available minus logged, never below zero) show as "Missing hours", a calculated non-billable line; no time entries are created
- [x] **WORK-05**: A project manager sees per person assigned, logged and deviation for the month, its state (provisional, in review, final) and the hours moved between projects after the close
- [x] **WORK-06**: An employee sees on their Dashboard, per project, pace by elapsed working days and their unassigned hours; exceeding an assignment is shown, never blocked
- [x] **WORK-07**: The Occupancy tab shows assigned % per person, team average, unassigned hours and past plan vs actual deviation

### People, Groups and No Minimum Hours (USER, FLEX)

Defined 2026-12-29 (Phase 10, owner).

- [ ] **USER-01**: People of the HR app exist in solidtime before their first sign-in, as Employee, and sign in as that same user; nothing is applied before Owner/Admin sees the list of changes. Roles are set in Members
- [ ] **USER-02**: Later changes in the HR app reach solidtime by themselves every hour; nobody is removed, brought back or given another role, and no hour is touched
- [ ] **USER-03**: When the HR app does not answer completely, nothing changes; Owner/Admin see why, and which people were skipped and for what reason
- [ ] **FLEX-01**: Interns, freelancers and other externals can have no minimum hours: they log time or not, and never get missing hours
- [ ] **FLEX-02**: A project manager can plan hours for them without a limit; without a plan, only what they report counts
- [ ] **FLEX-03**: Owner/Admin mark from which date a person has no minimum hours; it is shown as such, not as "working week not set"
- [ ] **HRIS-01**: Working week, holiday calendars and approved absences of each person are read from the HR app, which is their single source; in solidtime they become read-only
- [ ] **HRIS-02**: A change or cancellation in the HR app reaches solidtime without manual work, and an outage of the HR app never deletes data already received
- [ ] **HRIS-03**: Owner/Admin see which people could not be matched between the HR app and solidtime

### Reminders (Phase 11, owner decisions 2026-12-29 and 2026-12-30)

- [ ] **REMI-01**: A "Notifications" area in the app shows each person their pending items, according to their role and permissions; each one opens the place where it is solved
- [ ] **REMI-02**: A pending item leaves the list by itself when it is solved
- [ ] **REMI-03**: Each kind of reminder is in-app only, or in-app and email; email is kept for the few that matter and grouped in one message
- [ ] **REMI-04**: Each person chooses in their profile which reminder emails they receive; the in-app notifications stay
- [ ] **REMI-05**: Employees are reminded of hours to log, meetings to confirm and the month to close; project managers of plan and assignment gaps; Owner/Admin of missing configuration

## v2 Requirements

### Productivity

- **PROD-01**: "Confirm all pre-assigned this week" from a weekly summary
- **PROD-02**: ~~Last-used project hint for meetings with the same subject~~ (folded into RULE-03, 2026-11-17)
- **PROD-03**: Weekly email/notification of unassigned meetings
- **PROD-04**: Option to skip meetings with `showAs=free`
- **PROD-05**: "Propose my day/week" button where an AI agent (Claude API) reads unassigned meetings plus clients/projects and proposes assignments for review in the multi-assign screen (owner idea 2026-11-17; deferred until the history engine's hit rate is known)

### Sync

- **SYNC2-01**: Background periodic sync or Graph webhooks for near-real-time updates
- **SYNC2-02**: Additional/shared calendars beyond the primary calendar

### People data from the HR app (draft, owner request 2026-12-29, not discussed yet)


### Teams and roles (deferred, owner decision 2026-12-30)

- **TEAM-01**: Occupancy and profitability by team; the team comes from the HR app as one value per person, not from Microsoft 365 groups. After the reminders
- **ROLE-01**: A director role that sees the profitability of the whole company without administering the tool; when needed. Until then: everybody Employee plus project/account manager assignments, Admin only for who administers the tool

## Out of Scope

| Feature | Reason |
|---------|--------|
| Multi-tenant M365 (customers connecting their own tenant) | Only Untangle's tenant needed |
| Writing back to Outlook | Read-only integration |
| Auto-creating time entries without confirmation (meetings or rules) | User wants to confirm each occurrence |
| Auto-modifying/deleting entries when Outlook changes | Never lose or silently change logged hours |
| Showing private Outlook meetings | User decision: hide them entirely to avoid leaking titles |
| Disabling email/password login (SSO-only) | Both methods coexist |
| Google Calendar / CalDAV / ICS | Only Microsoft 365 needed |
| Subject/keyword-based auto-rules | Fragile; series rules cover the need |
| Manager view of other users' unassigned meetings | Privacy |
| Exposing M365 endpoints in public `/api/v1` | Keep fork out of the upstream OpenAPI spec |
| Upstreaming to solidtime-io | Fork-only feature |

## Traceability

| Requirement | Phase | Status |
|-------------|-------|--------|
| SETUP-01 | Phase 1 | Complete |
| SETUP-02 | Phase 1 | Complete |
| SETUP-03 | Phase 1 | Complete |
| AUTH-01 | Phase 2 | Complete |
| AUTH-02 | Phase 2 | Complete |
| AUTH-03 | Phase 2 | Complete |
| AUTH-04 | Phase 2 | Complete |
| AUTH-05 | Phase 2 | Complete |
| AUTH-06 | Phase 2 | Complete |
| AUTH-07 | Phase 2 | Complete |
| SEC-01 | Phase 2 | Complete |
| SEC-02 | Phase 3 | Complete |
| SEC-03 | Phase 7 | Complete |
| SEC-04 | Phase 7 | Complete |
| SYNC-01 | Phase 3 | Complete |
| SYNC-02 | Phase 3 | Complete |
| SYNC-03 | Phase 3 | Complete |
| SYNC-04 | Phase 3 | Complete |
| SYNC-05 | Phase 3 | Complete |
| CAL-01 | Phase 3 | Complete |
| CAL-02 | Phase 3 | Complete |
| CAL-03 | Phase 3 | Complete |
| CAL-04 | Phase 3 | Complete |
| ASGN-01 | Phase 4 | Complete |
| ASGN-02 | Phase 4 | Complete |
| ASGN-03 | Phase 4 | Complete |
| ASGN-04 | Phase 4 | Complete |
| ASGN-05 | Phase 4 | Complete |
| RULE-01 | Phase 5 | Complete |
| RULE-02 | Phase 5 | Complete |
| RULE-03 | Phase 5 | Complete |
| RULE-04 | Phase 5 | Complete |
| RULE-05 | Phase 5 | Complete |
| OSYNC-01 | Phase 6 | Complete |
| OSYNC-02 | Phase 6 | Complete |
| OSYNC-03 | Phase 6 | Complete |
| OPS-01 | Phase 2 | Complete |
| OPS-02 | Phase 7 | Complete |
| OPS-03 | Phase 7 | Complete |
| UX-01 | Phase 3.1 | Complete |
| UX-02 | Phase 3.1 | Complete |
| UX-03 | Phase 3.1 | Complete |
| UX-04 | Phase 3.1 | Complete |
| UX-05 | Phase 3.1 | Complete |
| UX-06 | Phase 3.1 | Complete |
| BRAND-01 | Phase 3.2 | Complete |
| BRAND-02 | Phase 3.2 | Complete |
| BRAND-03 | Phase 3.2 | Complete |
| BRAND-04 | Phase 3.2 | Complete |
| BUDG-01 | Phase 8 | Complete |
| BUDG-02 | Phase 8 | Complete |
| BUDG-03 | Phase 8 | Complete |
| BUDG-04 | Phase 8 | Complete |
| BUDG-05 | Phase 8 | Complete |
| BUDG-06 | Phase 8 | Complete |
| BUDG-07 | Phase 8 | Complete |
| CHRG-01 | Phase 8 | Complete |
| CHRG-02 | Phase 8 | Complete |
| CHRG-03 | Phase 8 | Complete |
| PEOP-01 | Phase 9 | Complete |
| PEOP-02 | Phase 9 | Complete |
| PEOP-03 | Phase 9 | Complete |
| PEOP-04 | Phase 9 | Complete |
| PEOP-05 | Phase 9 | Complete |
| PEOP-06 | Phase 9 | Complete |
| WORK-01 | Phase 9.1 | Complete |
| WORK-02 | Phase 9.1 | Complete |
| WORK-03 | Phase 9.1 | Complete |
| WORK-04 | Phase 9.1 | Complete |
| WORK-05 | Phase 9.1 | Complete |
| WORK-06 | Phase 9.1 | Complete |
| WORK-07 | Phase 9.1 | Complete |
| USER-01 | Phase 10 | Pending |
| USER-02 | Phase 10 | Pending |
| USER-03 | Phase 10 | Pending |
| FLEX-01 | Phase 10 | Pending |
| FLEX-02 | Phase 10 | Pending |
| FLEX-03 | Phase 10 | Pending |
| HRIS-01 | Phase 10 | Pending |
| HRIS-02 | Phase 10 | Pending |
| HRIS-03 | Phase 10 | Pending |
| REMI-01 | Phase 11 | Pending |
| REMI-02 | Phase 11 | Pending |
| REMI-03 | Phase 11 | Pending |
| REMI-04 | Phase 11 | Pending |
| REMI-05 | Phase 11 | Pending |

**Coverage:**
- v1 requirements: 86 total
- Mapped to phases: 86
- Unmapped: 0 ✓

---
*Requirements defined: 2026-10-19*
*Last updated: 2026-12-30 (REMI-01..05 moved from v2 to Phase 11; teams and director role deferred)*
