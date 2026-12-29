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
use App\Profitability\Absence\AbsenceLoader;
use App\Profitability\Absence\AbsenceResolver;
use App\Profitability\Access\AccessScope;
use App\Profitability\Access\ProfitabilityAccess;
use App\Profitability\Allocation\AllocationTotalsQuery;
use App\Profitability\Closing\ClosingCalendar;
use App\Profitability\Closing\ClosingSettings;
use App\Profitability\Closing\MissingHours;
use App\Profitability\Http\Controllers\OccupancyViewController;
use App\Profitability\Models\AbsenceProject;
use App\Profitability\Models\CalendarHoliday;
use App\Profitability\Models\ClientAccountManager;
use App\Profitability\Models\ClosingSetting;
use App\Profitability\Models\HolidayCalendar;
use App\Profitability\Models\MemberHolidayCalendar;
use App\Profitability\Models\MemberWorkWeek;
use App\Profitability\Models\ProjectAllocation;
use App\Profitability\Models\ProjectManager;
use App\Profitability\ProfitabilityServiceProvider;
use App\Profitability\Reporting\AvailabilityService;
use App\Profitability\Reporting\AvailableHoursCalculator;
use App\Profitability\Reporting\ConsumptionQuery;
use App\Profitability\Reporting\LoggedHoursQuery;
use App\Profitability\Reporting\OccupancyService;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use Tests\TestCaseWithDatabase;

/**
 * The Occupancy view (PEOP-05, D-09): per person and month, available hours from the one availability
 * pipeline, assigned hours on every project and logged work time (absence projects excluded, D-14/A7),
 * for Owner, Admin and every project manager. Hours only, never a project name (UI-D18).
 */
#[CoversClass(OccupancyViewController::class)]
#[CoversClass(OccupancyService::class)]
#[CoversClass(LoggedHoursQuery::class)]
#[UsesClass(AvailabilityService::class)]
#[UsesClass(AllocationTotalsQuery::class)]
#[UsesClass(AvailableHoursCalculator::class)]
#[UsesClass(AbsenceLoader::class)]
#[UsesClass(AbsenceResolver::class)]
#[UsesClass(HolidayCalendar::class)]
#[UsesClass(CalendarHoliday::class)]
#[UsesClass(MemberHolidayCalendar::class)]
#[UsesClass(MemberWorkWeek::class)]
#[UsesClass(ProjectAllocation::class)]
#[UsesClass(AbsenceProject::class)]
#[UsesClass(ProjectManager::class)]
#[UsesClass(ClientAccountManager::class)]
#[UsesClass(ProfitabilityAccess::class)]
#[UsesClass(AccessScope::class)]
#[UsesClass(ConsumptionQuery::class)]
#[UsesClass(ClosingSettings::class)]
#[UsesClass(ClosingCalendar::class)]
#[UsesClass(ClosingSetting::class)]
#[UsesClass(MissingHours::class)]
#[UsesClass(ProfitabilityServiceProvider::class)]
class OccupancyViewTest extends TestCaseWithDatabase
{
    private const int HOUR = 3600;

    private const string MONEY_KEY = '/(amount|cost|margin|revenue|cents|rate)/i';

