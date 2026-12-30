<?php

declare(strict_types=1);

namespace Tests\Feature\Profitability;

use App\Enums\Role;
use App\Models\Client;
use App\Models\Member;
use App\Models\Organization;
use App\Models\Project;
use App\Models\TimeEntry;
use App\Models\User;
use App\Profitability\Access\AccessScope;
use App\Profitability\Access\ProfitabilityAccess;
use App\Profitability\Enums\AbsenceOverrideKind;
use App\Profitability\Http\Controllers\AbsenceOverridesController;
use App\Profitability\Http\Controllers\ClosingSettingsController;
use App\Profitability\Http\Controllers\DaysOffController;
use App\Profitability\Http\Controllers\HolidayCalendarsController;
use App\Profitability\Http\Controllers\HrSyncController;
use App\Profitability\Http\Controllers\MonthClosingController;
use App\Profitability\Http\Controllers\MoveHoursController;
use App\Profitability\Http\Controllers\MyAssignmentsController;
use App\Profitability\Http\Controllers\OccupancyViewController;
use App\Profitability\Http\Controllers\PersonAllocationsController;
use App\Profitability\Http\Controllers\ProjectAllocationsController;
use App\Profitability\Http\Controllers\ProjectMonthReviewController;
use App\Profitability\Http\Controllers\RemindersController;
use App\Profitability\Http\Controllers\ReminderSettingsController;
use App\Profitability\Models\CalendarHoliday;
use App\Profitability\Models\ClientAccountManager;
use App\Profitability\Models\ClosingSetting;
use App\Profitability\Models\HolidayCalendar;
use App\Profitability\Models\MemberAbsenceOverride;
use App\Profitability\Models\MemberDayOff;
use App\Profitability\Models\MemberHolidayCalendar;
use App\Profitability\Models\MemberWorkWeek;
use App\Profitability\Models\ProjectAllocation;
use App\Profitability\Models\ProjectContract;
use App\Profitability\Models\ProjectManager;
use App\Profitability\Models\TimeEntryProjectMove;
use App\Profitability\Periods\PeriodMaterializer;
use App\Profitability\ProfitabilityServiceProvider;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCaseWithDatabase;

/**
 * Every Phase 9 and 9.1 planning route against every scope (D-03, D-09, D-10, Phase 8 D-16): Owner and Admin reach the
 * holiday calendars, the days off and overrides of any person, the allocations of every project, the
 * Occupancy view and its per-person allocations panel; the project manager of PA reaches PA's allocations,
 * the Occupancy view and the per-person panel (editing PA only); every member
 * reaches their own assignments, days off and months; only Owner and Admin reach the month closing
 * settings; everyone else gets a plain 404. AuthorizationMatrixTest
 * covers the Phase 8 routes; PLANNING_CONTROLLERS decides which routes belong here, so together the two
 * matrices cover every route of a profitability controller.
 *
 * Every request runs inside its own savepoint that is rolled back afterwards, so one scope's write never
 * changes what the next scope sees. Write bodies are valid, so the scope check and not the validation
 * answers. Hours only: no answer of any scope carries a money key, the employee never receives an
 * Admin's override note or another person's name, and the project manager never receives the name or id
 * of a project they do not manage.
 */
#[CoversClass(HolidayCalendarsController::class)]
#[CoversClass(DaysOffController::class)]
#[CoversClass(AbsenceOverridesController::class)]
#[CoversClass(ProjectAllocationsController::class)]
#[CoversClass(OccupancyViewController::class)]
#[CoversClass(MyAssignmentsController::class)]
#[CoversClass(PersonAllocationsController::class)]
#[CoversClass(MonthClosingController::class)]
#[CoversClass(MoveHoursController::class)]
#[CoversClass(ClosingSettingsController::class)]
#[CoversClass(ProjectMonthReviewController::class)]
#[CoversClass(HrSyncController::class)]
#[CoversClass(RemindersController::class)]
#[CoversClass(ReminderSettingsController::class)]
#[UsesClass(ProfitabilityAccess::class)]
#[UsesClass(AccessScope::class)]
#[UsesClass(HolidayCalendar::class)]
#[UsesClass(CalendarHoliday::class)]
#[UsesClass(MemberHolidayCalendar::class)]
#[UsesClass(MemberDayOff::class)]
#[UsesClass(MemberAbsenceOverride::class)]
#[UsesClass(MemberWorkWeek::class)]
#[UsesClass(ProjectAllocation::class)]
#[UsesClass(ProjectContract::class)]
#[UsesClass(ProjectManager::class)]
#[UsesClass(ClientAccountManager::class)]
#[UsesClass(ClosingSetting::class)]
#[UsesClass(TimeEntryProjectMove::class)]
#[UsesClass(PeriodMaterializer::class)]
#[UsesClass(ProfitabilityServiceProvider::class)]
class PlanningAuthorizationMatrixTest extends TestCaseWithDatabase
{
    private const int HOUR = 3600;

