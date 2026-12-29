# Phase 10: People, Groups and No Minimum Hours - Context

**Status:** Ready for planning
**Origin:** owner messages of 2026-12-29 after the release of Phase 9.1.

## Goal

People of the team are already in solidtime, with the role that matches their Microsoft 365 group, and
those without minimum hours (interns, freelancers, externals) can be planned and can report without being
told that hours are missing. Keep it simple and light.

## Owner decisions

- **D-01:** Users are preloaded from the Microsoft 365 operation groups, and the groups drive permissions.
- **D-02:** The groups describe kinds of permission: one edits everything (contracts, costs, hours); one is
  trusted to manage projects and assign people; one has basic or read access; one is for infrastructure and
  does not operate the app. No rule is built around a named person.
- **D-03:** Interns, freelancers and other externals may log time or not. They have no minimum. If hours are
  defined for them, plan is compared with actual; otherwise what they report is what counts.
- **D-04:** The HR app will own working week, holidays and absences (HRIS-*, a later phase). Nothing here may
  make that harder.
- **D-05:** Notifications and emails are the next phase (REMI-*). This phase sends no email.

## Defaults adopted by the orchestrator (reported to the owner, open to change)

- **O-01 No minimum is dated.** It is a row of the person's working week history ("from this date, no
  minimum hours"), so an intern who becomes an employee keeps a correct past, and the reverse.
- **O-02** For a person without minimum in a whole month: available and missing hours are null (never 0), hours can
  be planned without a ceiling, no over-allocation warning, no chargeability, and they are left out of the
  team's available hours and team %. Their logged and planned hours still count in projects and totals.
- **O-03** Mixed month (the rule changes on day 15): available hours come from the ordinary days only, and
  planning has no ceiling and no over-allocation that month. Available and missing hours of those ordinary
  days are still shown. A range of the People view with any no-minimum day has no chargeability.
- **O-04** Their months still close on the same dates: closing protects past figures, and reports nothing
  as missing for them.
- **O-05** "No working week" (nobody set it) stays different from "No minimum hours" (decided).
- **O-06 Group to role** is chosen by Owner/Admin in Profitability > Settings: Admin, Manager or Employee.
  Never Owner. A person in several groups gets the highest role. No group name or id is in the code or in
  environment variables.
- **O-07 Preview first.** Nothing changes until Owner/Admin sees the list of changes and applies it. After
  the first apply a daily check keeps it up to date.
- **O-08** The group wins over a role changed by hand for people who came from a group. The Owner is never
  changed. Members who are in no group and never came from one are never changed.
- **O-09** Someone who leaves all the groups goes back to Employee. They are never removed, disabled or made a
  placeholder by the sync; an Admin does that in Members. Reason: any Untangle account can already sign in as
  Employee (AUTH-03), and an automatic removal after a wrong group edit would be expensive to undo.
- **O-10 Fail closed.** If Microsoft does not answer completely, or a mapped group that had people comes back
  empty or no longer exists, nothing changes and the card says why.
- **O-11** Guests, addresses outside the allowed domains and ambiguous or unverified accounts are skipped and
  listed with the reason.
- **O-12** Project manager and account manager stay per project and per client (Phase 8). A group gives the
  application role only.
- **O-13** Someone an Admin removed or deactivated in Members is never brought back by the sync, even if they
  are still in a group. They are listed as skipped (reason `former`). Reason: core's re-add deletes the
  placeholder member, and with it its cost rates, working weeks and planned hours.

## Microsoft Graph facts (Microsoft Learn, read 2026-12-29)

- App-only token: `POST https://login.microsoftonline.com/{tenant}/oauth2/v2.0/token`,
  `grant_type=client_credentials`, `scope=https://graph.microsoft.com/.default`.
- Needed APPLICATION permissions: `GroupMember.Read.All` (list groups and members) and `User.ReadBasic.All`
  (name, mail, user principal name of members). Without the second one members come back with null
  properties: a member with a null `userPrincipalName` is a missing-permission error, not a person to skip.
- `User.ReadBasic.All` does not cover `accountEnabled` or `userType`: guests are recognized by `#EXT#` in the
  user principal name. A disabled account cannot sign in anyway.
- The OData cast (`/transitiveMembers/microsoft.graph.user`) needs `ConsistencyLevel: eventual` and
  `$count=true`. Page size 100 by default, 999 at most; follow `@odata.nextLink`.
- A hidden-membership group needs one more permission: such groups are not supported (O-10 applies).
- Owner action before the first use: add both permissions to the existing registration and grant admin
  consent. Nothing else changes in Entra or in Dokploy.

## Out of scope

HR app connection, notifications, emails, removing people automatically, creating projects or tags from
groups, assigning project managers from groups, writing to Microsoft 365.

## Constraints

No core file edited (docs/m365/TOUCHED-CORE-FILES.md). `app/Profitability` is not referenced from outside
its folder (ProfitabilityIsolationTest). No new environment variable. No names of people, no real group
names and no ids in the repository: it is public. Code is pushed once per finished wave after local
tests; documentation commits carry `[skip ci]`.