    protected function setUp(): void
    {
        parent::setUp();
        // Wednesday 10 March 2027, 11:00 in Madrid: the current month is March 2027 (23 weekdays)
        Carbon::setTestNow('2027-03-10 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * createUserWithRole associates the current organization of a non-owner without saving it.
     */
    private function actAs(User $user): void
    {
        $user->save();
        $this->actingAs($user);
    }

    private function getOccupancy(Organization $organization, ?string $from = null, int|string|null $months = null): TestResponse
    {
        $parameters = ['organization' => $organization->getKey()];
        if ($from !== null) {
            $parameters['from'] = $from;
        }
        if ($months !== null) {
            $parameters['months'] = $months;
        }

        return $this->getJson(route('profitability.views.occupancy', $parameters, false));
    }

    private function workWeek(Member $member, string $effectiveFrom, int $weeklyHours): MemberWorkWeek
    {
        return MemberWorkWeek::query()->create([
            'organization_id' => $member->organization_id,
            'member_id' => $member->getKey(),
            'effective_from' => $effectiveFrom,
            'weekly_seconds' => $weeklyHours * self::HOUR,
            'chargeability_target_percent' => 75,
        ]);
    }

    /**
     * No minimum hours from a date on (O-01).
     */
    private function noMinimum(Member $member, string $effectiveFrom): MemberWorkWeek
    {
        return MemberWorkWeek::query()->create([
            'organization_id' => $member->organization_id,
            'member_id' => $member->getKey(),
            'effective_from' => $effectiveFrom,
            'weekly_seconds' => 0,
            'chargeability_target_percent' => null,
            'no_minimum' => true,
        ]);
    }

    private function allocate(Member $member, Project $project, string $month, int $hours): ProjectAllocation
    {
        $allocation = new ProjectAllocation([
            'project_id' => $project->getKey(),
            'member_id' => $member->getKey(),
            'month' => $month,
            'planned_seconds' => $hours * self::HOUR,
        ]);
        $allocation->forceFill(['organization_id' => $project->organization_id])->save();

        return $allocation;
    }

    /**
     * A holiday calendar of the member's organization with the given dates, linked to the member.
     *
     * @param  list<string>  $dates
     */
    private function holidays(Member $member, array $dates, string $name = 'Madrid'): HolidayCalendar
    {
        $calendar = new HolidayCalendar;
        $calendar->forceFill(['organization_id' => $member->organization_id, 'name' => $name]);
        $calendar->save();
        foreach ($dates as $date) {
            $holiday = new CalendarHoliday;
            $holiday->forceFill([
                'organization_id' => $member->organization_id,
                'calendar_id' => $calendar->getKey(),
                'date' => $date,
                'name' => 'Holiday',
            ]);
            $holiday->save();
        }
        $link = new MemberHolidayCalendar;
        $link->forceFill([
            'organization_id' => $member->organization_id,
            'member_id' => $member->getKey(),
            'calendar_id' => $calendar->getKey(),
        ]);
        $link->save();

        return $calendar;
    }

    /**
     * Turns the locks on from $firstMonth, with the default 7 and 23 days.
     */
    private function closeFrom(Organization $organization, string $firstMonth): void
    {
        $setting = new ClosingSetting(['first_locked_month' => $firstMonth]);
        $setting->forceFill(['organization_id' => $organization->getKey()])->save();
    }

    private function entry(Member $member, ?Project $project, string $startUtc, int $seconds): TimeEntry
    {
        return TimeEntry::factory()
            ->forMember($member)
            ->forProject($project)
            ->startWithDuration(Carbon::parse($startUtc, 'UTC'), $seconds)
            ->create(['description' => '', 'billable' => false]);
    }

    /**
     * @return array<string, mixed>
     */
    private function personOf(TestResponse $response, string $memberId): array
    {
        /** @var array<int, array<string, mixed>> $rows */
        $rows = $response->json('data');
        foreach ($rows as $row) {
            if ($row['member_id'] === $memberId) {
                return $row;
            }
        }
        $this->fail('Member '.$memberId.' is not in the occupancy view');
    }

    /**
     * @return array<string, mixed>
     */
    private function monthOf(TestResponse $response, string $memberId, string $month): array
    {
        /** @var array<int, array<string, mixed>> $months */
        $months = $this->personOf($response, $memberId)['months'];
        foreach ($months as $row) {
            if ($row['month'] === $month) {
                return $row;
            }
        }
        $this->fail('Month '.$month.' is not in the occupancy row');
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

    private function absenceProject(Organization $organization): Project
    {
        $project = Project::factory()->forOrganization($organization)->create(['is_billable' => false]);
        $marker = new AbsenceProject(['project_id' => $project->getKey()]);
        $marker->forceFill(['organization_id' => $organization->getKey()])->save();

        return $project;
    }

    /**
     * The listed member ids, sorted (PostgreSQL orders uuids, never rely on insertion order).
     *
     * @return list<string>
     */
    private function memberIdsOf(TestResponse $response): array
    {
        /** @var array<int, array<string, mixed>> $rows */
        $rows = $response->json('data');

        return $this->sorted(array_map(fn (array $row): string => (string) $row['member_id'], $rows));
    }

    /**
     * @param  array<int, string>  $ids
     * @return list<string>
     */
    private function sorted(array $ids): array
    {
        $ids = array_values($ids);
        sort($ids);

        return $ids;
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

    public function test_owner_reads_three_months_of_available_assigned_and_logged_by_default(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Owner);
        $this->workWeek($data->member, '2027-01-01', 40);
        // Friday 19 March 2027 is a holiday of the owner's calendar
        $this->holidays($data->member, ['2027-03-19']);
        $first = Project::factory()->forOrganization($data->organization)->create();
        $second = Project::factory()->forOrganization($data->organization)->create();
        $this->allocate($data->member, $first, '2027-03-01', 60);
        $this->allocate($data->member, $second, '2027-03-01', 20);
        $this->entry($data->member, $first, '2027-03-02 08:00:00', 6 * self::HOUR);
        $this->entry($data->member, $second, '2027-03-03 08:00:00', 4 * self::HOUR);
        $this->actAs($data->user);

        // Act
        $response = $this->getOccupancy($data->organization);

        // Assert
        $response->assertOk();
        $response->assertJsonPath('meta.from', '2027-03');
        $response->assertJsonPath('meta.months', ['2027-03-01', '2027-04-01', '2027-05-01']);
        $response->assertJsonPath('meta.window_months', 3);
        $response->assertJsonPath('meta.current_month', '2027-03-01');
        $response->assertJsonPath('meta.today', '2027-03-10');
        $person = $this->personOf($response, $data->member->getKey());
        $this->assertSame(['member_id', 'name', 'is_placeholder', 'months'], array_keys($person));
        $this->assertFalse($person['is_placeholder']);
        $this->assertCount(3, $person['months']);
        $march = $this->monthOf($response, $data->member->getKey(), '2027-03-01');
        // 23 weekdays x 8 h minus the holiday = 176 h
        $this->assertSame([
            'month' => '2027-03-01',
            'available_seconds' => 176 * self::HOUR,
            'no_minimum' => false,
            'assigned_seconds' => 80 * self::HOUR,
            'logged_seconds' => 10 * self::HOUR,
            'missing_seconds' => null,
        ], $march);
        $may = $this->monthOf($response, $data->member->getKey(), '2027-05-01');
        $this->assertSame(0, $may['assigned_seconds']);
        $this->assertNull($may['logged_seconds']);
        $this->assertIsInt($may['available_seconds']);
    }

    public function test_project_manager_sees_every_person(): void
    {
        // Arrange: an employee who manages one project, the owner, a colleague and a core manager
        $data = $this->createUserWithRole(Role::Employee);
        $managed = Project::factory()->forOrganization($data->organization)->create();
        $this->assignProjectManager($managed, $data->member);
        $colleague = Member::factory()->forOrganization($data->organization)->role(Role::Employee)->create();
        $other = Member::factory()->forOrganization($data->organization)->role(Role::Manager)->create();
        $this->workWeek($colleague, '2027-01-01', 40);
        $this->actAs($data->user);

        // Act
        $response = $this->getOccupancy($data->organization);

        // Assert: everybody, not only the people of the managed project (D-09)
        $response->assertOk();
        $this->assertSame($this->sorted([
            $data->ownerMember->getKey(),
            $data->member->getKey(),
            $colleague->getKey(),
            $other->getKey(),
        ]), $this->memberIdsOf($response));
        $this->assertSame(184 * self::HOUR, $this->monthOf($response, $colleague->getKey(), '2027-03-01')['available_seconds']);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function otherScopes(): array
    {
        return [
            'account manager who manages no project' => ['account_manager'],
            'core manager' => ['core_manager'],
            'employee' => ['employee'],
            'placeholder member' => ['placeholder'],
            'owner of another organization' => ['other_organization'],
        ];
    }

    #[DataProvider('otherScopes')]
    public function test_other_scopes_get_404(string $scope): void
    {
        // Arrange
        $data = $this->createUserWithRole($scope === 'core_manager' ? Role::Manager : Role::Employee);
        $caller = $data->user;
        if ($scope === 'account_manager') {
            $client = Client::factory()->forOrganization($data->organization)->create();
            Project::factory()->forOrganization($data->organization)->forClient($client)->create();
            $this->assignAccountManager($client, $data->member);
        }
        if ($scope === 'placeholder') {
            // A project manager row written before the member became a placeholder grants nothing
            $this->assignProjectManager(Project::factory()->forOrganization($data->organization)->create(), $data->member);
            $data->member->role = Role::Placeholder->value;
            $data->member->save();
        }
        if ($scope === 'other_organization') {
            $caller = $this->createUserWithRole(Role::Owner)->user;
        }
        $this->actAs($caller);

        // Act
        $response = $this->getOccupancy($data->organization);

        // Assert
        $response->assertNotFound();
        $this->assertArrayNotHasKey('data', $response->json());
    }

    public function test_future_months_have_null_logged_seconds(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Owner);
        $project = Project::factory()->forOrganization($data->organization)->create();
        $this->entry($data->member, $project, '2027-03-02 08:00:00', 2 * self::HOUR);
        $this->actAs($data->user);

        // Act: February to July 2027 (six months), today is 10 March
        $response = $this->getOccupancy($data->organization, '2027-02', 6);

        // Assert: past and current months carry a number (0 when nothing was logged), later months null
        $response->assertOk();
        $response->assertJsonPath('meta.from', '2027-02');
        $memberId = $data->member->getKey();
        $this->assertSame(0, $this->monthOf($response, $memberId, '2027-02-01')['logged_seconds']);
        $this->assertSame(2 * self::HOUR, $this->monthOf($response, $memberId, '2027-03-01')['logged_seconds']);
        foreach (['2027-04-01', '2027-05-01', '2027-06-01', '2027-07-01'] as $month) {
            $this->assertNull($this->monthOf($response, $memberId, $month)['logged_seconds'], $month);
        }
    }

    public function test_logged_excludes_absence_projects_breaks_and_time_without_project(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Owner);
        $project = Project::factory()->forOrganization($data->organization)->create();
        $vacaciones = $this->absenceProject($data->organization);
        $this->entry($data->member, $project, '2027-03-01 08:00:00', 5 * self::HOUR);
        $this->entry($data->member, $vacaciones, '2027-03-02 08:00:00', 8 * self::HOUR);
        $this->entry($data->member, null, '2027-03-03 08:00:00', 2 * self::HOUR);
        // A break never counts, even when it carries a project
        TimeEntry::factory()->forMember($data->member)->isBreak()->forProject($project)
            ->startWithDuration(Carbon::parse('2027-03-04 12:00:00', 'UTC'), self::HOUR)
            ->create(['description' => '']);
        $this->actAs($data->user);

        // Act
        $response = $this->getOccupancy($data->organization);

        // Assert: only the 5 h of work on a project count (D-14, A7)
        $response->assertOk();
        $this->assertSame(5 * self::HOUR, $this->monthOf($response, $data->member->getKey(), '2027-03-01')['logged_seconds']);
    }

    public function test_logged_month_follows_madrid_time(): void
    {
        // Arrange: today is 10 April 2027, so March and April both carry logged hours
        Carbon::setTestNow('2027-04-10 10:00:00');
        $data = $this->createUserWithRole(Role::Owner);
        $project = Project::factory()->forOrganization($data->organization)->create();
        // 23:30 on 31 March in Madrid (CEST, UTC+2): March
        $this->entry($data->member, $project, '2027-03-31 21:30:00', self::HOUR);
        // 00:30 on 1 April in Madrid: April, although it is still 31 March in UTC
        $this->entry($data->member, $project, '2027-03-31 22:30:00', 2 * self::HOUR);
        $this->actAs($data->user);

        // Act
        $response = $this->getOccupancy($data->organization, '2027-03');

        // Assert
        $response->assertOk();
        $response->assertJsonPath('meta.current_month', '2027-04-01');
        $memberId = $data->member->getKey();
        $this->assertSame(self::HOUR, $this->monthOf($response, $memberId, '2027-03-01')['logged_seconds']);
        $this->assertSame(2 * self::HOUR, $this->monthOf($response, $memberId, '2027-04-01')['logged_seconds']);
    }

    public function test_running_entry_counts_up_to_now(): void
    {
        // Arrange: started at 07:00 UTC, still running at 10:00 UTC
        $data = $this->createUserWithRole(Role::Owner);
        $project = Project::factory()->forOrganization($data->organization)->create();
        TimeEntry::factory()->forMember($data->member)->forProject($project)
            ->start(Carbon::parse('2027-03-10 07:00:00', 'UTC'))
            ->active()
            ->create(['description' => '', 'billable' => false]);
        $this->actAs($data->user);

        // Act
        $response = $this->getOccupancy($data->organization);

        // Assert
        $response->assertOk();
        $this->assertSame(3 * self::HOUR, $this->monthOf($response, $data->member->getKey(), '2027-03-01')['logged_seconds']);
    }

    public function test_placeholder_listed_only_with_an_allocation_or_time(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Owner);
        $project = Project::factory()->forOrganization($data->organization)->create();
        $withAllocation = Member::factory()->forOrganization($data->organization)->role(Role::Placeholder)->create();
        $withTime = Member::factory()->forOrganization($data->organization)->role(Role::Placeholder)->create();
        $outsideWindow = Member::factory()->forOrganization($data->organization)->role(Role::Placeholder)->create();
        $idle = Member::factory()->forOrganization($data->organization)->role(Role::Placeholder)->create();
        $this->allocate($withAllocation, $project, '2027-06-01', 10);
        $this->entry($withTime, $project, '2027-03-02 08:00:00', 3 * self::HOUR);
        // February is before the window (March to August, six months)
        $this->allocate($outsideWindow, $project, '2027-02-01', 10);
        $this->entry($outsideWindow, $project, '2027-02-15 08:00:00', 3 * self::HOUR);
        $this->actAs($data->user);

        // Act
        $response = $this->getOccupancy($data->organization, null, 6);

        // Assert
        $response->assertOk();
        $this->assertSame($this->sorted([
            $data->member->getKey(),
            $withAllocation->getKey(),
            $withTime->getKey(),
        ]), $this->memberIdsOf($response));
        $this->assertNotContains($idle->getKey(), $this->memberIdsOf($response));
        $this->assertTrue($this->personOf($response, $withAllocation->getKey())['is_placeholder']);
        $this->assertSame(10 * self::HOUR, $this->monthOf($response, $withAllocation->getKey(), '2027-06-01')['assigned_seconds']);
        $this->assertSame(3 * self::HOUR, $this->monthOf($response, $withTime->getKey(), '2027-03-01')['logged_seconds']);
    }

    public function test_member_without_working_week_has_null_available(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Owner);
        $project = Project::factory()->forOrganization($data->organization)->create();
        $noWeek = Member::factory()->forOrganization($data->organization)->role(Role::Employee)->create();
        $startsInMay = Member::factory()->forOrganization($data->organization)->role(Role::Employee)->create();
        $this->workWeek($startsInMay, '2027-05-01', 40);
        $this->allocate($noWeek, $project, '2027-03-01', 10);
        $this->actAs($data->user);

        // Act
        $response = $this->getOccupancy($data->organization);

        // Assert: null means "no working week", never 0 (D-12)
        $response->assertOk();
        $march = $this->monthOf($response, $noWeek->getKey(), '2027-03-01');
        $this->assertNull($march['available_seconds']);
        $this->assertFalse($march['no_minimum']);
        $this->assertSame(10 * self::HOUR, $march['assigned_seconds']);
        $this->assertNull($this->monthOf($response, $startsInMay->getKey(), '2027-03-01')['available_seconds']);
        $this->assertNull($this->monthOf($response, $startsInMay->getKey(), '2027-04-01')['available_seconds']);
        // May 2027: 21 weekdays x 8 h
        $this->assertSame(168 * self::HOUR, $this->monthOf($response, $startsInMay->getKey(), '2027-05-01')['available_seconds']);
        // Nobody has a working week in March: nothing available, nobody counted as over
        $response->assertJsonPath('meta.kpi.available_seconds', 0);
        $response->assertJsonPath('meta.kpi.assigned_seconds', 10 * self::HOUR);
        $response->assertJsonPath('meta.kpi.over_count', 0);
    }

