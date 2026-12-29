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
use App\Profitability\Access\AccessScope;
use App\Profitability\Access\ProfitabilityAccess;
use App\Profitability\Enums\AbsenceOverrideKind;
use App\Profitability\Http\Controllers\PeopleViewController;
use App\Profitability\Models\AbsenceProject;
use App\Profitability\Models\CalendarHoliday;
use App\Profitability\Models\HolidayCalendar;
use App\Profitability\Models\MemberAbsenceOverride;
use App\Profitability\Models\MemberDayOff;
use App\Profitability\Models\MemberHolidayCalendar;
use App\Profitability\Models\MemberWorkWeek;
use App\Profitability\ProfitabilityServiceProvider;
use App\Profitability\Reporting\AvailabilityService;
use App\Profitability\Reporting\AvailableHoursCalculator;
use App\Profitability\Reporting\ChargeabilityQuery;
use App\Profitability\Reporting\ChargeabilityService;
use App\Profitability\Reporting\ConsumptionQuery;
use App\Profitability\Reporting\ReportRange;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Tests\TestCaseWithDatabase;

#[CoversClass(PeopleViewController::class)]
#[CoversClass(ChargeabilityService::class)]
#[CoversClass(ChargeabilityQuery::class)]
#[UsesClass(AvailableHoursCalculator::class)]
#[UsesClass(AvailabilityService::class)]
#[UsesClass(AbsenceLoader::class)]
#[UsesClass(AbsenceResolver::class)]
#[UsesClass(MemberDayOff::class)]
#[UsesClass(MemberAbsenceOverride::class)]
#[UsesClass(HolidayCalendar::class)]
#[UsesClass(CalendarHoliday::class)]
#[UsesClass(MemberHolidayCalendar::class)]
#[UsesClass(ReportRange::class)]
#[UsesClass(MemberWorkWeek::class)]
#[UsesClass(AbsenceProject::class)]
#[UsesClass(ProfitabilityAccess::class)]
#[UsesClass(AccessScope::class)]
#[UsesClass(ConsumptionQuery::class)]
#[UsesClass(ProfitabilityServiceProvider::class)]
class ChargeabilityTest extends TestCaseWithDatabase
{
    private const int HOUR = 3600;

