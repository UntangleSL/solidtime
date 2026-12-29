<?php

declare(strict_types=1);

namespace Tests\Feature\Profitability;

use App\Enums\Role;
use App\Models\Member;
use App\Models\Organization;
use App\Models\Project;
use App\Models\TimeEntry;
use App\Models\User;
use App\Profitability\Absence\AbsenceLoader;
use App\Profitability\Absence\AbsenceResolver;
use App\Profitability\Http\Controllers\MyAssignmentsController;
use App\Profitability\Models\AbsenceProject;
use App\Profitability\Models\CalendarHoliday;
use App\Profitability\Models\HolidayCalendar;
use App\Profitability\Models\MemberDayOff;
use App\Profitability\Models\MemberHolidayCalendar;
use App\Profitability\Models\MemberWorkWeek;
use App\Profitability\Models\ProjectAllocation;
use App\Profitability\ProfitabilityServiceProvider;
use App\Profitability\Reporting\AvailabilityService;
use App\Profitability\Reporting\AvailableHoursCalculator;
use App\Profitability\Reporting\ConsumptionQuery;
use App\Profitability\Reporting\LoggedHoursQuery;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Tests\TestCaseWithDatabase;

/**
 * The employee's own assignments this month (PEOP-06, D-10): per project allocated to the caller, the
 * assigned and logged hours, plus the days off this month (holidays not counted, D-14/A8), the figures of
 * pace (completed working days only, D-01, O-06), the hours on other projects and the unassigned hours.
 * The member is always the caller's own; hours only.
 */
#[CoversClass(MyAssignmentsController::class)]
#[CoversClass(LoggedHoursQuery::class)]
#[UsesClass(AvailabilityService::class)]
#[UsesClass(AvailableHoursCalculator::class)]
#[UsesClass(MemberWorkWeek::class)]
#[UsesClass(AbsenceLoader::class)]
#[UsesClass(AbsenceResolver::class)]
#[UsesClass(HolidayCalendar::class)]
#[UsesClass(CalendarHoliday::class)]
#[UsesClass(MemberHolidayCalendar::class)]
#[UsesClass(MemberDayOff::class)]
#[UsesClass(ProjectAllocation::class)]
#[UsesClass(AbsenceProject::class)]
#[UsesClass(ConsumptionQuery::class)]
#[UsesClass(ProfitabilityServiceProvider::class)]
class MyAssignmentsTest extends TestCaseWithDatabase
{
    private const int HOUR = 3600;

    private const string MONEY_KEY = '/(amount|cost|margin|revenue|cents|rate)/i';