    public function test_kpi_for_the_first_month(): void
    {
        // Arrange: two people with a 40 h week (184 h in March); the owner is 16 h over, the employee has
        // 84 h free; a third person without a working week adds assigned hours only
        $data = $this->createUserWithRole(Role::Owner);
        $employee = Member::factory()->forOrganization($data->organization)->role(Role::Employee)->create();
        $noWeek = Member::factory()->forOrganization($data->organization)->role(Role::Employee)->create();
        $this->workWeek($data->member, '2027-01-01', 40);
        $this->workWeek($employee, '2027-01-01', 40);
        $first = Project::factory()->forOrganization($data->organization)->create();
        $second = Project::factory()->forOrganization($data->organization)->create();
        $this->allocate($data->member, $first, '2027-03-01', 120);
        $this->allocate($data->member, $second, '2027-03-01', 80);
        $this->allocate($employee, $first, '2027-03-01', 100);
        $this->allocate($noWeek, $second, '2027-03-01', 10);
        // April allocations never reach the KPIs of the first month
        $this->allocate($employee, $first, '2027-04-01', 500);
        $this->actAs($data->user);

        // Act
        $response = $this->getOccupancy($data->organization);

        // Assert: the over-allocated owner does not hide the employee's free hours
        $response->assertOk();
        $response->assertJsonPath('meta.kpi', [
            'available_seconds' => 368 * self::HOUR,
            'assigned_seconds' => 310 * self::HOUR,
            'free_seconds' => 84 * self::HOUR,
            'over_count' => 1,
        ]);
    }

