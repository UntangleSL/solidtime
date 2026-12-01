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
use App\Profitability\Allocation\AllocationTotalsQuery;
use App\Profitability\Http\Controllers\OccupancyViewController;
use App\Profitability\Models\AbsenceProject;
use App\Profitability\Models\CalendarHoliday;
use App\Profitability\Models\HolidayCalendar;
use App\Profitability\Models\MemberHolidayCalendar;
use App\Profitability\Models\MemberWorkWeek;
use App\Profitability\Models\ProjectAllocation;
use App\Profitability\ProfitabilityServiceProvider;
use App\Profitability\Reporting\AvailabilityService;
use App\Profitability\Reporting\AvailableHoursCalculator;
use App\Profitability\Reporting\ConsumptionQuery;
use App\Profitability\Reporting\LoggedHoursQuery;
use App\Profitability\Reporting\OccupancyService;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\CoversClass;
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
#[UsesClass(ProfitabilityAccess::class)]
#[UsesClass(AccessScope::class)]
#[UsesClass(ConsumptionQuery::class)]
#[UsesClass(ProfitabilityServiceProvider::class)]
class OccupancyViewTest extends TestCaseWithDatabase
{
    private const int HOUR = 3600;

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

    private function getOccupancy(Organization $organization, ?string $from = null): TestResponse
    {
        $parameters = ['organization' => $organization->getKey()];
        if ($from !== null) {
            $parameters['from'] = $from;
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

    public function test_owner_reads_six_months_of_available_assigned_and_logged(): void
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
        $response->assertJsonPath('meta.months', ['2027-03-01', '2027-04-01', '2027-05-01', '2027-06-01', '2027-07-01', '2027-08-01']);
        $response->assertJsonPath('meta.current_month', '2027-03-01');
        $response->assertJsonPath('meta.today', '2027-03-10');
        $person = $this->personOf($response, $data->member->getKey());
        $this->assertSame(['member_id', 'name', 'is_placeholder', 'months'], array_keys($person));
        $this->assertFalse($person['is_placeholder']);
        $this->assertCount(6, $person['months']);
        $march = $this->monthOf($response, $data->member->getKey(), '2027-03-01');
        // 23 weekdays x 8 h minus the holiday = 176 h
        $this->assertSame([
            'month' => '2027-03-01',
            'available_seconds' => 176 * self::HOUR,
            'assigned_seconds' => 80 * self::HOUR,
            'logged_seconds' => 10 * self::HOUR,
        ], $march);
        $may = $this->monthOf($response, $data->member->getKey(), '2027-05-01');
        $this->assertSame(0, $may['assigned_seconds']);
        $this->assertNull($may['logged_seconds']);
        $this->assertIsInt($may['available_seconds']);
    }
}