    protected function setUp(): void
    {
        parent::setUp();
        // Monday 30 November 2026, 11:00 in Madrid: This month is 1-30 Nov with 21 weekdays
        Carbon::setTestNow('2026-11-30 10:00:00');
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

    private function getPeople(Organization $organization, ?string $range = null): TestResponse
    {
        $parameters = ['organization' => $organization->getKey()];
        if ($range !== null) {
            $parameters['range'] = $range;
        }

        return $this->getJson(route('profitability.views.people', $parameters, false));
    }

    private function workWeek(Member $member, string $effectiveFrom, int $weeklyHours, ?int $targetPercent, bool $noMinimum = false): MemberWorkWeek
    {
        return MemberWorkWeek::query()->create([
            'organization_id' => $member->organization_id,
            'member_id' => $member->getKey(),
            'effective_from' => $effectiveFrom,
            'weekly_seconds' => $weeklyHours * self::HOUR,
            'chargeability_target_percent' => $targetPercent,
            'no_minimum' => $noMinimum,
        ]);
    }

    private function absenceProject(Organization $organization): Project
    {
        $project = Project::factory()->forOrganization($organization)->create(['is_billable' => false]);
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

    private function addOverride(Member $member, AbsenceOverrideKind $kind, string $startsOn, string $endsOn): MemberAbsenceOverride
    {
        $override = new MemberAbsenceOverride;
        $override->forceFill([
            'organization_id' => $member->organization_id,
            'member_id' => $member->getKey(),
            'kind' => $kind,
            'starts_on' => $startsOn,
            'ends_on' => $endsOn,
        ]);
        $override->save();

        return $override;
    }

    /**
     * A holiday calendar of the member's organization with the given dates, linked to the member.
     *
     * @param  list<string>  $dates
     */
    private function holidays(Member $member, array $dates): HolidayCalendar
    {
        $calendar = new HolidayCalendar;
        $calendar->forceFill(['organization_id' => $member->organization_id, 'name' => 'Madrid 2026']);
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

    private function entry(Member $member, ?Project $project, string $startUtc, int $seconds, bool $billable): TimeEntry
    {
        return TimeEntry::factory()
            ->forMember($member)
            ->forProject($project)
            ->startWithDuration(Carbon::parse($startUtc, 'UTC'), $seconds)
            ->create(['description' => '', 'billable' => $billable]);
    }

    /**
     * $count entries of $hoursEach on consecutive days from 2 November, 08:00 UTC.
     */
    private function entries(Member $member, ?Project $project, int $count, int $hoursEach, bool $billable): void
    {
        for ($i = 0; $i < $count; $i++) {
            $day = Carbon::parse('2026-11-02 08:00:00', 'UTC')->addDays($i);
            $this->entry($member, $project, $day->format('Y-m-d H:i:s'), $hoursEach * self::HOUR, $billable);
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<string, mixed>
     */
    private function rowOf(array $rows, string $memberId): array
    {
        foreach ($rows as $row) {
            if ($row['member_id'] === $memberId) {
                return $row;
            }
        }
        $this->fail('Member '.$memberId.' is not in the people view');
    }

    /**
     * @return array<string, mixed>
     */
    private function personOf(TestResponse $response, string $memberId): array
    {
        /** @var array<int, array<string, mixed>> $rows */
        $rows = $response->json('data');

        return $this->rowOf($rows, $memberId);
    }

    public function test_chargeability_is_billable_over_available_minus_absence(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Owner);
        $this->workWeek($data->member, '2026-01-01', 40, 75);
        $client = Project::factory()->forOrganization($data->organization)->billable()->create();
        $internal = Project::factory()->forOrganization($data->organization)->create(['is_billable' => false]);
        $absence = $this->absenceProject($data->organization);
        // Two marked days off on weekdays: Thursday 12 and Friday 13 November
        $this->addDayOff($data->member, '2026-11-12', '2026-11-13');
        // 10 h on the absence project, flagged billable: never billable and no longer deducted (D-08)
        $this->entry($data->member, $absence, '2026-11-20 08:00:00', 10 * self::HOUR, true);
        $this->entries($data->member, $client, 10, 10, true);
        $this->entry($data->member, $internal, '2026-11-23 08:00:00', 12 * self::HOUR, false);
        $this->entry($data->member, null, '2026-11-24 08:00:00', 8 * self::HOUR, false);
        $this->actAs($data->user);

        // Act
        $response = $this->getPeople($data->organization, 'this_month');

        // Assert
        $response->assertOk();
        $response->assertJsonPath('meta.range', [
            'key' => 'this_month',
            'from' => '2026-11-01',
            'to' => '2026-11-30',
            'capped_to' => '2026-11-30',
            'contains_today' => true,
        ]);
        $person = $this->personOf($response, $data->member->getKey());
        $this->assertSame(40 * self::HOUR, $person['weekly_seconds']);
        // 21 weekdays x 8 h = 168 h, minus two days off of 8 h
        $this->assertSame(152 * self::HOUR, $person['available_seconds']);
        $this->assertSame(16 * self::HOUR, $person['absence_seconds']);
        $this->assertSame(100 * self::HOUR, $person['billable_seconds']);
        $this->assertSame(20 * self::HOUR, $person['internal_seconds']);
        $this->assertEqualsWithDelta(100 / 152, $person['chargeability'], 1e-9);
        $this->assertSame(75, $person['target_percent']);
        $this->assertEqualsWithDelta(100 / 152 * 100 - 75, $person['gap_points'], 1e-9);
        $this->assertSame('below_target', $person['status']);
        $this->assertFalse($person['is_placeholder']);
    }

    public function test_logged_time_on_an_absence_project_no_longer_lowers_available_hours(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Owner);
        $this->workWeek($data->member, '2026-01-01', 40, 20);
        $client = Project::factory()->forOrganization($data->organization)->billable()->create();
        $festivo = $this->absenceProject($data->organization);
        $this->entries($data->member, $client, 4, 10, true);
        $this->entry($data->member, null, '2026-11-24 08:00:00', 4 * self::HOUR, false);
        // 8 h logged on the Festivo absence project, no day off marked
        $this->entry($data->member, $festivo, '2026-11-25 08:00:00', 8 * self::HOUR, false);
        $this->actAs($data->user);

        // Act
        $response = $this->getPeople($data->organization, 'this_month');

        // Assert: the full month stays available, no absence, internal time unchanged (D-08)
        $response->assertOk();
        $person = $this->personOf($response, $data->member->getKey());
        $this->assertSame(168 * self::HOUR, $person['available_seconds']);
        $this->assertSame(0, $person['absence_seconds']);
        $this->assertSame(4 * self::HOUR, $person['internal_seconds']);
        $this->assertSame(40 * self::HOUR, $person['billable_seconds']);
        $this->assertEqualsWithDelta(40 / 168, $person['chargeability'], 1e-9);
        $response->assertJsonPath('meta.team.absence_seconds', 0);
    }

    public function test_internal_time_is_not_deducted(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Owner);
        $this->workWeek($data->member, '2026-01-01', 40, 20);
        $client = Project::factory()->forOrganization($data->organization)->billable()->create();
        $this->entries($data->member, $client, 4, 10, true);
        $this->entry($data->member, null, '2026-11-24 08:00:00', 20 * self::HOUR, false);
        // Breaks never count anywhere
        TimeEntry::factory()->forMember($data->member)->isBreak()
            ->startWithDuration(Carbon::parse('2026-11-25 12:00:00', 'UTC'), self::HOUR)
            ->create(['description' => '']);
        $this->actAs($data->user);

        // Act
        $response = $this->getPeople($data->organization);

        // Assert: the default range is This month; internal time stays out of the denominator
        $response->assertOk();
        $response->assertJsonPath('meta.range.key', 'this_month');
        $person = $this->personOf($response, $data->member->getKey());
        $this->assertSame(168 * self::HOUR, $person['available_seconds']);
        $this->assertSame(20 * self::HOUR, $person['internal_seconds']);
        $this->assertSame(0, $person['absence_seconds']);
        $this->assertSame(40 * self::HOUR, $person['billable_seconds']);
        $this->assertEqualsWithDelta(40 / 168, $person['chargeability'], 1e-9);
        $this->assertSame('on_track', $person['status']);
    }

    public function test_member_without_working_week_has_null_chargeability(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Owner);
        $employee = Member::factory()->forOrganization($data->organization)->role(Role::Employee)->create();
        $client = Project::factory()->forOrganization($data->organization)->billable()->create();
        $this->entries($employee, $client, 2, 5, true);
        $this->actAs($data->user);

        // Act
        $response = $this->getPeople($data->organization, 'this_month');

        // Assert
        $response->assertOk();
        $person = $this->personOf($response, $employee->getKey());
        $this->assertSame(10 * self::HOUR, $person['billable_seconds']);
        $this->assertNull($person['weekly_seconds']);
        $this->assertNull($person['available_seconds']);
        $this->assertFalse($person['no_minimum']);
        $this->assertNull($person['chargeability']);
        $this->assertNull($person['target_percent']);
        $this->assertNull($person['gap_points']);
        $this->assertNull($person['status']);
        // The owner without time and without a working week is listed too
        $owner = $this->personOf($response, $data->member->getKey());
        $this->assertSame(0, $owner['billable_seconds']);
        $this->assertNull($owner['chargeability']);
    }

    public function test_target_is_the_row_effective_at_range_end(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Owner);
        $this->workWeek($data->member, '2026-01-01', 40, 75);
        $this->workWeek($data->member, '2026-11-16', 32, 80);
        $this->actAs($data->user);

        // Act
        $thisMonth = $this->getPeople($data->organization, 'this_month');
        $lastMonth = $this->getPeople($data->organization, 'last_month');
        $bogus = $this->getPeople($data->organization, 'bogus');

        // Assert
        $thisMonth->assertOk();
        $person = $this->personOf($thisMonth, $data->member->getKey());
        $this->assertSame(80, $person['target_percent']);
        $this->assertSame(32 * self::HOUR, $person['weekly_seconds']);
        // 10 weekdays x 8 h + 11 weekdays x 6.4 h = 150.4 h
        $this->assertSame(541440, $person['available_seconds']);

        $lastMonth->assertOk();
        $lastMonth->assertJsonPath('meta.range.from', '2026-10-01');
        $lastMonth->assertJsonPath('meta.range.to', '2026-10-31');
        $lastMonth->assertJsonPath('meta.range.contains_today', false);
        $october = $this->personOf($lastMonth, $data->member->getKey());
        $this->assertSame(75, $october['target_percent']);
        // The working week column shows the current value
        $this->assertSame(32 * self::HOUR, $october['weekly_seconds']);
        // 22 weekdays x 8 h
        $this->assertSame(176 * self::HOUR, $october['available_seconds']);

        $bogus->assertOk();
        $bogus->assertJsonPath('meta.range.key', 'this_month');
    }