    /** The callers, in the order the matrix columns use (the same as AuthorizationMatrixTest). */
    private const array SCOPES = ['owner', 'admin', 'account_manager', 'project_manager', 'employee', 'manager', 'foreign_owner'];

    /** Owner and Admin only (Phase 8 D-16): holiday calendars, the days off and overrides of any person. */
    private const array FULL_ONLY = [
        'owner' => 'ok',
        'admin' => 'ok',
        'account_manager' => 404,
        'project_manager' => 404,
        'employee' => 404,
        'manager' => 404,
        'foreign_owner' => 404,
    ];

    /** The allocations of PA (D-03) and the Occupancy view (D-09): Owner, Admin and the project manager. */
    private const array PLANNERS = [
        'owner' => 'ok',
        'admin' => 'ok',
        'account_manager' => 404,
        'project_manager' => 'ok',
        'employee' => 404,
        'manager' => 404,
        'foreign_owner' => 404,
    ];

    /** The caller's own rows (D-10): every member of the organization, never an outsider. */
    private const array EVERY_MEMBER = [
        'owner' => 'ok',
        'admin' => 'ok',
        'account_manager' => 'ok',
        'project_manager' => 'ok',
        'employee' => 'ok',
        'manager' => 'ok',
        'foreign_owner' => 404,
    ];

    /** The caller's own choice of emails: it belongs to the user, not to an organization (Phase 11). */
    private const array EVERYONE = [...self::EVERY_MEMBER, 'foreign_owner' => 'ok'];

    /** The names of the callers: none of them except the employee's own may reach the employee. */
    private const array NAMES = [
        'owner' => 'Ottilie Ownerfield',
        'admin' => 'Adalbert Adminsky',
        'account_manager' => 'Agathe Accountwell',
        'project_manager' => 'Percival Planwright',
        'employee' => 'Edwina Employee',
        'manager' => 'Mortimer Managerson',
        'foreign_owner' => 'Fenella Foreignby',
    ];

    /** The Admin's note on the employee's extra day off (D-07, D-11): Owner and Admin only. */
    private const string NOTE = 'Zanzibar trip agreed with HR';

    /** The project the project manager does not manage (named to be unmistakable in any answer). */
    private const string PROJECT_B = 'Quokka Rebrand';

