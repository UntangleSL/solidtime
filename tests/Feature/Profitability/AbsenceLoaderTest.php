<?php

declare(strict_types=1);

namespace Tests\Feature\Profitability;

use App\Enums\Role;
use App\Models\Member;
use App\Models\Organization;
use App\Models\Project;
use App\Profitability\Absence\AbsenceLoader;
use App\Profitability\Enums\AbsenceOverrideKind;
use App\Profitability\Models\CalendarHoliday;
use App\Profitability\Models\HolidayCalendar;
use App\Profitability\Models\MemberAbsenceOverride;
use App\Profitability\Models\MemberDayOff;
use App\Profitability\Models\MemberHolidayCalendar;
use App\Profitability\Models\ProjectAllocation;
use App\Profitability\ProfitabilityServiceProvider;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Tests\TestCaseWithDatabase;

#[CoversClass(AbsenceLoader::class)]
#[UsesClass(HolidayCalendar::class)]
#[UsesClass(CalendarHoliday::class)]
#[UsesClass(MemberHolidayCalendar::class)]
#[UsesClass(MemberDayOff::class)]
#[UsesClass(MemberAbsenceOverride::class)]
#[UsesClass(ProjectAllocation::class)]
#[UsesClass(ProfitabilityServiceProvider::class)]
class AbsenceLoaderTest extends TestCaseWithDatabase
{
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

    private function loader(): AbsenceLoader
    {
        return app(AbsenceLoader::class);
    }

    private function createCalendar(Organization $organization, string $name): HolidayCalendar
    {
        $calendar = new HolidayCalendar;
        $calendar->forceFill(['organization_id' => $organization->getKey(), 'name' => $name]);
        $calendar->save();

        return $calendar;
    }