    public function test_ended_locked_months_carry_missing_hours_and_every_month_its_state(): void
    {
        // Arrange: locks from February 2027 (20 weekdays, 160 h). The owner is 8 h short, a colleague is
        // 10 h over, one person has no working week and a former member has time
        $data = $this->createUserWithRole(Role::Owner);
        $colleague = Member::factory()->forOrganization($data->organization)->role(Role::Employee)->create();
        $noWeek = Member::factory()->forOrganization($data->organization)->role(Role::Employee)->create();
        $former = Member::factory()->forOrganization($data->organization)->role(Role::Placeholder)->create();
        foreach ([$data->member, $colleague, $former] as $member) {
            $this->workWeek($member, '2027-01-01', 40);
        }
        $this->closeFrom($data->organization, '2027-02-01');
        $project = Project::factory()->forOrganization($data->organization)->create();
        $this->entry($data->member, $project, '2027-02-01 08:00:00', 152 * self::HOUR);
        $this->entry($colleague, $project, '2027-02-01 08:00:00', 170 * self::HOUR);
        $this->entry($noWeek, $project, '2027-02-01 08:00:00', 10 * self::HOUR);
        $this->entry($former, $project, '2027-02-01 08:00:00', 8 * self::HOUR);
        $this->actAs($data->user);

        // Act: January (before the first locked month), February (in review) and March (running)
        $response = $this->getOccupancy($data->organization, '2027-01');

        // Assert: missing is available minus logged, never below zero, null where there is none to show
        $response->assertOk();
        $ownerId = $data->member->getKey();
        $this->assertSame(8 * self::HOUR, $this->monthOf($response, $ownerId, '2027-02-01')['missing_seconds']);
        $this->assertSame(0, $this->monthOf($response, $colleague->getKey(), '2027-02-01')['missing_seconds']);
        $this->assertNull($this->monthOf($response, $noWeek->getKey(), '2027-02-01')['missing_seconds']);
        $this->assertNull($this->monthOf($response, $former->getKey(), '2027-02-01')['missing_seconds']);
        $this->assertNull($this->monthOf($response, $ownerId, '2027-01-01')['missing_seconds']);
        $this->assertNull($this->monthOf($response, $ownerId, '2027-03-01')['missing_seconds']);
        $response->assertJsonPath('meta.month_states', [
            '2027-01-01' => null,
            '2027-02-01' => 'review',
            '2027-03-01' => 'open',
        ]);
        $this->assertSame(['2027-01-01', '2027-02-01', '2027-03-01'], $response->json('meta.team.*.month'));
        $this->assertNull($response->json('meta.team.0.missing_seconds'));
        $this->assertSame(8 * self::HOUR, $response->json('meta.team.1.missing_seconds'));
        $this->assertNull($response->json('meta.team.2.missing_seconds'));
        // Logged covers everybody listed, the former member included
        $this->assertSame(340 * self::HOUR, $response->json('meta.team.1.total_logged_seconds'));
    }

