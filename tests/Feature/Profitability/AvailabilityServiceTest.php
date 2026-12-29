<?php

declare(strict_types=1);

namespace Tests\Feature\Profitability;

use App\Enums\Role;
use App\Models\Member;
use App\Models\Organization;
use App\Models\Project;
use App\Profitability\Absence\AbsenceLoader;
use App\Profitability\Absence\AbsenceResolver;
use App\Profitability\Absence\OverAllocationNotice;
use App\Profitability\Allocation\AllocationTotalsQuery;
use App\Profitability\Enums\AbsenceOverrideKind;
use App\Profitability\Models\CalendarHoliday;
use App\Profitability\Models\HolidayCalendar;
use App\Profitability\Models\MemberAbsenceOverride;
use App\Profitability\Models\MemberDayOff;
use App\Profitability\Models\MemberHolidayCalendar;
use App\Profitability\Models\MemberWorkWeek;
use App\Profitability\Models\ProjectAllocation;
use App\Profitability\ProfitabilityServiceProvider;
use App\Profitability\Reporting\AvailabilityService;
use App\Profitability\Reporting\AvailableHoursCalculator;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Tests\TestCaseWithDatabase;

#[CoversClass(AvailabilityService::class)]
#[CoversClass(AllocationTotalsQuery::class)]
#[CoversClass(OverAllocationNotice::class)]
#[UsesClass(AbsenceLoader::class)]
#[UsesClass(AbsenceResolver::class)]
#[UsesClass(AvailableHoursCalculator::class)]
#[UsesClass(HolidayCalendar::class)]
#[UsesClass(CalendarHoliday::class)]
#[UsesClass(MemberHolidayCalendar::class)]
#[UsesClass(MemberDayOff::class)]
#[UsesClass(MemberAbsenceOverride::class)]
#[UsesClass(MemberWorkWeek::class)]
#[UsesClass(ProjectAllocation::class)]
#[UsesClass(ProfitabilityServiceProvider::class)]
class AvailabilityServiceTest extends TestCaseWithDatabase
{
    private const int HOUR = 3600;

    // Weekdays: March 2027 has 23, April 22, May 21
    private const array MONTHS = ['2027-03-01', '2027-04-01', '2027-05-01'];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-03-10 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function service(): AvailabilityService
    {
        return app(AvailabilityService::class);
    }

    private function totals(): AllocationTotalsQuery
    {
        return app(AllocationTotalsQuery::class);
    }

    private function employee(Organization $organization): Member
    {
        return Member::factory()->forOrganization($organization)->role(Role::Employee)->create();
    }

    private function workWeek(Member $member, string $effectiveFrom, int $weeklyHours, bool $noMinimum = false): MemberWorkWeek
    {
        $week = new MemberWorkWeek;
        $week->forceFill([
            'organization_id' => $member->organization_id,
            'member_id' => $member->getKey(),
            'effective_from' => $effectiveFrom,
            'weekly_seconds' => $weeklyHours * self::HOUR,
            'chargeability_target_percent' => $noMinimum ? null : 75,
            'no_minimum' => $noMinimum,
        ]);
        $week->save();

        return $week;
    }

    private function createCalendar(Organization $organization, string $name): HolidayCalendar
    {
        $calendar = new HolidayCalendar;
        $calendar->forceFill(['organization_id' => $organization->getKey(), 'name' => $name]);
        $calendar->save();

        return $calendar;
    }

    private function addHoliday(HolidayCalendar $calendar, string $date): CalendarHoliday
    {
        $holiday = new CalendarHoliday;
        $holiday->forceFill([
            'organization_id' => $calendar->organization_id,
            'calendar_id' => $calendar->getKey(),
            'date' => $date,
            'name' => 'Holiday',
        ]);
        $holiday->save();

        return $holiday;
    }