    /**
     * Every route of the fourteen planning controllers (41 routes; the per-person allocations of the
     * Occupancy panel joined on 2026-12-03, the caller's own months, "Move hours", the month closing
     * settings and the month review of a project with Phase 9.1, the HR app with Phase 10, the reminders with Phase 11): method, route parameters (route parameter => fixture
     * key; `{memberId}`, never `{member}`), body (a key of validBody() or null) and the expected status
     * per scope ('ok' is the route's `success` status). A new Phase 9 route must get a row here
     * (test_every_planning_route_is_in_the_matrix). Never weaken an expectation to make it pass: a
     * mismatch is a defect.
     */
    private const array MATRIX = [
        // 503: no HR app is configured here, so the two posts answer the reason (HrSyncTest has the rest)
        'profitability.settings.hr' => [
            'method' => 'GET',
            'params' => ['organization' => 'organization'],
            'body' => null,
            'success' => 200,
            'expect' => self::FULL_ONLY,
        ],
        'profitability.settings.hr.preview' => [
            'method' => 'POST',
            'params' => ['organization' => 'organization'],
            'body' => null,
            'success' => 503,
            'expect' => self::FULL_ONLY,
        ],
        'profitability.settings.hr.sync' => [
            'method' => 'POST',
            'params' => ['organization' => 'organization'],
            'body' => null,
            'success' => 503,
            'expect' => self::FULL_ONLY,
        ],
        'profitability.settings.closing' => [
            'method' => 'GET',
            'params' => ['organization' => 'organization'],
            'body' => null,
            'success' => 200,
            'expect' => self::FULL_ONLY,
        ],
        'profitability.settings.closing.update' => [
            'method' => 'PUT',
            'params' => ['organization' => 'organization'],
            'body' => 'closing',
            'success' => 204,
            'expect' => self::FULL_ONLY,
        ],
        'profitability.settings.reminders' => [
            'method' => 'GET',
            'params' => ['organization' => 'organization'],
            'body' => null,
            'success' => 200,
            'expect' => self::FULL_ONLY,
        ],
        'profitability.settings.reminders.update' => [
            'method' => 'PUT',
            'params' => ['organization' => 'organization'],
            'body' => 'reminders',
            'success' => 200,
            'expect' => self::FULL_ONLY,
        ],
        'profitability.settings.reminders.test' => [
            'method' => 'POST',
            'params' => ['organization' => 'organization'],
            'body' => null,
            'success' => 200,
            'expect' => self::FULL_ONLY,
        ],
        'profitability.me.reminders' => [
            'method' => 'GET',
            'params' => ['organization' => 'organization'],
            'body' => null,
            'success' => 200,
            'expect' => self::EVERY_MEMBER,
        ],
        'profitability.me.reminder_emails' => [
            'method' => 'GET',
            'params' => [],
            'body' => null,
            'success' => 200,
            'expect' => self::EVERYONE,
        ],
        'profitability.me.reminder_emails.update' => [
            'method' => 'PUT',
            'params' => [],
            'body' => 'reminder_emails',
            'success' => 200,
            'expect' => self::EVERYONE,
        ],
        'profitability.settings.calendars' => [
            'method' => 'GET',
            'params' => ['organization' => 'organization'],
            'body' => null,
            'success' => 200,
            'expect' => self::FULL_ONLY,
        ],
        'profitability.settings.calendars.store' => [
            'method' => 'POST',
            'params' => ['organization' => 'organization'],
            'body' => 'calendar_new',
            'success' => 201,
            'expect' => self::FULL_ONLY,
        ],
        'profitability.settings.calendars.show' => [
            'method' => 'GET',
            'params' => ['organization' => 'organization', 'calendar' => 'calendar'],
            'body' => null,
            'success' => 200,
            'expect' => self::FULL_ONLY,
        ],
        'profitability.settings.calendars.update' => [
            'method' => 'PUT',
            'params' => ['organization' => 'organization', 'calendar' => 'calendar'],
            'body' => 'calendar_rename',
            'success' => 200,
            'expect' => self::FULL_ONLY,
        ],
        'profitability.settings.calendars.destroy' => [
            'method' => 'DELETE',
            'params' => ['organization' => 'organization', 'calendar' => 'calendar'],
            'body' => null,
            'success' => 204,
            'expect' => self::FULL_ONLY,
        ],
        'profitability.settings.calendars.holidays.store' => [
            'method' => 'POST',
            'params' => ['organization' => 'organization', 'calendar' => 'calendar'],
            'body' => 'holiday',
            'success' => 201,
            'expect' => self::FULL_ONLY,
        ],
        'profitability.settings.calendars.holidays.destroy' => [
            'method' => 'DELETE',
            'params' => ['organization' => 'organization', 'calendar' => 'calendar', 'holiday' => 'holiday'],
            'body' => null,
            'success' => 204,
            'expect' => self::FULL_ONLY,
        ],
        'profitability.settings.people.calendar' => [
            'method' => 'PUT',
            'params' => ['organization' => 'organization', 'memberId' => 'project_manager_member'],
            'body' => 'person_calendar',
            'success' => 200,
            'expect' => self::FULL_ONLY,
        ],
        'profitability.me.days_off' => [
            'method' => 'GET',
            'params' => ['organization' => 'organization'],
            'body' => null,
            'success' => 200,
            'expect' => self::EVERY_MEMBER,
        ],
        'profitability.me.days_off.store' => [
            'method' => 'POST',
            'params' => ['organization' => 'organization'],
            'body' => 'day_off',
            'success' => 201,
            'expect' => self::EVERY_MEMBER,
        ],
        'profitability.me.days_off.destroy' => [
            'method' => 'DELETE',
            'params' => ['organization' => 'organization', 'dayOff' => 'day_off'],
            'body' => null,
            'success' => 204,
            // The employee's own day off: anyone else, Owner and Admin included, gets a plain 404 (IDOR)
            'expect' => ['owner' => 404, 'admin' => 404, 'account_manager' => 404, 'project_manager' => 404, 'employee' => 'ok', 'manager' => 404, 'foreign_owner' => 404],
        ],
        'profitability.settings.people.days_off' => [
            'method' => 'GET',
            'params' => ['organization' => 'organization', 'memberId' => 'employee_member'],
            'body' => null,
            'success' => 200,
            'expect' => self::FULL_ONLY,
        ],
        'profitability.settings.people.days_off.store' => [
            'method' => 'POST',
            'params' => ['organization' => 'organization', 'memberId' => 'employee_member'],
            'body' => 'day_off',
            'success' => 201,
            'expect' => self::FULL_ONLY,
        ],
        'profitability.settings.people.days_off.destroy' => [
            'method' => 'DELETE',
            'params' => ['organization' => 'organization', 'memberId' => 'employee_member', 'dayOff' => 'day_off'],
            'body' => null,
            'success' => 204,
            'expect' => self::FULL_ONLY,
        ],
        'profitability.settings.people.overrides' => [
            'method' => 'GET',
            'params' => ['organization' => 'organization', 'memberId' => 'employee_member'],
            'body' => null,
            'success' => 200,
            'expect' => self::FULL_ONLY,
        ],
        'profitability.settings.people.overrides.store' => [
            'method' => 'POST',
            'params' => ['organization' => 'organization', 'memberId' => 'employee_member'],
            'body' => 'override',
            'success' => 201,
            'expect' => self::FULL_ONLY,
        ],
        'profitability.settings.people.overrides.destroy' => [
            'method' => 'DELETE',
            'params' => ['organization' => 'organization', 'memberId' => 'employee_member', 'override' => 'override'],
            'body' => null,
            'success' => 204,
            'expect' => self::FULL_ONLY,
        ],
        'profitability.projects.allocations' => [
            'method' => 'GET',
            'params' => ['organization' => 'organization', 'project' => 'project_a'],
            'body' => null,
            'success' => 200,
            'expect' => self::PLANNERS,
        ],
        'profitability.projects.allocations.update' => [
            'method' => 'PUT',
            'params' => ['organization' => 'organization', 'project' => 'project_a'],
            'body' => 'allocation',
            'success' => 204,
            'expect' => self::PLANNERS,
        ],
        'profitability.projects.month_review' => [
            'method' => 'GET',
            // `month` is no segment of the path: it travels as the query string
            'params' => ['organization' => 'organization', 'project' => 'project_a', 'month' => 'review_month'],
            'body' => null,
            'success' => 200,
            'expect' => self::PLANNERS,
        ],
        'profitability.views.occupancy' => [
            'method' => 'GET',
            'params' => ['organization' => 'organization'],
            'body' => null,
            'success' => 200,
            'expect' => self::PLANNERS,
        ],
        'profitability.people.allocations' => [
            'method' => 'GET',
            'params' => ['organization' => 'organization', 'memberId' => 'employee_member'],
            'body' => null,
            'success' => 200,
            'expect' => self::PLANNERS,
        ],
        'profitability.people.allocations.update' => [
            'method' => 'PUT',
            'params' => ['organization' => 'organization', 'memberId' => 'employee_member'],
            'body' => 'person_allocation',
            'success' => 204,
            'expect' => self::PLANNERS,
        ],
        'profitability.me.assignments' => [
            'method' => 'GET',
            'params' => ['organization' => 'organization'],
            'body' => null,
            'success' => 200,
            'expect' => self::EVERY_MEMBER,
        ],
        'profitability.me.months' => [
            'method' => 'GET',
            'params' => ['organization' => 'organization'],
            'body' => null,
            'success' => 200,
            'expect' => self::EVERY_MEMBER,
        ],
        'profitability.me.months.show' => [
            'method' => 'GET',
            'params' => ['organization' => 'organization', 'month' => 'month'],
            'body' => null,
            'success' => 200,
            'expect' => self::EVERY_MEMBER,
        ],
        'profitability.me.months.close' => [
            'method' => 'POST',
            'params' => ['organization' => 'organization', 'month' => 'month'],
            'body' => null,
            'success' => 204,
            'expect' => self::EVERY_MEMBER,
        ],
        'profitability.me.months.reopen' => [
            'method' => 'DELETE',
            'params' => ['organization' => 'organization', 'month' => 'month'],
            'body' => null,
            'success' => 204,
            'expect' => self::EVERY_MEMBER,
        ],
        'profitability.me.months.entries' => [
            'method' => 'GET',
            'params' => ['organization' => 'organization', 'month' => 'month'],
            'body' => null,
            'success' => 200,
            'expect' => self::EVERY_MEMBER,
        ],
        'profitability.me.months.move' => [
            'method' => 'POST',
            'params' => ['organization' => 'organization', 'month' => 'month'],
            'body' => 'move',
            'success' => 204,
            // The body names the employee's own entry: for every other member it is a changed list (IDOR)
            'expect' => ['owner' => 422, 'admin' => 422, 'account_manager' => 422, 'project_manager' => 422, 'employee' => 'ok', 'manager' => 422, 'foreign_owner' => 404],
        ],
    ];