    public function test_placeholder_appears_only_with_time_in_range(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Owner);
        $withTime = Member::factory()->forOrganization($data->organization)->role(Role::Placeholder)->create();
        $withoutTime = Member::factory()->forOrganization($data->organization)->role(Role::Placeholder)->create();
        $client = Project::factory()->forOrganization($data->organization)->billable()->create();
        $this->entries($withTime, $client, 1, 3, true);
        // October time only: outside This month
        $this->entry($withoutTime, $client, '2026-10-15 08:00:00', 3 * self::HOUR, true);
        $this->actAs($data->user);

        // Act
        $response = $this->getPeople($data->organization, 'this_month');

        // Assert
        $response->assertOk();
        /** @var array<int, array<string, mixed>> $rows */
        $rows = $response->json('data');
        $ids = array_column($rows, 'member_id');
        $this->assertContains($withTime->getKey(), $ids);
        $this->assertNotContains($withoutTime->getKey(), $ids);
        $placeholder = $this->rowOf($rows, $withTime->getKey());
        $this->assertTrue($placeholder['is_placeholder']);
        $this->assertSame(3 * self::HOUR, $placeholder['billable_seconds']);
    }

    public function test_employee_and_core_manager_get_404(): void
    {
        // Arrange
        $employee = $this->createUserWithRole(Role::Employee);
        $manager = $this->createUserWithRole(Role::Manager);
        $stranger = $this->createUserWithRole(Role::Owner);

        // Act
        $this->actAs($employee->user);
        $employeeResponse = $this->getPeople($employee->organization);
        $this->actAs($manager->user);
        $managerResponse = $this->getPeople($manager->organization);
        $this->actAs($stranger->user);
        $strangerResponse = $this->getPeople($employee->organization);

        // Assert
        $employeeResponse->assertNotFound();
        $managerResponse->assertNotFound();
        $strangerResponse->assertNotFound();
        $this->assertArrayNotHasKey('data', $employeeResponse->json());
    }

    public function test_team_totals(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Admin);
        $this->workWeek($data->ownerMember, '2026-01-01', 40, 75);
        $employee = Member::factory()->forOrganization($data->organization)->role(Role::Employee)->create();
        $this->workWeek($employee, '2026-01-01', 32, 50);
        $noWeek = Member::factory()->forOrganization($data->organization)->role(Role::Employee)->create();
        $client = Project::factory()->forOrganization($data->organization)->billable()->create();
        $absence = $this->absenceProject($data->organization);
        // The owner has a holiday on Monday 9 November, the employee two days off on 16 and 17 November
        $this->holidays($data->ownerMember, ['2026-11-09']);
        $this->addDayOff($employee, '2026-11-16', '2026-11-17');
        $this->addDayOff($noWeek, '2026-11-18', '2026-11-18');
        $this->entries($data->ownerMember, $client, 10, 10, true);
        $this->entries($employee, $client, 3, 10, true);
        // Logged absence-project time changes neither the team absence nor the team available hours (D-08)
        $this->entry($employee, $absence, '2026-11-20 08:00:00', 8 * self::HOUR, false);
        $this->entry($noWeek, $client, '2026-11-20 08:00:00', 5 * self::HOUR, true);
        $this->entry($noWeek, null, '2026-11-21 08:00:00', 2 * self::HOUR, false);
        $this->actAs($data->user);

        // Act
        $response = $this->getPeople($data->organization, 'this_month');

        // Assert
        $response->assertOk();
        // Owner 21 x 8 h minus the holiday = 160 h; employee 21 x 6.4 h minus two days off = 19 x 6.4 h = 121.6 h
        $available = 160 * self::HOUR + 437760;
        $response->assertJsonPath('meta.team.billable_seconds', 135 * self::HOUR);
        // Calendar absence: 8 h holiday plus 2 x 6.4 h days off; the person without a working week adds 0
        $response->assertJsonPath('meta.team.absence_seconds', 8 * self::HOUR + 46080);
        $response->assertJsonPath('meta.team.internal_seconds', 2 * self::HOUR);
        $response->assertJsonPath('meta.team.available_seconds', $available);
        // The person without a working week has no denominator and stays out of the ratio
        $this->assertEqualsWithDelta(130 * self::HOUR / $available, $response->json('meta.team.chargeability'), 1e-9);
        $this->assertEqualsWithDelta(
            (160 * self::HOUR * 75 + 437760 * 50) / $available,
            $response->json('meta.team.target_percent'),
            1e-9,
        );
        $employeeRow = $this->personOf($response, $employee->getKey());
        $this->assertSame(437760, $employeeRow['available_seconds']);
        $this->assertSame(46080, $employeeRow['absence_seconds']);
        $ownerRow = $this->personOf($response, $data->ownerMember->getKey());
        $this->assertSame(160 * self::HOUR, $ownerRow['available_seconds']);
        $this->assertSame(8 * self::HOUR, $ownerRow['absence_seconds']);
        $noWeekRow = $this->personOf($response, $noWeek->getKey());
        $this->assertNull($noWeekRow['available_seconds']);
        $this->assertSame(0, $noWeekRow['absence_seconds']);
    }

    public function test_holiday_on_a_weekend_changes_nothing(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Owner);
        $this->workWeek($data->member, '2026-01-01', 40, 75);
        // Saturday 7 and Sunday 8 November
        $this->holidays($data->member, ['2026-11-07', '2026-11-08']);
        $this->actAs($data->user);

        // Act
        $response = $this->getPeople($data->organization, 'this_month');

        // Assert
        $response->assertOk();
        $person = $this->personOf($response, $data->member->getKey());
        $this->assertSame(168 * self::HOUR, $person['available_seconds']);
        $this->assertSame(0, $person['absence_seconds']);
    }

    public function test_works_override_on_a_holiday_keeps_the_day_available(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Owner);
        $this->workWeek($data->member, '2026-01-01', 40, 75);
        // Holidays on Monday 9 and Tuesday 10 November; the person works on the 9th
        $this->holidays($data->member, ['2026-11-09', '2026-11-10']);
        $this->addOverride($data->member, AbsenceOverrideKind::Works, '2026-11-09', '2026-11-09');
        $this->actAs($data->user);

        // Act
        $response = $this->getPeople($data->organization, 'this_month');

        // Assert: only the 10th is absent
        $response->assertOk();
        $person = $this->personOf($response, $data->member->getKey());
        $this->assertSame(160 * self::HOUR, $person['available_seconds']);
        $this->assertSame(8 * self::HOUR, $person['absence_seconds']);
    }

    public function test_extra_day_off_override_lowers_available_hours(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Owner);
        $this->workWeek($data->member, '2026-01-01', 40, 75);
        // Working the whole month (abroad): a marked day off on Thursday 19 is worked too...
        $this->addOverride($data->member, AbsenceOverrideKind::Works, '2026-11-01', '2026-11-30');
        $this->addDayOff($data->member, '2026-11-19', '2026-11-19');
        // ...but the Admin's extra day off on Wednesday 18 wins over the works override (D-11)
        $this->addOverride($data->member, AbsenceOverrideKind::DayOff, '2026-11-18', '2026-11-18');
        $this->actAs($data->user);

        // Act
        $response = $this->getPeople($data->organization, 'this_month');

        // Assert
        $response->assertOk();
        $person = $this->personOf($response, $data->member->getKey());
        $this->assertSame(160 * self::HOUR, $person['available_seconds']);
        $this->assertSame(8 * self::HOUR, $person['absence_seconds']);
        $response->assertJsonPath('meta.team.absence_seconds', 8 * self::HOUR);
    }

    public function test_internal_time_still_excludes_absence_projects(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Owner);
        $this->workWeek($data->member, '2026-01-01', 40, 75);
        $internal = Project::factory()->forOrganization($data->organization)->create(['is_billable' => false]);
        $absence = $this->absenceProject($data->organization);
        $this->entry($data->member, $internal, '2026-11-03 08:00:00', 4 * self::HOUR, false);
        $this->entry($data->member, null, '2026-11-04 08:00:00', 6 * self::HOUR, false);
        // Absence-project time, billable or not, is neither internal nor billable (D-08)
        $this->entry($data->member, $absence, '2026-11-05 08:00:00', 8 * self::HOUR, false);
        $this->entry($data->member, $absence, '2026-11-06 08:00:00', 2 * self::HOUR, true);
        $this->actAs($data->user);

        // Act
        $response = $this->getPeople($data->organization, 'this_month');

        // Assert
        $response->assertOk();
        $person = $this->personOf($response, $data->member->getKey());
        $this->assertSame(10 * self::HOUR, $person['internal_seconds']);
        $this->assertSame(0, $person['billable_seconds']);
        $this->assertSame(0, $person['absence_seconds']);
        $this->assertSame(168 * self::HOUR, $person['available_seconds']);
        $response->assertJsonPath('meta.team.internal_seconds', 10 * self::HOUR);
    }

    public function test_placeholder_with_only_absence_project_time_is_still_listed(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Owner);
        $placeholder = Member::factory()->forOrganization($data->organization)->role(Role::Placeholder)->create();
        $absence = $this->absenceProject($data->organization);
        $this->entry($placeholder, $absence, '2026-11-10 08:00:00', 3 * self::HOUR, false);
        $this->actAs($data->user);

        // Act
        $response = $this->getPeople($data->organization, 'this_month');

        // Assert: the logged time keeps the placeholder listed, but counts nowhere
        $response->assertOk();
        $person = $this->personOf($response, $placeholder->getKey());
        $this->assertTrue($person['is_placeholder']);
        $this->assertSame(0, $person['billable_seconds']);
        $this->assertSame(0, $person['internal_seconds']);
        $this->assertSame(0, $person['absence_seconds']);
        $this->assertNull($person['available_seconds']);
    }

    public function test_people_without_minimum_have_no_chargeability_and_stay_out_of_the_team_figures(): void
    {
        // Arrange: the owner is ordinary; an intern has no minimum (20 h agreed, reference only) and an
        // employee stops having one on Monday 16 November
        $data = $this->createUserWithRole(Role::Owner);
        $this->workWeek($data->member, '2026-01-01', 40, 75);
        $client = Project::factory()->forOrganization($data->organization)->billable()->create();
        $this->entries($data->member, $client, 10, 10, true);
        $this->actAs($data->user);
        $before = $this->getPeople($data->organization, 'this_month');
        $intern = Member::factory()->forOrganization($data->organization)->role(Role::Employee)->create();
        $this->workWeek($intern, '2026-01-01', 20, 50, true);
        $this->entries($intern, $client, 2, 5, true);
        $mixed = Member::factory()->forOrganization($data->organization)->role(Role::Employee)->create();
        $this->workWeek($mixed, '2026-01-01', 40, 60);
        $this->workWeek($mixed, '2026-11-16', 0, null, true);
        $this->entries($mixed, $client, 3, 5, true);

        // Act
        $after = $this->getPeople($data->organization, 'this_month');
        $lastMonth = $this->getPeople($data->organization, 'last_month');

        // Assert
        $after->assertOk();
        foreach ([$intern, $mixed] as $member) {
            $person = $this->personOf($after, $member->getKey());
            $this->assertTrue($person['no_minimum']);
            foreach (['weekly_seconds', 'chargeability', 'target_percent', 'gap_points', 'status'] as $key) {
                $this->assertNull($person[$key], $key);
            }
        }
        $this->assertNull($this->personOf($after, $intern->getKey())['available_seconds']);
        // The ten weekdays before the change
        $this->assertSame(80 * self::HOUR, $this->personOf($after, $mixed->getKey())['available_seconds']);
        $this->assertSame(15 * self::HOUR, $this->personOf($after, $mixed->getKey())['billable_seconds']);
        $this->assertFalse($this->personOf($after, $data->member->getKey())['no_minimum']);
        foreach (['available_seconds', 'chargeability', 'target_percent'] as $key) {
            $this->assertNotNull($before->json('meta.team.'.$key), $key);
            $this->assertSame($before->json('meta.team.'.$key), $after->json('meta.team.'.$key), $key);
        }
        // Their billable hours still count in the total
        $this->assertSame(125 * self::HOUR, $after->json('meta.team.billable_seconds'));
        // October came before the change
        $october = $this->personOf($lastMonth, $mixed->getKey());
        $this->assertFalse($october['no_minimum']);
        $this->assertSame(60, $october['target_percent']);
    }

    public function test_without_a_target_there_is_no_gap_and_the_team_target_ignores_the_person(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Owner);
        $this->workWeek($data->member, '2026-01-01', 40, 75);
        $employee = Member::factory()->forOrganization($data->organization)->role(Role::Employee)->create();
        $this->workWeek($employee, '2026-01-01', 40, null);
        $client = Project::factory()->forOrganization($data->organization)->billable()->create();
        $this->entries($employee, $client, 21, 4, true);
        $this->actAs($data->user);

        // Act
        $response = $this->getPeople($data->organization, 'this_month');

        // Assert: 84 of 168 h, with nothing to compare it to
        $response->assertOk();
        $person = $this->personOf($response, $employee->getKey());
        $this->assertEqualsWithDelta(0.5, $person['chargeability'], 1e-9);
        $this->assertNull($person['target_percent']);
        $this->assertNull($person['gap_points']);
        $this->assertNull($person['status']);
        $this->assertFalse($person['no_minimum']);
        $this->assertSame(336 * self::HOUR, $response->json('meta.team.available_seconds'));
        $this->assertEqualsWithDelta(75, $response->json('meta.team.target_percent'), 1e-9);
    }
}