    private function linkCalendar(Member $member, HolidayCalendar $calendar): MemberHolidayCalendar
    {
        $link = new MemberHolidayCalendar;
        $link->forceFill([
            'organization_id' => $member->organization_id,
            'member_id' => $member->getKey(),
            'calendar_id' => $calendar->getKey(),
        ]);
        $link->save();

        return $link;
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

    private function allocate(Project $project, Member $member, string $month, int $plannedHours): ProjectAllocation
    {
        $allocation = new ProjectAllocation;
        $allocation->forceFill([
            'organization_id' => $project->organization_id,
            'project_id' => $project->getKey(),
            'member_id' => $member->getKey(),
            'month' => $month,
            'planned_seconds' => $plannedHours * self::HOUR,
        ]);
        $allocation->save();

        return $allocation;
    }

    public function test_months_for_subtracts_each_month_absence(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Owner);
        $member = $this->employee($data->organization);
        $this->workWeek($member, '2027-01-01', 40);
        $calendar = $this->createCalendar($data->organization, 'Madrid 2027');
        // Friday 19 March 2027
        $this->addHoliday($calendar, '2027-03-19');
        $this->linkCalendar($member, $calendar);
        // Wednesday 14 April 2027
        $this->addDayOff($member, '2027-04-14', '2027-04-14');

        // Act
        $months = $this->service()->monthsFor($data->organization, [$member->getKey()], self::MONTHS);

        // Assert
        $this->assertSame([
            $member->getKey() => [
                '2027-03-01' => 22 * 8 * self::HOUR,
                '2027-04-01' => 21 * 8 * self::HOUR,
                '2027-05-01' => 21 * 8 * self::HOUR,
            ],
        ], $months);
    }

    public function test_member_without_working_week_has_null_months(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Owner);
        $withoutWeek = $this->employee($data->organization);
        $startsInApril = $this->employee($data->organization);
        $this->workWeek($startsInApril, '2027-04-01', 40);
        $this->addDayOff($withoutWeek, '2027-03-15', '2027-03-19');

        // Act
        $months = $this->service()->monthsFor($data->organization, [$withoutWeek->getKey(), $startsInApril->getKey()], self::MONTHS);
        $range = $this->service()->rangeFor(
            $data->organization,
            [$withoutWeek->getKey()],
            CarbonImmutable::parse('2027-03-01'),
            CarbonImmutable::parse('2027-03-31'),
        );