    /** Money must be absent, not null: no key at any depth may match this (keys only, never values). */
    private const string MONEY_KEY = '/(amount|cost|margin|revenue|cents)/i';

    protected function setUp(): void
    {
        parent::setUp();
        // 2027-03-10 11:00 in Europe/Madrid, a Wednesday: March 2027 is the current month
        Carbon::setTestNow('2027-03-10 10:00:00');
        // The reminder test route really sends: a delivering mailer, faked
        Mail::fake();
        Config::set('mail.default', 'smtp');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * One organization with client A (billable project PA under a monthly contract) and client B (project
     * PB), closing settings from January 2027, a holiday calendar with one holiday followed by the employee, a day off and an extra day off
     * with a note of the employee, a 40 h working week of the employee, allocations of the employee on PA
     * and PB this month, hours of the employee moved from PB to PA in February, one public project to move
     * hours to, and the seven callers.
     *
     * @return object{users: array<string, User>, ids: array<string, string>}
     */
    private function fixture(): object
    {
        $ownerData = $this->createUserWithRole(Role::Owner);
        $organization = $ownerData->organization;
        $ownerData->user->name = self::NAMES['owner'];
        $ownerData->user->save();
        $admin = $this->memberOf($organization, Role::Admin, self::NAMES['admin']);
        $accountManager = $this->memberOf($organization, Role::Employee, self::NAMES['account_manager']);
        $projectManager = $this->memberOf($organization, Role::Employee, self::NAMES['project_manager']);
        $employee = $this->memberOf($organization, Role::Employee, self::NAMES['employee']);
        $manager = $this->memberOf($organization, Role::Manager, self::NAMES['manager']);
        $foreign = $this->createUserWithRole(Role::Owner);
        $foreign->user->name = self::NAMES['foreign_owner'];
        $foreign->user->current_team_id = $organization->getKey();
        $foreign->user->save();

        $clientA = Client::factory()->forOrganization($organization)->create(['name' => 'Client A']);
        $clientB = Client::factory()->forOrganization($organization)->create(['name' => 'Client B']);
        $projectA = Project::factory()->forOrganization($organization)->forClient($clientA)->billable()->create(['name' => 'PA']);
        $projectB = Project::factory()->forOrganization($organization)->forClient($clientB)->billable()->create(['name' => self::PROJECT_B]);
        $this->contract($projectA);
        $this->closingSettings($organization);

        $this->assignProjectManager($projectA, $projectManager->member);
        $this->assignAccountManager($clientA, $accountManager->member);

        // The employee: 40 h a week, the Madrid calendar with a holiday on Friday 19 March, a day off on
        // 15-16 March, an extra day off with the Admin's note on 25 March, and hours on PA and PB this month
        $this->workWeek($employee->member);
        $calendar = new HolidayCalendar;
        $calendar->forceFill(['organization_id' => $organization->getKey(), 'name' => 'Madrid'])->save();
        $holiday = new CalendarHoliday;
        $holiday->forceFill([
            'organization_id' => $organization->getKey(),
            'calendar_id' => $calendar->getKey(),
            'date' => '2027-03-19',
            'name' => 'San Jose',
        ])->save();
        $link = new MemberHolidayCalendar;
        $link->forceFill([
            'organization_id' => $organization->getKey(),
            'member_id' => $employee->member->getKey(),
            'calendar_id' => $calendar->getKey(),
        ])->save();
        $dayOff = new MemberDayOff;
        $dayOff->forceFill([
            'organization_id' => $organization->getKey(),
            'member_id' => $employee->member->getKey(),
            'starts_on' => '2027-03-15',
            'ends_on' => '2027-03-16',
        ])->save();
        $override = new MemberAbsenceOverride;
        $override->forceFill([
            'organization_id' => $organization->getKey(),
            'member_id' => $employee->member->getKey(),
            'kind' => AbsenceOverrideKind::DayOff,
            'starts_on' => '2027-03-25',
            'ends_on' => '2027-03-25',
            'note' => self::NOTE,
        ])->save();
        $this->allocate($projectA, $employee->member, '2027-03-01', 20);
        $this->allocate($projectB, $employee->member, '2027-03-01', 10);
        $entry = TimeEntry::factory()->forMember($employee->member)->forProject($projectA)
            ->startWithDuration(Carbon::parse('2027-03-08 08:00:00', 'UTC'), 2 * self::HOUR)
            ->create(['description' => '']);
        $moveTarget = Project::factory()->forOrganization($organization)->isPublic()->create(['name' => 'Internal']);
        // PA's month review names this move to people who may see PB, and to no one else
        $move = new TimeEntryProjectMove([
            'member_id' => $employee->member->getKey(),
            'month' => '2027-02-01',
            'from_project_id' => $projectB->getKey(),
            'to_project_id' => $projectA->getKey(),
            'seconds' => 8 * self::HOUR,
        ]);
        $move->forceFill(['organization_id' => $organization->getKey()])->save();

        return (object) [
            'users' => [
                'owner' => $ownerData->user,
                'admin' => $admin->user,
                'account_manager' => $accountManager->user,
                'project_manager' => $projectManager->user,
                'employee' => $employee->user,
                'manager' => $manager->user,
                'foreign_owner' => $foreign->user,
            ],
            'ids' => [
                'organization' => (string) $organization->getKey(),
                'project_a' => (string) $projectA->getKey(),
                'project_b' => (string) $projectB->getKey(),
                'calendar' => (string) $calendar->getKey(),
                'holiday' => (string) $holiday->getKey(),
                'day_off' => (string) $dayOff->getKey(),
                'override' => (string) $override->getKey(),
                'project_manager_member' => (string) $projectManager->member->getKey(),
                'employee_member' => (string) $employee->member->getKey(),
                // The current month: open, so every member can close and reopen their own
                'month' => '2027-03',
                // February 2027 is in its project review
                'review_month' => '2027-02',
                'move_entry' => (string) $entry->getKey(),
                'move_target' => (string) $moveTarget->getKey(),
            ],
        ];
    }

    /**
     * A user who is a member of the organization with that role and has it as current organization.
     *
     * @return object{user: User, member: Member}
     */
    private function memberOf(Organization $organization, Role $role, string $name): object
    {
        $user = User::factory()->create(['name' => $name]);
        $member = Member::factory()->forUser($user)->forOrganization($organization)->role($role)->create();
        $user->currentOrganization()->associate($organization);
        $user->save();

        return (object) ['user' => $user, 'member' => $member];
    }

    private function contract(Project $project): void
    {
        $contract = new ProjectContract;
        $contract->forceFill([
            'organization_id' => $project->organization_id,
            'project_id' => $project->getKey(),
            'service' => 'SEO retainer',
            'schedule' => 'monthly',
            'starts_on' => '2027-01-01',
            'ends_on' => null,
            'amount_cents' => 300000,
            'budget_seconds' => 60 * self::HOUR,
        ])->save();
        $this->app->make(PeriodMaterializer::class)
            ->ensureThrough($contract, CarbonImmutable::createFromFormat('!Y-m-d', '2027-03-10', 'UTC') ?: CarbonImmutable::now());
    }

    private function closingSettings(Organization $organization): void
    {
        $setting = new ClosingSetting(['first_locked_month' => '2027-01-01']);
        $setting->forceFill(['organization_id' => $organization->getKey()])->save();
    }

    private function assignProjectManager(Project $project, Member $member): void
    {
        $assignment = new ProjectManager(['project_id' => $project->getKey(), 'member_id' => $member->getKey()]);
        $assignment->organization_id = $project->organization_id;
        $assignment->save();
    }

    private function assignAccountManager(Client $client, Member $member): void
    {
        $assignment = new ClientAccountManager(['client_id' => $client->getKey(), 'member_id' => $member->getKey()]);
        $assignment->organization_id = $client->organization_id;
        $assignment->save();
    }

    private function workWeek(Member $member): void
    {
        $week = new MemberWorkWeek;
        $week->forceFill([
            'organization_id' => $member->organization_id,
            'member_id' => $member->getKey(),
            'effective_from' => '2027-01-01',
            'weekly_seconds' => 40 * self::HOUR,
            'chargeability_target_percent' => 80,
        ])->save();
    }

    private function allocate(Project $project, Member $member, string $month, int $hours): void
    {
        $allocation = new ProjectAllocation;
        $allocation->forceFill([
            'organization_id' => $project->organization_id,
            'project_id' => $project->getKey(),
            'member_id' => $member->getKey(),
            'month' => $month,
            'planned_seconds' => $hours * self::HOUR,
        ])->save();
    }

    /**
     * A body each route accepts from a caller in scope, so validation never answers first.
     *
     * @param  array<string, string>  $ids
     * @return array<string, mixed>
     */
    private function validBody(string $key, array $ids): array
    {
        return match ($key) {
            // January 2027 is final on the fixture's day, so it is the only first month a save accepts
            'reminders' => ['enabled' => true],
            'reminder_emails' => ['weekly' => false, 'closing' => true],
            'closing' => ['close_days' => 7, 'review_days' => 23, 'first_month' => '2027-01'],
            'calendar_new' => ['name' => 'Barcelona'],
            'calendar_rename' => ['name' => 'Madrid capital'],
            'holiday' => ['date' => '2027-05-03', 'name' => 'Labour Day'],
            'person_calendar' => ['calendar_id' => $ids['calendar']],
            // Monday 22 and Tuesday 23 March: free for every caller, the employee included
            'day_off' => ['starts_on' => '2027-03-22', 'ends_on' => '2027-03-23'],
            // The employee works the San Jose holiday; a different kind from the stored extra day off
            'override' => ['kind' => AbsenceOverrideKind::Works->value, 'starts_on' => '2027-03-19', 'ends_on' => '2027-03-19', 'note' => 'Covers the release'],
            // 20 h in April: far below the employee's free hours (22 weekdays x 8 h)
            'allocation' => ['cells' => [
                ['member_id' => $ids['employee_member'], 'month' => '2027-04-01', 'planned_seconds' => 20 * self::HOUR],
            ]],
            // The employee's 20 h on PA in April, from the Occupancy panel: the same free hours
            'person_allocation' => ['cells' => [
                ['project_id' => $ids['project_a'], 'month' => '2027-04-01', 'planned_seconds' => 20 * self::HOUR],
            ]],
            // The employee's entry of 8 March to the public project
            'move' => ['entry_ids' => [$ids['move_entry']], 'project_id' => $ids['move_target']],
            default => $this->fail('No body for '.$key),
        };
    }

    /**
     * One request of a matrix row, as JSON.
     *
     * @param  array<string, string>  $ids
     * @return TestResponse<Response>
     */
    private function send(string $name, array $ids): TestResponse
    {
        $row = self::MATRIX[$name];
        $parameters = [];
        foreach ($row['params'] as $parameter => $key) {
            $parameters[$parameter] = $ids[$key];
        }
        $uri = route($name, $parameters, false);
        $body = $row['body'] === null ? [] : $this->validBody($row['body'], $ids);

        return match ($row['method']) {
            'GET' => $this->getJson($uri),
            'POST' => $this->postJson($uri, $body),
            'PUT' => $this->putJson($uri, $body),
            'DELETE' => $this->deleteJson($uri, $body),
        };
    }

    /**
     * Runs the request as the user inside a savepoint that is rolled back afterwards: no write survives.
     *
     * @param  callable(): TestResponse<Response>  $request
     * @return TestResponse<Response>
     */
    private function isolated(User $user, callable $request): TestResponse
    {
        DB::beginTransaction();
        try {
            $this->actingAs($user);

            return $request();
        } finally {
            DB::rollBack();
        }
    }

    /**
     * Every route of the matrix as one scope, each in its own rolled-back savepoint.
     *
     * @param  object{users: array<string, User>, ids: array<string, string>}  $fixture
     * @return array<string, TestResponse<Response>>
     */
    private function answersOf(object $fixture, string $scope): array
    {
        $answers = [];
        foreach (array_keys(self::MATRIX) as $name) {
            $answers[$name] = $this->isolated($fixture->users[$scope], fn (): TestResponse => $this->send($name, $fixture->ids));
        }

        return $answers;
    }

    public function test_every_planning_route_answers_as_the_matrix_says_for_every_scope(): void
    {
        // Arrange
        $fixture = $this->fixture();
        $ids = $fixture->ids;

        foreach (self::MATRIX as $name => $row) {
            foreach (self::SCOPES as $scope) {
                // Act
                $response = $this->isolated($fixture->users[$scope], fn (): TestResponse => $this->send($name, $ids));

                // Assert
                $expected = $row['expect'][$scope] === 'ok' ? $row['success'] : $row['expect'][$scope];
                $body = $row['body'] === null ? 'no body' : 'body '.$row['body'];
                $this->assertSame($expected, $response->status(), $name.' as '.$scope.' ('.$body.') must answer '.$expected
                    .' (got '.$response->status().': '.mb_substr((string) $response->getContent(), 0, 300).')');
            }
        }

        // Assert: the employee's own assignments name both projects with their hours this month
        $mine = $this->isolated($fixture->users['employee'], fn (): TestResponse => $this->send('profitability.me.assignments', $ids));
        $this->assertSame(
            [[$ids['project_a'], 20 * self::HOUR, 2 * self::HOUR], [$ids['project_b'], 10 * self::HOUR, 0]],
            array_map(fn (array $project): array => [$project['project_id'], $project['assigned_seconds'], $project['logged_seconds']], (array) $mine->json('data.projects')),
        );
    }

    public function test_every_planning_route_is_in_the_matrix(): void
    {
        // Arrange: every route of a profitability controller declared as a Phase 9 controller
        $names = [];
        $served = [];
        foreach (Route::getRoutes()->getRoutes() as $route) {
            $action = $route->getActionName();
            if (! str_starts_with($action, 'App\\Profitability\\Http\\Controllers\\')) {
                continue;
            }
            $controller = explode('@', $action, 2)[0];
            if (! in_array($controller, AuthorizationMatrixTest::PLANNING_CONTROLLERS, true)) {
                continue;
            }
            $names[] = (string) $route->getName();
            $served[$controller] = true;
        }
        sort($names);
        $expected = array_keys(self::MATRIX);
        sort($expected);

        // Assert: a new route of a Phase 9 controller breaks this equality until it gets a MATRIX row; a
        // route of any other profitability controller breaks AuthorizationMatrixTest's canary instead
        $this->assertSame($expected, $names, 'A new Phase 9 route needs a MATRIX row with its status for every scope');
        $this->assertCount(41, $names);
        foreach (AuthorizationMatrixTest::PLANNING_CONTROLLERS as $controller) {
            $this->assertArrayHasKey($controller, $served, $controller.' serves no route');
        }
        foreach (self::MATRIX as $name => $row) {
            $this->assertSame(self::SCOPES, array_keys($row['expect']), $name.' must name every scope in order');
        }
    }

    public function test_no_planning_answer_carries_a_money_key(): void
    {
        // Arrange
        $fixture = $this->fixture();
        $scanned = [];

        foreach (self::SCOPES as $scope) {
            foreach ($this->answersOf($fixture, $scope) as $name => $response) {
                if ($response->status() < 200 || $response->status() >= 300 || $response->status() === 204) {
                    continue;
                }

                // Assert: every 2xx JSON answer of every scope, keys at any depth
                $json = $response->json();
                $this->assertIsArray($json, $name.' as '.$scope);
                $this->assertNoKeyMatches($json, self::MONEY_KEY, $name.' as '.$scope);
                $scanned[$name] = true;
            }
        }

        // Assert: the scan is not vacuous, every route answering with a body was scanned
        $withBody = array_keys(array_filter(self::MATRIX, fn (array $row): bool => $row['success'] < 300 && $row['success'] !== 204));
        sort($withBody);
        $scannedNames = array_keys($scanned);
        sort($scannedNames);
        $this->assertNotSame([], $scannedNames);
        $this->assertSame($withBody, $scannedNames);
    }

    public function test_employee_answers_never_carry_override_notes_or_other_members(): void
    {
        // Arrange
        $fixture = $this->fixture();
        $others = array_values(array_diff_key(self::NAMES, ['employee' => true]));

        // Act
        $answers = $this->answersOf($fixture, 'employee');

        // Assert: no answer of the employee, whatever its status, carries the note or another person
        foreach ($answers as $name => $response) {
            $content = (string) $response->getContent();
            $this->assertStringNotContainsString(self::NOTE, $content, $name.' leaks the override note to the employee');
            foreach ($others as $other) {
                $this->assertStringNotContainsString($other, $content, $name.' leaks '.$other.' to the employee');
            }
        }

        // Assert: the extra day off itself reaches the employee, without its note
        $this->assertSame(
            [['starts_on' => '2027-03-25', 'ends_on' => '2027-03-25', 'working_days' => 1]],
            $answers['profitability.me.days_off']->json('data.admin_days_off'),
        );

        // Assert: the scan is not vacuous, the Owner's answers do carry the note and the other names
        $owner = $this->answersOf($fixture, 'owner');
        $this->assertStringContainsString(self::NOTE, (string) $owner['profitability.settings.people.overrides']->getContent());
        $occupancy = (string) $owner['profitability.views.occupancy']->getContent();
        foreach (['admin', 'account_manager', 'project_manager', 'manager'] as $scope) {
            $this->assertStringContainsString(self::NAMES[$scope], $occupancy, 'the Occupancy view lists '.$scope);
        }
    }

    public function test_project_manager_never_receives_names_of_projects_they_do_not_manage(): void
    {
        // Arrange
        $fixture = $this->fixture();
        $ids = $fixture->ids;

        // Act
        $answers = $this->answersOf($fixture, 'project_manager');

        // Assert: PB's name and id appear in no answer of the project manager, whatever its status
        foreach ($answers as $name => $response) {
            $content = (string) $response->getContent();
            $this->assertStringNotContainsString(self::PROJECT_B, $content, $name.' leaks the name of PB to the project manager');
            $this->assertStringNotContainsString($ids['project_b'], $content, $name.' leaks the id of PB to the project manager');
        }

        // Assert: the employee's hours on PB count as a bare total elsewhere on PA's card
        $candidates = (array) $answers['profitability.projects.allocations']->json('data.candidates');
        $employee = array_values(array_filter($candidates, fn (array $candidate): bool => $candidate['member_id'] === $ids['employee_member']));
        $this->assertCount(1, $employee);
        $this->assertSame(10 * self::HOUR, $employee[0]['months']['2027-03-01']['assigned_elsewhere_seconds']);

        // Assert: the person panel names PA (editable) and folds the employee's PB hours into a bare
        // "other projects" total (DC-1)
        $person = $answers['profitability.people.allocations'];
        $person->assertOk();
        $this->assertSame(
            [$ids['project_a']],
            array_map(fn (array $project): string => $project['project_id'], (array) $person->json('data.projects')),
        );
        $this->assertTrue($person->json('data.projects.0.can_edit'));
        $this->assertSame(['2027-03-01' => 10 * self::HOUR], $person->json('data.other_months'));

        // Assert: PA's month review holds the hours that came from PB, without saying from where
        $moves = (array) $answers['profitability.projects.month_review']->json('data.moves');
        $this->assertCount(1, $moves);
        $this->assertSame(['in', null, true, 8 * self::HOUR], [$moves[0]['direction'], $moves[0]['project_name'], $moves[0]['hidden'], $moves[0]['seconds']]);
        $ownerReview = $this->isolated($fixture->users['owner'], fn (): TestResponse => $this->send('profitability.projects.month_review', $ids));
        $this->assertSame(self::PROJECT_B, $ownerReview->json('data.moves.0.project_name'));

        // Assert: the scan is not vacuous, the employee's own assignments do name PB
        $mine = $this->isolated($fixture->users['employee'], fn (): TestResponse => $this->send('profitability.me.assignments', $ids));
        $this->assertStringContainsString(self::PROJECT_B, (string) $mine->getContent());
        $this->assertStringContainsString($ids['project_b'], (string) $mine->getContent());
    }

    /**
     * Fails when any key at any depth of the JSON matches the pattern: money must be absent, not null.
     *
     * @param  array<array-key, mixed>  $json
     */
    private function assertNoKeyMatches(array $json, string $pattern, string $path = ''): void
    {
        foreach ($json as $key => $value) {
            $keyPath = $path === '' ? (string) $key : $path.'.'.$key;
            $this->assertDoesNotMatchRegularExpression($pattern, (string) $key, 'Forbidden key at '.$keyPath);
            if (is_array($value)) {
                $this->assertNoKeyMatches($value, $pattern, $keyPath);
            }
        }
    }
}