    public function test_team_figures_are_totals_of_the_members_with_available_hours(): void
    {
        // Arrange: February 2027 has 20 weekdays, so 40 h and 20 h weeks give 160 h and 80 h. A third
        // person has no working week and a former member has a week and an allocation
        $data = $this->createUserWithRole(Role::Owner);
        $halfTime = Member::factory()->forOrganization($data->organization)->role(Role::Employee)->create();
        $noWeek = Member::factory()->forOrganization($data->organization)->role(Role::Employee)->create();
        $former = Member::factory()->forOrganization($data->organization)->role(Role::Placeholder)->create();
        $this->workWeek($data->member, '2027-01-01', 40);
        $this->workWeek($halfTime, '2027-01-01', 20);
        $this->workWeek($former, '2027-01-01', 40);
        $project = Project::factory()->forOrganization($data->organization)->create();
        $this->allocate($data->member, $project, '2027-02-01', 120);
        $this->allocate($halfTime, $project, '2027-02-01', 40);
        $this->allocate($noWeek, $project, '2027-02-01', 10);
        $this->allocate($former, $project, '2027-02-01', 5);
        $this->actAs($data->user);

        // Act
        $response = $this->getOccupancy($data->organization, '2027-02', 1);

        // Assert: 160 of 240 h; the totals also carry the 15 h of the two people left out of the share
        $response->assertOk();
        $response->assertJsonPath('meta.team', [[
            'month' => '2027-02-01',
            'available_seconds' => 240 * self::HOUR,
            'assigned_seconds' => 160 * self::HOUR,
            'free_seconds' => 80 * self::HOUR,
            'missing_seconds' => null,
            'total_assigned_seconds' => 175 * self::HOUR,
            'total_logged_seconds' => 0,
        ]]);
    }