        // Assert
        $this->assertSame(['2027-03-01' => null, '2027-04-01' => null, '2027-05-01' => null], $months[$withoutWeek->getKey()]);
        $this->assertSame(
            ['2027-03-01' => null, '2027-04-01' => 22 * 8 * self::HOUR, '2027-05-01' => 21 * 8 * self::HOUR],
            $months[$startsInApril->getKey()],
        );
        $this->assertSame([$withoutWeek->getKey() => ['gross_seconds' => null, 'available_seconds' => null]], $range);
    }

    public function test_working_week_change_mid_window_applies_per_month(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Owner);
        $member = $this->employee($data->organization);
        $this->workWeek($member, '2027-01-01', 40);
        $this->workWeek($member, '2027-04-01', 20);
        // Monday 3 May 2027 off, at the new 4 h day
        $this->addDayOff($member, '2027-05-03', '2027-05-03');

        // Act
        $months = $this->service()->monthsFor($data->organization, [$member->getKey()], ['2027-05-01', '2027-03-01', '2027-04-15']);

        // Assert: keyed by first of month, oldest first
        $this->assertSame([
            '2027-03-01' => 23 * 8 * self::HOUR,
            '2027-04-01' => 22 * 4 * self::HOUR,
            '2027-05-01' => 20 * 4 * self::HOUR,
        ], $months[$member->getKey()]);
    }

    public function test_days_off_count_ignores_holidays_and_works_overrides(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Owner);
        $member = $this->employee($data->organization);
        $this->workWeek($member, '2027-01-01', 40);
        $calendar = $this->createCalendar($data->organization, 'Madrid 2027');
        $this->addHoliday($calendar, '2027-03-19');
        $this->linkCalendar($member, $calendar);
        // Monday 8 to Sunday 14 March: five weekdays, the weekend never counts
        $this->addDayOff($member, '2027-03-08', '2027-03-14');
        // Wednesday 10 March is worked after all
        $this->addOverride($member, AbsenceOverrideKind::Works, '2027-03-10', '2027-03-10');
        // Monday 22 March: an Admin extra day off
        $this->addOverride($member, AbsenceOverrideKind::DayOff, '2027-03-22', '2027-03-22');
        // A day off in April is outside the March window
        $this->addDayOff($member, '2027-04-14', '2027-04-14');

        // Act
        $march = $this->service()->daysOffCount($data->organization, $member->getKey(), CarbonImmutable::parse('2027-03-01'), CarbonImmutable::parse('2027-03-31'));
        $may = $this->service()->daysOffCount($data->organization, $member->getKey(), CarbonImmutable::parse('2027-05-01'), CarbonImmutable::parse('2027-05-31'));

        // Assert: 4 days off plus 1 extra day off; the holiday on the 19th is not counted
        $this->assertSame(5, $march);
        $this->assertSame(0, $may);
    }

    public function test_assigned_totals_group_by_member_and_month_and_can_exclude_a_project(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Owner);
        $first = $this->employee($data->organization);
        $second = $this->employee($data->organization);
        $alpha = Project::factory()->forOrganization($data->organization)->create();
        $beta = Project::factory()->forOrganization($data->organization)->create();
        $this->allocate($alpha, $first, '2027-03-01', 40);
        $this->allocate($beta, $first, '2027-03-01', 20);
        $this->allocate($alpha, $first, '2027-04-01', 10);
        $this->allocate($alpha, $second, '2027-03-01', 30);
        // February is outside the requested months
        $this->allocate($alpha, $first, '2027-02-01', 99);
        $organizationId = $data->organization->getKey();

        // Act
        $all = $this->totals()->assignedByMemberMonth($organizationId, ['2027-03-01', '2027-04-20']);
        $withoutAlpha = $this->totals()->assignedByMemberMonth($organizationId, ['2027-03-01', '2027-04-01'], null, $alpha->getKey());
        $onlySecond = $this->totals()->assignedByMemberMonth($organizationId, ['2027-03-01', '2027-04-01'], [$second->getKey()]);
        $noMembers = $this->totals()->assignedByMemberMonth($organizationId, ['2027-03-01'], []);

        // Assert
        $this->assertCount(2, $all);
        $this->assertSame(['2027-03-01' => 60 * self::HOUR, '2027-04-01' => 10 * self::HOUR], $this->sorted($all[$first->getKey()]));
        $this->assertSame(['2027-03-01' => 30 * self::HOUR], $all[$second->getKey()]);
        $this->assertSame([$first->getKey() => ['2027-03-01' => 20 * self::HOUR]], $withoutAlpha);
        $this->assertSame([$second->getKey() => ['2027-03-01' => 30 * self::HOUR]], $onlySecond);
        $this->assertSame([], $noMembers);
    }

    public function test_totals_of_another_organization_are_not_counted(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Owner);
        $other = $this->createUserWithRole(Role::Owner);
        $member = $this->employee($data->organization);
        $foreign = $this->employee($other->organization);
        $this->workWeek($foreign, '2027-01-01', 40);
        $ours = Project::factory()->forOrganization($data->organization)->create();
        $theirs = Project::factory()->forOrganization($other->organization)->create();
        $this->allocate($ours, $member, '2027-03-01', 12);
        $this->allocate($theirs, $foreign, '2027-03-01', 50);

        // Act
        $totals = $this->totals()->assignedByMemberMonth($data->organization->getKey(), ['2027-03-01'], [$member->getKey(), $foreign->getKey()]);
        $months = $this->service()->monthsFor($data->organization, [$foreign->getKey()], ['2027-03-01']);

        // Assert: only this organization's rows count, the foreign working week too is not read
        $this->assertSame([$member->getKey() => ['2027-03-01' => 12 * self::HOUR]], $totals);
        $this->assertSame([$foreign->getKey() => ['2027-03-01' => null]], $months);
    }

    public function test_months_without_minimum_are_null_and_flagged(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Owner);
        $organization = $data->organization;
        $ordinary = $this->employee($organization);
        $this->workWeek($ordinary, '2027-01-01', 40);
        $zeroWeek = $this->employee($organization);
        $this->workWeek($zeroWeek, '2027-01-01', 0);
        $unset = $this->employee($organization);
        // Hours agreed with an intern never become available hours
        $intern = $this->employee($organization);
        $this->workWeek($intern, '2027-01-01', 20, true);
        // Ordinary until Wednesday 14 April, no minimum from Thursday the 15th
        $leaves = $this->employee($organization);
        $this->workWeek($leaves, '2027-01-01', 40);
        $this->workWeek($leaves, '2027-04-15', 0, true);
        $this->addDayOff($leaves, '2027-04-14', '2027-04-14');
        // No minimum until 14 April, an employee from the 15th
        $joins = $this->employee($organization);
        $this->workWeek($joins, '2027-01-01', 0, true);
        $this->workWeek($joins, '2027-04-15', 40);
        $memberIds = array_map(
            static fn (Member $member): string => $member->getKey(),
            [$ordinary, $zeroWeek, $unset, $intern, $leaves, $joins],
        );

        // Act
        $available = $this->service()->monthsFor($organization, $memberIds, self::MONTHS);
        $flags = $this->service()->noMinimumMonths($organization, $memberIds, self::MONTHS);

        // Assert
        $none = ['2027-03-01' => null, '2027-04-01' => null, '2027-05-01' => null];
        $never = ['2027-03-01' => false, '2027-04-01' => false, '2027-05-01' => false];
        $always = ['2027-03-01' => true, '2027-04-01' => true, '2027-05-01' => true];
        $this->assertSame($never, $flags[$ordinary->getKey()]);
        $this->assertSame(['2027-03-01' => 0, '2027-04-01' => 0, '2027-05-01' => 0], $available[$zeroWeek->getKey()]);
        $this->assertSame($never, $flags[$zeroWeek->getKey()]);
        $this->assertSame($none, $available[$unset->getKey()]);
        $this->assertSame($never, $flags[$unset->getKey()]);
        $this->assertSame($none, $available[$intern->getKey()]);
        $this->assertSame($always, $flags[$intern->getKey()]);
        // 1 to 14 April has 10 weekdays, one of them off
        $this->assertSame(['2027-03-01' => 23 * 8 * self::HOUR, '2027-04-01' => 9 * 8 * self::HOUR, '2027-05-01' => null], $available[$leaves->getKey()]);
        $this->assertSame(['2027-03-01' => false, '2027-04-01' => true, '2027-05-01' => true], $flags[$leaves->getKey()]);
        // 15 to 30 April has 12 weekdays
        $this->assertSame(['2027-03-01' => null, '2027-04-01' => 12 * 8 * self::HOUR, '2027-05-01' => 21 * 8 * self::HOUR], $available[$joins->getKey()]);
        $this->assertSame(['2027-03-01' => true, '2027-04-01' => true, '2027-05-01' => false], $flags[$joins->getKey()]);
    }

    public function test_months_and_flags_share_one_reading_of_the_working_weeks(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Owner);
        $member = $this->employee($data->organization);
        $this->workWeek($member, '2027-01-01', 0, true);
        $memberIds = [$member->getKey()];

        // Act
        DB::flushQueryLog();
        DB::enableQueryLog();
        $workWeeks = $this->service()->workWeeks($data->organization, $memberIds);
        $available = $this->service()->monthsFor($data->organization, $memberIds, ['2027-03-01'], $workWeeks);
        $flags = $this->service()->noMinimumMonths($data->organization, $memberIds, ['2027-03-01'], $workWeeks);
        $queries = array_filter(array_column(DB::getQueryLog(), 'query'), static fn (string $query): bool => str_contains($query, 'member_work_weeks'));
        DB::disableQueryLog();

        // Assert
        $this->assertCount(1, $queries);
        $this->assertSame([$member->getKey() => ['2027-03-01' => null]], $available);
        $this->assertSame([$member->getKey() => ['2027-03-01' => true]], $flags);
    }

    public function test_month_progress_counts_only_the_ordinary_days(): void
    {
        // Arrange: today is Wednesday 10 March 2027; one person has no minimum from Monday the 15th
        $data = $this->createUserWithRole(Role::Owner);
        $mixed = $this->employee($data->organization);
        $this->workWeek($mixed, '2027-01-01', 40);
        $this->workWeek($mixed, '2027-03-15', 0, true);
        $intern = $this->employee($data->organization);
        $this->workWeek($intern, '2027-01-01', 0, true);
        $unset = $this->employee($data->organization);

        // Act
        $progress = $this->service()->monthProgress(
            $data->organization,
            [$mixed->getKey(), $intern->getKey(), $unset->getKey()],
            CarbonImmutable::parse('2027-03-10'),
        );

        // Assert
        $this->assertSame([
            'available_seconds' => 80 * self::HOUR,
            'elapsed_seconds' => 56 * self::HOUR,
            'working_days' => 10,
            'elapsed_working_days' => 7,
            'working_days_left' => 2,
            'no_minimum' => true,
        ], $progress[$mixed->getKey()]);
        $nothing = [
            'available_seconds' => null,
            'elapsed_seconds' => null,
            'working_days' => 0,
            'elapsed_working_days' => 0,
            'working_days_left' => 0,
        ];
        $this->assertSame($nothing + ['no_minimum' => true], $progress[$intern->getKey()]);
        $this->assertSame($nothing + ['no_minimum' => false], $progress[$unset->getKey()]);
    }

    public function test_over_allocation_is_never_reported_for_a_month_without_minimum(): void
    {
        // Arrange: 60 h planned in April for an intern, a person nobody set a working week for, and one who
        // stops having a minimum on Thursday 15 April (10 weekdays before it, 40 h at 4 h a day)
        $data = $this->createUserWithRole(Role::Owner);
        $project = Project::factory()->forOrganization($data->organization)->create();
        $intern = $this->employee($data->organization);
        $this->workWeek($intern, '2027-01-01', 0, true);
        $unset = $this->employee($data->organization);
        $mixed = $this->employee($data->organization);
        $this->workWeek($mixed, '2027-01-01', 20);
        $this->workWeek($mixed, '2027-04-15', 0, true);
        foreach ([$intern, $unset, $mixed] as $member) {
            $this->allocate($project, $member, '2027-04-01', 60);
        }

        // Act
        $notice = fn (Member $member): array => app(OverAllocationNotice::class)
            ->forRange($data->organization, $member->getKey(), '2027-04-12', '2027-04-16', '2027-03-10');

        // Assert
        $this->assertSame([], $notice($intern));
        $this->assertSame([], $notice($mixed));
        $this->assertSame([
            ['month' => '2027-04-01', 'assigned_seconds' => 60 * self::HOUR, 'available_seconds' => 0],
        ], $notice($unset));
    }

    public function test_months_for_runs_a_fixed_number_of_queries_for_many_members(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Owner);
        $calendar = $this->createCalendar($data->organization, 'Madrid 2027');
        $this->addHoliday($calendar, '2027-03-19');
        $memberIds = [];
        for ($i = 0; $i < 10; $i++) {
            $member = $this->employee($data->organization);
            $this->workWeek($member, '2027-01-01', 40);
            $this->linkCalendar($member, $calendar);
            $this->addDayOff($member, '2027-04-14', '2027-04-14');
            $this->addOverride($member, AbsenceOverrideKind::DayOff, '2027-05-03', '2027-05-03');
            $memberIds[] = $member->getKey();
        }
        $months = ['2027-03-01', '2027-04-01', '2027-05-01', '2027-06-01', '2027-07-01', '2027-08-01'];

        // Act
        DB::flushQueryLog();
        DB::enableQueryLog();
        $result = $this->service()->monthsFor($data->organization, $memberIds, $months);
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        // Assert
        $this->assertLessThanOrEqual(4, $queries);
        $this->assertCount(10, $result);
        foreach ($memberIds as $memberId) {
            $this->assertSame(22 * 8 * self::HOUR, $result[$memberId]['2027-03-01']);
            $this->assertSame(21 * 8 * self::HOUR, $result[$memberId]['2027-04-01']);
            $this->assertSame(20 * 8 * self::HOUR, $result[$memberId]['2027-05-01']);
        }
    }

    /**
     * @param  array<string, int>  $months
     * @return array<string, int>
     */
    private function sorted(array $months): array
    {
        ksort($months);

        return $months;
    }
}