    private function addHoliday(HolidayCalendar $calendar, string $date, string $name = 'Holiday'): CalendarHoliday
    {
        $holiday = new CalendarHoliday;
        $holiday->forceFill([
            'organization_id' => $calendar->organization_id,
            'calendar_id' => $calendar->getKey(),
            'date' => $date,
            'name' => $name,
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

    private function addOverride(Member $member, AbsenceOverrideKind $kind, string $startsOn, string $endsOn, ?string $note = null): MemberAbsenceOverride
    {
        $override = new MemberAbsenceOverride;
        $override->forceFill([
            'organization_id' => $member->organization_id,
            'member_id' => $member->getKey(),
            'kind' => $kind,
            'starts_on' => $startsOn,
            'ends_on' => $endsOn,
            'note' => $note,
        ]);
        $override->save();

        return $override;
    }

    private function allocate(Project $project, Member $member, string $month, int $plannedSeconds): ProjectAllocation
    {
        $allocation = new ProjectAllocation;
        $allocation->forceFill([
            'organization_id' => $project->organization_id,
            'project_id' => $project->getKey(),
            'member_id' => $member->getKey(),
            'month' => $month,
            'planned_seconds' => $plannedSeconds,
        ]);
        $allocation->save();

        return $allocation;
    }

    /**
     * Runs the write inside a savepoint so the aborted statement does not poison the test transaction
     * (PostgreSQL), and asserts the database rejected it as a duplicate.
     */
    private function assertRejectedAsDuplicate(callable $write, string $message): void
    {
        try {
            DB::transaction(function () use ($write): void {
                $write();
            });
        } catch (UniqueConstraintViolationException) {
            $this->addToAssertionCount(1);

            return;
        }

        $this->fail($message);
    }

    /**
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function march(): array
    {
        return [CarbonImmutable::parse('2027-03-01'), CarbonImmutable::parse('2027-03-31')];
    }

    public function test_holiday_of_the_member_calendar_and_a_day_off_are_loaded(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $calendar = $this->createCalendar($data->organization, 'Madrid');
        $this->addHoliday($calendar, '2027-03-19', 'San José');
        $this->linkCalendar($data->member, $calendar);
        $this->addDayOff($data->member, '2027-03-22', '2027-03-24');
        [$from, $to] = $this->march();

        // Act
        $result = $this->loader()->forMembers($data->organization->getKey(), [$data->member->getKey()], $from, $to);

        // Assert
        $inputs = $result[$data->member->getKey()];
        $this->assertSame(['2027-03-19' => true], $inputs['holidays']);
        $this->assertSame([['2027-03-22', '2027-03-24']], $inputs['days_off']);
        $this->assertSame([], $inputs['works']);
        $this->assertSame([], $inputs['extra']);
    }

    public function test_overrides_are_split_by_kind(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $this->addOverride($data->member, AbsenceOverrideKind::Works, '2027-03-19', '2027-03-19', 'Covers the release');
        $this->addOverride($data->member, AbsenceOverrideKind::DayOff, '2027-03-08', '2027-03-09');
        $this->addOverride($data->member, AbsenceOverrideKind::DayOff, '2027-03-26', '2027-03-26');
        [$from, $to] = $this->march();

        // Act
        $result = $this->loader()->forMembers($data->organization->getKey(), [$data->member->getKey()], $from, $to);

        // Assert
        $inputs = $result[$data->member->getKey()];
        $this->assertSame([['2027-03-19', '2027-03-19']], $inputs['works']);
        $this->assertSame([['2027-03-08', '2027-03-09'], ['2027-03-26', '2027-03-26']], $inputs['extra']);
        $this->assertSame([], $inputs['holidays']);
        $this->assertSame([], $inputs['days_off']);
    }

    public function test_member_without_calendar_has_no_holidays(): void
    {
        // Arrange: a calendar exists and is linked to someone else only
        $data = $this->createUserWithRole(Role::Employee);
        $calendar = $this->createCalendar($data->organization, 'Madrid');
        $this->addHoliday($calendar, '2027-03-19');
        $this->linkCalendar($data->ownerMember, $calendar);
        [$from, $to] = $this->march();

        // Act
        $result = $this->loader()->forMembers(
            $data->organization->getKey(),
            [$data->member->getKey(), $data->ownerMember->getKey()],
            $from,
            $to,
        );

        // Assert
        $this->assertSame([], $result[$data->member->getKey()]['holidays']);
        $this->assertSame(['2027-03-19' => true], $result[$data->ownerMember->getKey()]['holidays']);
    }

    public function test_deleting_a_member_removes_their_planning_rows(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $calendar = $this->createCalendar($data->organization, 'Madrid');
        $this->linkCalendar($data->member, $calendar);
        $this->addDayOff($data->member, '2027-03-22', '2027-03-24');
        $this->addOverride($data->member, AbsenceOverrideKind::Works, '2027-03-19', '2027-03-19');
        $project = Project::factory()->forOrganization($data->organization)->create();
        $this->allocate($project, $data->member, '2027-03-01', 40 * 3600);
        $this->allocate($project, $data->ownerMember, '2027-03-01', 20 * 3600);

        // Act: core deletes in bulk, without Eloquent events
        Member::query()->whereKey($data->member->getKey())->delete();

        // Assert
        $memberId = $data->member->getKey();
        $this->assertSame(0, MemberHolidayCalendar::query()->where('member_id', '=', $memberId)->count());
        $this->assertSame(0, MemberDayOff::query()->where('member_id', '=', $memberId)->count());
        $this->assertSame(0, MemberAbsenceOverride::query()->where('member_id', '=', $memberId)->count());
        $this->assertSame(0, ProjectAllocation::query()->where('member_id', '=', $memberId)->count());
        // The calendar and the other person's allocation stay
        $this->assertTrue(HolidayCalendar::query()->whereKey($calendar->getKey())->exists());
        $this->assertSame(1, ProjectAllocation::query()->where('member_id', '=', $data->ownerMember->getKey())->count());
    }

    public function test_deleting_a_calendar_unlinks_its_people(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $calendar = $this->createCalendar($data->organization, 'Madrid');
        $this->addHoliday($calendar, '2027-03-19');
        $this->linkCalendar($data->member, $calendar);
        $this->linkCalendar($data->ownerMember, $calendar);

        // Act
        HolidayCalendar::query()->whereKey($calendar->getKey())->delete();

        // Assert
        $this->assertSame(0, MemberHolidayCalendar::query()->where('calendar_id', '=', $calendar->getKey())->count());
        $this->assertSame(0, CalendarHoliday::query()->where('calendar_id', '=', $calendar->getKey())->count());
        $this->assertTrue(Member::query()->whereKey($data->member->getKey())->exists());
        [$from, $to] = $this->march();
        $result = $this->loader()->forMembers($data->organization->getKey(), [$data->member->getKey()], $from, $to);
        $this->assertSame([], $result[$data->member->getKey()]['holidays']);
    }

    public function test_deleting_a_project_removes_its_allocations(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $project = Project::factory()->forOrganization($data->organization)->create();
        $otherProject = Project::factory()->forOrganization($data->organization)->create();
        $this->allocate($project, $data->member, '2027-03-01', 40 * 3600);
        $this->allocate($project, $data->member, '2027-04-01', 30 * 3600);
        $this->allocate($otherProject, $data->member, '2027-03-01', 10 * 3600);

        // Act
        Project::query()->whereKey($project->getKey())->delete();

        // Assert
        $this->assertSame(0, ProjectAllocation::query()->where('project_id', '=', $project->getKey())->count());
        $this->assertSame(1, ProjectAllocation::query()->where('project_id', '=', $otherProject->getKey())->count());
    }

    public function test_unique_keys_reject_duplicates(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $other = $this->createUserWithRole(Role::Owner);
        $calendar = $this->createCalendar($data->organization, 'Madrid');
        $secondCalendar = $this->createCalendar($data->organization, 'Barcelona');
        $this->addHoliday($calendar, '2027-03-19');
        $this->linkCalendar($data->member, $calendar);
        $project = Project::factory()->forOrganization($data->organization)->create();
        $this->allocate($project, $data->member, '2027-03-01', 40 * 3600);

        // Act + Assert
        $this->assertRejectedAsDuplicate(
            fn () => $this->createCalendar($data->organization, 'Madrid'),
            'A calendar name must be unique per organization',
        );
        $this->assertRejectedAsDuplicate(
            fn () => $this->addHoliday($calendar, '2027-03-19', 'Again'),
            'A holiday date must be unique per calendar',
        );
        $this->assertRejectedAsDuplicate(
            fn () => $this->linkCalendar($data->member, $secondCalendar),
            'A member must have at most one holiday calendar',
        );
        $this->assertRejectedAsDuplicate(
            fn () => $this->allocate($project, $data->member, '2027-03-01', 10 * 3600),
            'A (project, member, month) allocation must be unique',
        );

        // The same calendar name in another organization is accepted, and so is the same date in another calendar
        $foreign = $this->createCalendar($other->organization, 'Madrid');
        $this->addHoliday($secondCalendar, '2027-03-19');
        $this->assertSame(2, HolidayCalendar::query()->where('name', '=', 'Madrid')->count());
        $this->assertSame($other->organization->getKey(), $foreign->organization_id);
        $this->assertSame(2, CalendarHoliday::query()->whereDate('date', '=', '2027-03-19')->count());
    }

    public function test_rows_outside_the_range_are_ignored(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $calendar = $this->createCalendar($data->organization, 'Madrid');
        $this->addHoliday($calendar, '2027-02-28');
        $this->addHoliday($calendar, '2027-04-01');
        $this->linkCalendar($data->member, $calendar);
        $this->addDayOff($data->member, '2027-02-20', '2027-02-28');
        $this->addDayOff($data->member, '2027-02-25', '2027-03-02');
        $this->addOverride($data->member, AbsenceOverrideKind::DayOff, '2027-04-01', '2027-04-02');
        $this->addOverride($data->member, AbsenceOverrideKind::Works, '2027-04-01', '2027-04-01');
        [$from, $to] = $this->march();

        // Act
        $result = $this->loader()->forMembers($data->organization->getKey(), [$data->member->getKey()], $from, $to);

        // Assert: only the day off spanning the range start is returned, as stored (unclipped)
        $inputs = $result[$data->member->getKey()];
        $this->assertSame([], $inputs['holidays']);
        $this->assertSame([['2027-02-25', '2027-03-02']], $inputs['days_off']);
        $this->assertSame([], $inputs['works']);
        $this->assertSame([], $inputs['extra']);
    }

    public function test_rows_of_another_organization_are_ignored(): void
    {
        // Arrange: the other organization has its own calendar, linked to its own member, with absence rows
        $data = $this->createUserWithRole(Role::Employee);
        $foreign = $this->createUserWithRole(Role::Employee);
        $foreignCalendar = $this->createCalendar($foreign->organization, 'Madrid');
        $this->addHoliday($foreignCalendar, '2027-03-19');
        $this->linkCalendar($foreign->member, $foreignCalendar);
        $this->addDayOff($foreign->member, '2027-03-22', '2027-03-24');
        $this->addOverride($foreign->member, AbsenceOverrideKind::Works, '2027-03-05', '2027-03-05', 'Private note');
        $this->addOverride($foreign->member, AbsenceOverrideKind::DayOff, '2027-03-12', '2027-03-12');
        $ownCalendar = $this->createCalendar($data->organization, 'Valencia');
        $this->addHoliday($ownCalendar, '2027-03-18');
        $this->linkCalendar($data->member, $ownCalendar);
        [$from, $to] = $this->march();

        // Act: a foreign member id is passed with the own organization
        $result = $this->loader()->forMembers(
            $data->organization->getKey(),
            [$data->member->getKey(), $foreign->member->getKey()],
            $from,
            $to,
        );

        // Assert
        $empty = ['holidays' => [], 'days_off' => [], 'works' => [], 'extra' => []];
        $this->assertSame($empty, $result[$foreign->member->getKey()]);
        $this->assertSame(['2027-03-18' => true], $result[$data->member->getKey()]['holidays']);
        $this->assertSame([], $result[$data->member->getKey()]['days_off']);
    }

    public function test_every_requested_member_is_in_the_result(): void
    {
        // Arrange: three members, only one with data
        $data = $this->createUserWithRole(Role::Employee);
        $third = Member::factory()->forOrganization($data->organization)->role(Role::Employee)->create();
        $this->addDayOff($data->member, '2027-03-22', '2027-03-24');
        $memberIds = [$data->member->getKey(), $data->ownerMember->getKey(), $third->getKey()];
        [$from, $to] = $this->march();

        // Act
        $result = $this->loader()->forMembers($data->organization->getKey(), $memberIds, $from, $to);

        // Assert
        $this->assertEqualsCanonicalizing($memberIds, array_keys($result));
        $empty = ['holidays' => [], 'days_off' => [], 'works' => [], 'extra' => []];
        $this->assertSame($empty, $result[$data->ownerMember->getKey()]);
        $this->assertSame($empty, $result[$third->getKey()]);
        $this->assertSame([['2027-03-22', '2027-03-24']], $result[$data->member->getKey()]['days_off']);
    }

    public function test_three_queries_for_many_members(): void
    {
        // Arrange: ten members, each with a calendar, a day off and both override kinds
        $data = $this->createUserWithRole(Role::Owner);
        $calendar = $this->createCalendar($data->organization, 'Madrid');
        $this->addHoliday($calendar, '2027-03-19');
        $memberIds = [];
        for ($i = 0; $i < 10; $i++) {
            $member = Member::factory()->forOrganization($data->organization)->role(Role::Employee)->create();
            $this->linkCalendar($member, $calendar);
            $this->addDayOff($member, '2027-03-22', '2027-03-24');
            $this->addOverride($member, AbsenceOverrideKind::Works, '2027-03-19', '2027-03-19');
            $this->addOverride($member, AbsenceOverrideKind::DayOff, '2027-03-26', '2027-03-26');
            $memberIds[] = $member->getKey();
        }
        [$from, $to] = $this->march();
        $this->enableQueryLog();

        // Act
        $result = $this->loader()->forMembers($data->organization->getKey(), $memberIds, $from, $to);

        // Assert
        $this->assertQueryCount(3);
        $this->assertCount(10, $result);
        foreach ($memberIds as $memberId) {
            $this->assertSame(['2027-03-19' => true], $result[$memberId]['holidays']);
            $this->assertSame([['2027-03-22', '2027-03-24']], $result[$memberId]['days_off']);
            $this->assertSame([['2027-03-19', '2027-03-19']], $result[$memberId]['works']);
            $this->assertSame([['2027-03-26', '2027-03-26']], $result[$memberId]['extra']);
        }
    }

    public function test_empty_member_list_runs_no_query(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Owner);
        [$from, $to] = $this->march();
        $this->enableQueryLog();

        // Act
        $result = $this->loader()->forMembers($data->organization->getKey(), [], $from, $to);

        // Assert
        $this->assertSame([], $result);
        $this->assertQueryCount(0);
    }
}
