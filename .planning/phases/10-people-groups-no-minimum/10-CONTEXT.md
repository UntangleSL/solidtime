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

## Change of source, 2026-12-29 (owner: "you can now connect your app to the HR app")

The HR app now has a read-only API with people, dated weekly hours, holiday calendars and approved
absences. D-01, D-04, O-06, O-08, O-09 and O-10 as written for Microsoft groups are replaced by:

- **D-06** People, weekly hours, holidays and absences come from the HR app. Microsoft 365 is only the sign-in.
- **N-01 Roles:** the API has no groups. New people enter as Employee; Owner/Admin change the role in Members.
  The sync never changes a role.
- **N-02 Matching:** by the HR id once linked; before that by address, then by the same local part in another
  allowed domain when exactly one member matches. The preview shows the match.
- **N-03 No minimum** follows the contract type: interns and freelancers. The type has no history: for someone
  with a contract date later than the entry date, the time in between is no minimum; a change of type seen
  later applies from the day it is seen (or the contract date).
- **N-04 Hours** replace the dates given by hand from the first HR date on. The chargeability target is ours: it is
  kept on every row and is null when nobody set it. The day after the exit date starts a 0 h week.
- **N-05 Holidays:** a calendar is taken over by HR id, or by the same name the first time. Only years for which the HR
  app has holidays are replaced.
- **N-06 Absences:** from the first day of the oldest month that is not final to the end of next year, replaced
  whole, overlapping ones merged. Days entered by hand stay and can be deleted.
- **N-07 Read only:** what came from the HR app can't be edited in solidtime, and linked people do not add days
  off here. Admin overrides (works these days, extra day off) stay.
- **N-08 Preview first**, then every hour by itself. Any error, or an empty people list, changes nothing and the
  card says why. O-07, O-11, O-12 and O-13 stand.

API facts: `GET /api/data/{people,hours,calendars,absences?from&to}`, bearer key; any answer other than 200 means "no
data", never "empty". Absences may overlap and do not say their kind. Dates may be null. Key and address are
environment variables (`HR_API_URL`, `HR_API_TOKEN`): the key is set by the owner in Dokploy, never here.

## Out of scope

Notifications, emails, removing people automatically, roles from groups, writing to the HR app or to
Microsoft 365.

## Constraints

No core file edited (docs/m365/TOUCHED-CORE-FILES.md). `app/Profitability` is not referenced from outside
its folder (ProfitabilityIsolationTest). Two new environment variables (HR_API_URL, HR_API_TOKEN). No names of people, no real group
names and no ids in the repository: it is public. Code is pushed once per finished wave after local
tests; documentation commits carry `[skip ci]`.