    public function test_without_closing_settings_no_month_has_a_state_or_missing_hours(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Owner);
        $this->workWeek($data->member, '2027-01-01', 40);
        $this->actAs($data->user);

        // Act
        $response = $this->getOccupancy($data->organization, '2027-02');

        // Assert
        $response->assertOk();
        $this->assertNull($this->monthOf($response, $data->member->getKey(), '2027-02-01')['missing_seconds']);
        $this->assertSame([null, null, null], array_values((array) $response->json('meta.month_states')));
        $this->assertNull($response->json('meta.team.0.missing_seconds'));
        $this->assertNull($response->json('meta.team.2.total_logged_seconds'));
    }

    public function test_from_parameter_falls_back_to_the_current_month(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Owner);
        $this->actAs($data->user);

        // Act + Assert: malformed or out-of-range values give the current month
        foreach (['garbage', '2027-13', '2027-00', '1999-12', '2101-01', '2027-3', '2027-03-01'] as $from) {
            $response = $this->getOccupancy($data->organization, $from);
            $response->assertOk();
            $this->assertSame('2027-03', $response->json('meta.from'), $from);
            $this->assertSame('2027-03-01', $response->json('meta.months.0'), $from);
        }

        // Act + Assert: a valid month, crossing the year boundary
        $response = $this->getOccupancy($data->organization, '2027-10', 6);
        $response->assertOk();
        $response->assertJsonPath('meta.from', '2027-10');
        $response->assertJsonPath('meta.months', ['2027-10-01', '2027-11-01', '2027-12-01', '2028-01-01', '2028-02-01', '2028-03-01']);
        $response->assertJsonPath('meta.current_month', '2027-03-01');
    }

    public function test_months_twelve_returns_twelve_months_with_kpis_of_the_first(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Owner);
        $this->workWeek($data->member, '2027-01-01', 40);
        $project = Project::factory()->forOrganization($data->organization)->create();
        $this->allocate($data->member, $project, '2027-03-01', 20);
        $this->allocate($data->member, $project, '2028-02-01', 30);
        $this->actAs($data->user);

        // Act
        $response = $this->getOccupancy($data->organization, null, 12);

        // Assert
        $response->assertOk();
        $response->assertJsonPath('meta.window_months', 12);
        $response->assertJsonPath('meta.months', [
            '2027-03-01', '2027-04-01', '2027-05-01', '2027-06-01', '2027-07-01', '2027-08-01',
            '2027-09-01', '2027-10-01', '2027-11-01', '2027-12-01', '2028-01-01', '2028-02-01',
        ]);
        $this->assertCount(12, $this->personOf($response, $data->member->getKey())['months']);
        $this->assertSame(30 * self::HOUR, $this->monthOf($response, $data->member->getKey(), '2028-02-01')['assigned_seconds']);
        // The KPIs stay on the first month
        $response->assertJsonPath('meta.kpi.assigned_seconds', 20 * self::HOUR);
    }

    public function test_months_one_and_six_return_that_many_months(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Owner);
        $this->actAs($data->user);

        // Act + Assert
        $one = $this->getOccupancy($data->organization, '2027-05', 1);
        $one->assertOk();
        $one->assertJsonPath('meta.months', ['2027-05-01']);
        $one->assertJsonPath('meta.window_months', 1);
        $six = $this->getOccupancy($data->organization, null, 6);
        $six->assertOk();
        $six->assertJsonPath('meta.months', ['2027-03-01', '2027-04-01', '2027-05-01', '2027-06-01', '2027-07-01', '2027-08-01']);
        $six->assertJsonPath('meta.window_months', 6);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidMonths(): array
    {
        return [
            'five' => ['5'],
            'zero' => ['0'],
            'twenty-four' => ['24'],
            'negative' => ['-3'],
            'decimal' => ['6.5'],
            'text' => ['many'],
        ];
    }

    #[DataProvider('invalidMonths')]
    public function test_months_outside_the_whitelist_is_422(string $months): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Owner);
        $this->actAs($data->user);

        // Act
        $response = $this->getOccupancy($data->organization, null, $months);

        // Assert
        $response->assertUnprocessable();
        $response->assertJsonValidationErrors(['months']);
        $this->assertArrayNotHasKey('data', $response->json());
    }

    public function test_months_is_checked_after_access_so_outsiders_get_404(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $this->actAs($data->user);

        // Act
        $response = $this->getOccupancy($data->organization, null, '5');

        // Assert
        $response->assertNotFound();
    }

    public function test_payload_has_no_money_key_and_no_project_name(): void
    {
        // Arrange: a project manager reads occupancy; a colleague is allocated to a project the manager
        // does not manage
        $data = $this->createUserWithRole(Role::Employee);
        $managed = Project::factory()->forOrganization($data->organization)->create(['name' => 'Managed Website']);
        $this->assignProjectManager($managed, $data->member);
        $secret = Project::factory()->forOrganization($data->organization)->billable()->create(['name' => 'Confidential Rebrand']);
        $colleague = Member::factory()->forOrganization($data->organization)->role(Role::Employee)->create();
        $this->workWeek($colleague, '2027-01-01', 40);
        $this->allocate($colleague, $secret, '2027-03-01', 50);
        $this->entry($colleague, $secret, '2027-03-02 08:00:00', 4 * self::HOUR);
        $this->actAs($data->user);

        // Act
        $response = $this->getOccupancy($data->organization);

        // Assert
        $response->assertOk();
        $json = $response->json();
        $this->assertIsArray($json);
        $this->assertNoKeyMatches($json, self::MONEY_KEY);
        $content = (string) $response->getContent();
        $this->assertStringNotContainsString('Confidential Rebrand', $content);
        $this->assertStringNotContainsString($secret->getKey(), $content);
        $this->assertStringNotContainsString('Managed Website', $content);
        $this->assertStringNotContainsString($managed->getKey(), $content);
        // Not vacuous: the colleague's hours are there
        $march = $this->monthOf($response, $colleague->getKey(), '2027-03-01');
        $this->assertSame(50 * self::HOUR, $march['assigned_seconds']);
        $this->assertSame(4 * self::HOUR, $march['logged_seconds']);
    }

    public function test_query_count_does_not_grow_with_people(): void
    {
        // Arrange: every extra person has a working week, a holiday calendar, allocations and time
        $data = $this->createUserWithRole(Role::Owner);
        $project = Project::factory()->forOrganization($data->organization)->create();
        $addPeople = function (int $count) use ($data, $project): void {
            for ($i = 0; $i < $count; $i++) {
                $member = Member::factory()->forOrganization($data->organization)->role(Role::Employee)->create();
                $this->workWeek($member, '2027-01-01', 40);
                $this->holidays($member, ['2027-04-02'], 'Calendar '.$member->getKey());
                $this->allocate($member, $project, '2027-03-01', 20);
                $this->allocate($member, $project, '2027-05-01', 20);
                $this->entry($member, $project, '2027-03-02 08:00:00', self::HOUR);
            }
        };
        // February is an ended, locked month of the window, so missing hours are computed too
        $this->closeFrom($data->organization, '2027-02-01');
        $addPeople(2);
        $this->actAs($data->user);
        // Warm-up, so both measured requests start from the same state
        $this->getOccupancy($data->organization, '2027-02', 6)->assertOk();

        // Act: three people, then twelve
        $this->enableQueryLog();
        $this->getOccupancy($data->organization, '2027-02', 6)->assertOk();
        $withThree = count($this->getQueryLog());
        $addPeople(9);
        $this->enableQueryLog();
        $response = $this->getOccupancy($data->organization, '2027-02', 6);
        $withTwelve = count($this->getQueryLog());

        // Assert
        $response->assertOk();
        $this->assertCount(12, $response->json('data'));
        $this->assertSame($withThree, $withTwelve);
    }

    public function test_a_person_without_minimum_has_nothing_missing_and_leaves_the_team_figures_alone(): void
    {
        // Arrange: February 2027 is ended and locked, with 160 h for the owner
        $data = $this->createUserWithRole(Role::Owner);
        $this->workWeek($data->member, '2027-01-01', 40);
        $this->closeFrom($data->organization, '2027-02-01');
        $project = Project::factory()->forOrganization($data->organization)->create();
        $this->allocate($data->member, $project, '2027-02-01', 100);
        $this->entry($data->member, $project, '2027-02-01 08:00:00', 90 * self::HOUR);
        $this->actAs($data->user);
        $before = $this->getOccupancy($data->organization, '2027-02', 1);
        $freelancer = Member::factory()->forOrganization($data->organization)->role(Role::Employee)->create();
        $this->noMinimum($freelancer, '2027-01-01');
        $this->allocate($freelancer, $project, '2027-02-01', 60);

        // Act
        $after = $this->getOccupancy($data->organization, '2027-02', 1);

        // Assert
        $after->assertOk();
        $this->assertSame([
            'month' => '2027-02-01',
            'available_seconds' => null,
            'no_minimum' => true,
            'assigned_seconds' => 60 * self::HOUR,
            'logged_seconds' => 0,
            'missing_seconds' => null,
        ], $this->monthOf($after, $freelancer->getKey(), '2027-02-01'));
        $this->assertSame(70 * self::HOUR, $before->json('meta.team.0.missing_seconds'));
        foreach (['available_seconds', 'assigned_seconds', 'free_seconds', 'missing_seconds'] as $key) {
            $this->assertSame($before->json('meta.team.0.'.$key), $after->json('meta.team.0.'.$key), $key);
        }
        $this->assertSame(160 * self::HOUR, $after->json('meta.team.0.total_assigned_seconds'));
        $this->assertSame($before->json('meta.kpi.available_seconds'), $after->json('meta.kpi.available_seconds'));
        $this->assertSame($before->json('meta.kpi.free_seconds'), $after->json('meta.kpi.free_seconds'));
        $this->assertSame(0, $after->json('meta.kpi.over_count'));
    }

    public function test_a_month_where_the_rule_changes_counts_its_ordinary_days_and_is_never_over(): void
    {
        // Arrange: no minimum from Monday 15 February 2027, so ten ordinary weekdays, 80 h
        $data = $this->createUserWithRole(Role::Owner);
        $this->workWeek($data->member, '2027-01-01', 40);
        $this->noMinimum($data->member, '2027-02-15');
        $this->closeFrom($data->organization, '2027-02-01');
        $project = Project::factory()->forOrganization($data->organization)->create();
        $this->allocate($data->member, $project, '2027-02-01', 200);
        $this->entry($data->member, $project, '2027-02-01 08:00:00', 50 * self::HOUR);
        $this->actAs($data->user);

        // Act
        $response = $this->getOccupancy($data->organization, '2027-02', 1);

        // Assert
        $response->assertOk();
        $this->assertSame([
            'month' => '2027-02-01',
            'available_seconds' => 80 * self::HOUR,
            'no_minimum' => true,
            'assigned_seconds' => 200 * self::HOUR,
            'logged_seconds' => 50 * self::HOUR,
            'missing_seconds' => 30 * self::HOUR,
        ], $this->monthOf($response, $data->member->getKey(), '2027-02-01'));
        $response->assertJsonPath('meta.kpi.over_count', 0);
        $response->assertJsonPath('meta.kpi.free_seconds', 0);
    }
}