    protected function setUp(): void
    {
        parent::setUp();
        // Wednesday 10 March 2027, 11:00 in Madrid: this month is March 2027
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

    private function getMine(Organization $organization): TestResponse
    {
        return $this->getJson(route('profitability.me.assignments', ['organization' => $organization->getKey()], false));
    }

    private function project(Organization $organization, string $name, string $color = '#ef5350'): Project
    {
        return Project::factory()->forOrganization($organization)->create(['name' => $name, 'color' => $color]);
    }

    private function allocate(Member $member, Project $project, string $month, int $hours, ?string $organizationId = null): ProjectAllocation
    {
        $allocation = new ProjectAllocation([
            'project_id' => $project->getKey(),
            'member_id' => $member->getKey(),
            'month' => $month,
            'planned_seconds' => $hours * self::HOUR,
        ]);
        $allocation->forceFill(['organization_id' => $organizationId ?? $project->organization_id])->save();

        return $allocation;
    }

    private function entry(Member $member, ?Project $project, string $startUtc, int $seconds): TimeEntry
    {
        return TimeEntry::factory()
            ->forMember($member)
            ->forProject($project)
            ->startWithDuration(Carbon::parse($startUtc, 'UTC'), $seconds)
            ->create(['description' => '', 'billable' => false]);
    }

    private function absenceProject(Organization $organization, string $name): Project
    {
        $project = $this->project($organization, $name);
        $marker = new AbsenceProject(['project_id' => $project->getKey()]);
        $marker->forceFill(['organization_id' => $organization->getKey()])->save();

        return $project;
    }

    private function addDayOff(Member $member, string $startsOn, string $endsOn): MemberDayOff
    {
        $dayOff = new MemberDayOff;
        $dayOff->forceFill([
            'organization_id' => $member->organization_id,
            'member_id' => $member->getKey(),
            'starts_on' => $startsOn,
            'ends_on' => $endsOn,
        ]);
        $dayOff->save();

        return $dayOff;
    }

    /**
     * @param  list<string>  $dates
     */
    private function holidays(Member $member, array $dates): HolidayCalendar
    {
        $calendar = new HolidayCalendar;
        $calendar->forceFill(['organization_id' => $member->organization_id, 'name' => 'Madrid']);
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

    private function workWeek(Member $member, string $effectiveFrom, int $weeklyHours, bool $noMinimum = false): void
    {
        $workWeek = new MemberWorkWeek;
        $workWeek->forceFill([
            'organization_id' => $member->organization_id,
            'member_id' => $member->getKey(),
            'effective_from' => $effectiveFrom,
            'weekly_seconds' => $weeklyHours * self::HOUR,
            'chargeability_target_percent' => $noMinimum ? null : 80,
            'no_minimum' => $noMinimum,
        ]);
        $workWeek->save();
    }

    /**
     * @param  array<string, mixed>  $expected
     */
    private function assertFigures(TestResponse $response, array $expected): void
    {
        $response->assertOk();
        foreach ($expected as $key => $value) {
            // A missing key would read as null too
            $this->assertArrayHasKey($key, $response->json('data'));
            $this->assertSame($value, $response->json('data.'.$key), $key);
        }
    }

    /**
     * @return list<string>
     */
    private function projectIdsOf(TestResponse $response): array
    {
        /** @var array<int, array<string, mixed>> $projects */
        $projects = $response->json('data.projects');

        return array_values(array_map(fn (array $project): string => (string) $project['project_id'], $projects));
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

    public function test_employee_sees_assigned_and_logged_per_project_this_month(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $website = $this->project($data->organization, 'Website', '#ef5350');
        $seo = $this->project($data->organization, 'SEO', '#42a5f5');
        $this->allocate($data->member, $website, '2027-03-01', 40);
        $this->allocate($data->member, $seo, '2027-03-01', 20);
        $this->entry($data->member, $website, '2027-03-01 08:00:00', 4 * self::HOUR);
        $this->entry($data->member, $website, '2027-03-02 08:00:00', 2 * self::HOUR);
        $this->entry($data->member, $seo, '2027-03-03 08:00:00', 2 * self::HOUR);
        $this->workWeek($data->member, '2027-01-01', 40);
        $this->actAs($data->user);

        // Act
        $response = $this->getMine($data->organization);

        // Assert
        $response->assertOk();
        $this->assertSame([
            'data' => [
                'month' => '2027-03-01',
                'projects' => [
                    [
                        'project_id' => $website->getKey(),
                        'name' => 'Website',
                        'color' => '#ef5350',
                        'assigned_seconds' => 40 * self::HOUR,
                        'logged_seconds' => 6 * self::HOUR,
                    ],
                    [
                        'project_id' => $seo->getKey(),
                        'name' => 'SEO',
                        'color' => '#42a5f5',
                        'assigned_seconds' => 20 * self::HOUR,
                        'logged_seconds' => 2 * self::HOUR,
                    ],
                ],
                'days_off_count' => 0,
                'available_seconds' => 184 * self::HOUR,
                'no_minimum' => false,
                'elapsed_seconds' => 56 * self::HOUR,
                'working_days' => 23,
                'elapsed_working_days' => 7,
                'other_logged_seconds' => 0,
                'unassigned_seconds' => 124 * self::HOUR,
            ],
            'meta' => [
                'current_month' => '2027-03-01',
                'today' => '2027-03-10',
            ],
        ], $response->json());
    }

    public function test_only_the_callers_own_rows_are_listed(): void
    {
        // Arrange: a colleague is allocated to the same project and to another one, and logs time
        $data = $this->createUserWithRole(Role::Employee);
        $colleague = Member::factory()->forOrganization($data->organization)->role(Role::Employee)->create();
        $shared = $this->project($data->organization, 'Shared');
        $theirs = $this->project($data->organization, 'Colleague Only');
        $this->allocate($data->member, $shared, '2027-03-01', 15);
        $this->allocate($colleague, $shared, '2027-03-01', 10);
        $this->allocate($colleague, $theirs, '2027-03-01', 30);
        $this->entry($colleague, $shared, '2027-03-02 08:00:00', 5 * self::HOUR);
        $this->entry($data->member, $shared, '2027-03-03 08:00:00', self::HOUR);
        $this->addDayOff($colleague, '2027-03-15', '2027-03-16');
        $this->actAs($data->user);

        // Act
        $response = $this->getMine($data->organization);

        // Assert
        $response->assertOk();
        $this->assertSame([$shared->getKey()], $this->projectIdsOf($response));
        $response->assertJsonPath('data.projects.0.assigned_seconds', 15 * self::HOUR);
        $response->assertJsonPath('data.projects.0.logged_seconds', self::HOUR);
        $response->assertJsonPath('data.days_off_count', 0);
        $this->assertStringNotContainsString('Colleague Only', (string) $response->getContent());
        $this->assertStringNotContainsString($colleague->getKey(), (string) $response->getContent());
    }

    public function test_projects_are_sorted_by_assigned_hours(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $beta = $this->project($data->organization, 'Beta');
        $alpha = $this->project($data->organization, 'alpha');
        $gamma = $this->project($data->organization, 'Gamma');
        $zero = $this->project($data->organization, 'Zero');
        $this->allocate($data->member, $beta, '2027-03-01', 10);
        $this->allocate($data->member, $alpha, '2027-03-01', 10);
        $this->allocate($data->member, $gamma, '2027-03-01', 30);
        // A zero-hour row is not an assignment
        $this->allocate($data->member, $zero, '2027-03-01', 0);
        $this->actAs($data->user);

        // Act
        $response = $this->getMine($data->organization);

        // Assert: assigned hours descending, ties by name (case-insensitive)
        $response->assertOk();
        $this->assertSame([$gamma->getKey(), $alpha->getKey(), $beta->getKey()], $this->projectIdsOf($response));
    }

    public function test_logged_excludes_absence_projects_and_other_months(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $project = $this->project($data->organization, 'Website');
        $vacaciones = $this->absenceProject($data->organization, 'Vacaciones');
        $this->allocate($data->member, $project, '2027-03-01', 40);
        $this->allocate($data->member, $vacaciones, '2027-03-01', 8);
        // February and 00:30 on 1 April in Madrid (still 31 March in UTC) are other months
        $this->entry($data->member, $project, '2027-02-26 08:00:00', 5 * self::HOUR);
        $this->entry($data->member, $project, '2027-03-31 22:30:00', 2 * self::HOUR);
        // 23:30 on 31 March in Madrid counts
        $this->entry($data->member, $project, '2027-03-31 21:30:00', self::HOUR);
        $this->entry($data->member, $project, '2027-03-08 08:00:00', 3 * self::HOUR);
        // Absence-project time and breaks never count as logged
        $this->entry($data->member, $vacaciones, '2027-03-05 08:00:00', 8 * self::HOUR);
        TimeEntry::factory()->forMember($data->member)->isBreak()->forProject($project)
            ->startWithDuration(Carbon::parse('2027-03-09 12:00:00', 'UTC'), self::HOUR)
            ->create(['description' => '']);
        $this->actAs($data->user);

        // Act
        $response = $this->getMine($data->organization);

        // Assert
        $response->assertOk();
        $this->assertSame([$project->getKey(), $vacaciones->getKey()], $this->projectIdsOf($response));
        $response->assertJsonPath('data.projects.0.logged_seconds', 4 * self::HOUR);
        $response->assertJsonPath('data.projects.1.logged_seconds', 0);
    }

    public function test_days_off_count_excludes_holidays(): void
    {
        // Arrange: a holiday on Friday 19 March; days off Monday 22 to Wednesday 24 March, a weekend, a day
        // in February and a range from Wednesday 31 March into April
        $data = $this->createUserWithRole(Role::Employee);
        $this->holidays($data->member, ['2027-03-19']);
        $this->addDayOff($data->member, '2027-03-22', '2027-03-24');
        $this->addDayOff($data->member, '2027-03-27', '2027-03-28');
        $this->addDayOff($data->member, '2027-02-26', '2027-02-26');
        $this->addDayOff($data->member, '2027-03-31', '2027-04-02');
        $this->actAs($data->user);

        // Act
        $response = $this->getMine($data->organization);

        // Assert: three weekdays plus 31 March; the holiday and the weekend are not days off (A8)
        $response->assertOk();
        $response->assertJsonPath('data.days_off_count', 4);
    }

    public function test_member_without_assignments_gets_an_empty_list_and_days_off(): void
    {
        // Arrange: an allocation next month only and one day off this month
        $data = $this->createUserWithRole(Role::Employee);
        $project = $this->project($data->organization, 'Website');
        $this->allocate($data->member, $project, '2027-04-01', 20);
        $this->addDayOff($data->member, '2027-03-15', '2027-03-15');
        $this->actAs($data->user);

        // Act
        $response = $this->getMine($data->organization);

        // Assert
        $response->assertOk();
        $response->assertJsonPath('data.month', '2027-03-01');
        $response->assertJsonPath('data.projects', []);
        $response->assertJsonPath('data.days_off_count', 1);
    }

    public function test_placeholder_and_non_member_get_404(): void
    {
        // Arrange: a member who became a placeholder, with an allocation, and the owner of another
        // organization
        $data = $this->createUserWithRole(Role::Employee);
        $this->allocate($data->member, $this->project($data->organization, 'Website'), '2027-03-01', 20);
        $data->member->role = Role::Placeholder->value;
        $data->member->save();
        $stranger = $this->createUserWithRole(Role::Owner);

        // Act
        $this->actAs($data->user);
        $placeholderResponse = $this->getMine($data->organization);
        $this->actAs($stranger->user);
        $strangerResponse = $this->getMine($data->organization);

        // Assert
        $placeholderResponse->assertNotFound();
        $strangerResponse->assertNotFound();
        $this->assertArrayNotHasKey('data', $placeholderResponse->json());
        $this->assertArrayNotHasKey('data', $strangerResponse->json());
    }

    public function test_other_organization_projects_are_never_listed(): void
    {
        // Arrange: the caller's own allocation, a forged row naming a project of another organization, and
        // a row filed under the other organization
        $data = $this->createUserWithRole(Role::Employee);
        $other = $this->createUserWithRole(Role::Owner);
        $own = $this->project($data->organization, 'Website');
        $foreign = $this->project($other->organization, 'Foreign Project');
        $this->allocate($data->member, $own, '2027-03-01', 20);
        $this->allocate($data->member, $foreign, '2027-03-01', 30, $data->organization->getKey());
        $otherOwn = $this->project($other->organization, 'Foreign Two');
        $this->allocate($data->member, $otherOwn, '2027-03-01', 40, $other->organization->getKey());
        $this->actAs($data->user);

        // Act
        $response = $this->getMine($data->organization);

        // Assert
        $response->assertOk();
        $this->assertSame([$own->getKey()], $this->projectIdsOf($response));
        $this->assertStringNotContainsString('Foreign', (string) $response->getContent());
    }

    public function test_payload_has_no_money_key(): void
    {
        // Arrange: a billable project with a rate and logged billable time
        $data = $this->createUserWithRole(Role::Employee);
        $project = Project::factory()->forOrganization($data->organization)->billable()->create([
            'name' => 'Website',
            'billable_rate' => 12000,
        ]);
        $this->allocate($data->member, $project, '2027-03-01', 20);
        TimeEntry::factory()->forMember($data->member)->forProject($project)
            ->startWithDuration(Carbon::parse('2027-03-02 08:00:00', 'UTC'), 2 * self::HOUR)
            ->create(['description' => '', 'billable' => true]);
        $this->actAs($data->user);

        // Act
        $response = $this->getMine($data->organization);

        // Assert
        $response->assertOk();
        $json = $response->json();
        $this->assertIsArray($json);
        $this->assertNoKeyMatches($json, self::MONEY_KEY);
        $this->assertSame(['project_id', 'name', 'color', 'assigned_seconds', 'logged_seconds'], array_keys($response->json('data.projects.0')));
        $this->assertStringNotContainsString('12000', (string) $response->getContent());
        $response->assertJsonPath('data.projects.0.logged_seconds', 2 * self::HOUR);
    }

    public function test_nothing_has_elapsed_on_the_first_of_the_month(): void
    {
        // Arrange: Monday 1 March
        Carbon::setTestNow('2027-03-01 10:00:00');
        $data = $this->createUserWithRole(Role::Employee);
        $this->workWeek($data->member, '2027-01-01', 40);
        $this->actAs($data->user);

        // Act
        $response = $this->getMine($data->organization);

        // Assert
        $this->assertFigures($response, [
            'available_seconds' => 184 * self::HOUR,
            'elapsed_seconds' => 0,
            'working_days' => 23,
            'elapsed_working_days' => 0,
        ]);
    }

    public function test_elapsed_time_on_a_weekend_runs_up_to_friday(): void
    {
        // Arrange: Sunday 14 March
        Carbon::setTestNow('2027-03-14 10:00:00');
        $data = $this->createUserWithRole(Role::Employee);
        $this->workWeek($data->member, '2027-01-01', 40);
        $this->actAs($data->user);

        // Act
        $response = $this->getMine($data->organization);

        // Assert: 1 to 5 and 8 to 12 March
        $this->assertFigures($response, [
            'elapsed_seconds' => 80 * self::HOUR,
            'elapsed_working_days' => 10,
        ]);
    }

    public function test_holidays_and_days_off_are_neither_available_nor_elapsed(): void
    {
        // Arrange: a holiday on Tuesday 2 and a day off on Wednesday 3 March, and one day off still to come
        $data = $this->createUserWithRole(Role::Employee);
        $this->workWeek($data->member, '2027-01-01', 40);
        $this->holidays($data->member, ['2027-03-02']);
        $this->addDayOff($data->member, '2027-03-03', '2027-03-03');
        $this->addDayOff($data->member, '2027-03-22', '2027-03-22');
        $this->actAs($data->user);

        // Act
        $response = $this->getMine($data->organization);

        // Assert
        $this->assertFigures($response, [
            'available_seconds' => 160 * self::HOUR,
            'elapsed_seconds' => 40 * self::HOUR,
            'working_days' => 20,
            'elapsed_working_days' => 5,
        ]);
    }

    public function test_a_working_week_that_has_not_started_yet_has_elapsed_nothing(): void
    {
        // Arrange: the week starts on Monday 15 March, today is the 10th
        $data = $this->createUserWithRole(Role::Employee);
        $this->workWeek($data->member, '2027-03-15', 40);
        $this->actAs($data->user);

        // Act
        $response = $this->getMine($data->organization);

        // Assert: zero, not unknown
        $this->assertFigures($response, [
            'available_seconds' => 104 * self::HOUR,
            'elapsed_seconds' => 0,
            'working_days' => 13,
            'elapsed_working_days' => 0,
            'unassigned_seconds' => 104 * self::HOUR,
        ]);
    }

    public function test_time_on_projects_without_an_assignment_is_reported_apart(): void
    {
        // Arrange: no assignment at all; time on two projects, on an absence project and without a project
        $data = $this->createUserWithRole(Role::Employee);
        $website = $this->project($data->organization, 'Website');
        $seo = $this->project($data->organization, 'SEO');
        $vacaciones = $this->absenceProject($data->organization, 'Vacaciones');
        $this->entry($data->member, $website, '2027-03-01 08:00:00', 3 * self::HOUR);
        $this->entry($data->member, $seo, '2027-03-02 08:00:00', 2 * self::HOUR);
        $this->entry($data->member, $vacaciones, '2027-03-03 08:00:00', 8 * self::HOUR);
        $this->entry($data->member, null, '2027-03-04 08:00:00', self::HOUR);
        $this->actAs($data->user);

        // Act
        $response = $this->getMine($data->organization);

        // Assert
        $this->assertFigures($response, [
            'projects' => [],
            'other_logged_seconds' => 5 * self::HOUR,
        ]);
    }

    public function test_an_assigned_project_is_not_counted_as_other(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $website = $this->project($data->organization, 'Website');
        $seo = $this->project($data->organization, 'SEO');
        $this->allocate($data->member, $website, '2027-03-01', 20);
        $this->entry($data->member, $website, '2027-03-01 08:00:00', 3 * self::HOUR);
        $this->entry($data->member, $seo, '2027-03-02 08:00:00', 2 * self::HOUR);
        $this->actAs($data->user);

        // Act
        $response = $this->getMine($data->organization);

        // Assert
        $this->assertFigures($response, ['other_logged_seconds' => 2 * self::HOUR]);
        $response->assertJsonPath('data.projects.0.logged_seconds', 3 * self::HOUR);
    }

    public function test_unassigned_hours_are_never_below_zero(): void
    {
        // Arrange: 200 h assigned in a month of 184 available hours
        $data = $this->createUserWithRole(Role::Employee);
        $this->workWeek($data->member, '2027-01-01', 40);
        $this->allocate($data->member, $this->project($data->organization, 'Website'), '2027-03-01', 200);
        $this->actAs($data->user);

        // Act
        $response = $this->getMine($data->organization);

        // Assert
        $this->assertFigures($response, ['unassigned_seconds' => 0]);
    }

    public function test_without_a_working_week_the_hours_are_unknown(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $this->allocate($data->member, $this->project($data->organization, 'Website'), '2027-03-01', 20);
        $this->actAs($data->user);

        // Act
        $response = $this->getMine($data->organization);

        // Assert: unknown, never zero
        $this->assertFigures($response, [
            'available_seconds' => null,
            'no_minimum' => false,
            'elapsed_seconds' => null,
            'working_days' => 0,
            'elapsed_working_days' => 0,
            'unassigned_seconds' => null,
        ]);
    }

    public function test_without_minimum_hours_the_assigned_and_logged_hours_are_still_shown(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $this->workWeek($data->member, '2027-01-01', 20, true);
        $website = $this->project($data->organization, 'Website');
        $this->allocate($data->member, $website, '2027-03-01', 20);
        $this->entry($data->member, $website, '2027-03-01 08:00:00', 3 * self::HOUR);
        $this->actAs($data->user);

        // Act
        $response = $this->getMine($data->organization);

        // Assert
        $this->assertFigures($response, [
            'available_seconds' => null,
            'no_minimum' => true,
            'elapsed_seconds' => null,
            'working_days' => 0,
            'elapsed_working_days' => 0,
            'unassigned_seconds' => null,
        ]);
        $response->assertJsonPath('data.projects.0.assigned_seconds', 20 * self::HOUR);
        $response->assertJsonPath('data.projects.0.logged_seconds', 3 * self::HOUR);
    }
}
