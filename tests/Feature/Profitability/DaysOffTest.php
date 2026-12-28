<?php

declare(strict_types=1);

namespace Tests\Feature\Profitability;

use App\Enums\Role;
use App\Models\Client;
use App\Models\Member;
use App\Models\Organization;
use App\Models\Project;
use App\Models\User;
use App\Profitability\Absence\AbsenceLoader;
use App\Profitability\Absence\AbsenceResolver;
use App\Profitability\Absence\OverAllocationNotice;
use App\Profitability\Access\AccessScope;
use App\Profitability\Access\ProfitabilityAccess;
use App\Profitability\Allocation\AllocationTotalsQuery;
use App\Profitability\Closing\ClosedMonthGuard;
use App\Profitability\Closing\ClosingCalendar;
use App\Profitability\Closing\ClosingCopy;
use App\Profitability\Closing\ClosingSettings;
use App\Profitability\Closing\MonthState;
use App\Profitability\Enums\AbsenceOverrideKind;
use App\Profitability\Http\Controllers\DaysOffController;
use App\Profitability\Http\Requests\DayOffRequest;
use App\Profitability\Models\CalendarHoliday;
use App\Profitability\Models\ClientAccountManager;
use App\Profitability\Models\ClosingLength;
use App\Profitability\Models\ClosingSetting;
use App\Profitability\Models\HolidayCalendar;
use App\Profitability\Models\MemberAbsenceOverride;
use App\Profitability\Models\MemberDayOff;
use App\Profitability\Models\MemberHolidayCalendar;
use App\Profitability\Models\MemberMonthClosure;
use App\Profitability\Models\MemberWorkWeek;
use App\Profitability\Models\ProjectAllocation;
use App\Profitability\Models\ProjectManager;
use App\Profitability\ProfitabilityServiceProvider;
use App\Profitability\Reporting\AvailabilityService;
use App\Profitability\Reporting\AvailableHoursCalculator;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use Tests\Feature\Profitability\Support\InteractsWithClosing;
use Tests\TestCaseWithDatabase;

#[CoversClass(DaysOffController::class)]
#[CoversClass(DayOffRequest::class)]
#[UsesClass(AbsenceResolver::class)]
#[UsesClass(AbsenceLoader::class)]
#[UsesClass(OverAllocationNotice::class)]
#[UsesClass(AvailabilityService::class)]
#[UsesClass(AvailableHoursCalculator::class)]
#[UsesClass(AllocationTotalsQuery::class)]
#[UsesClass(MemberDayOff::class)]
#[UsesClass(MemberAbsenceOverride::class)]
#[UsesClass(MemberWorkWeek::class)]
#[UsesClass(ProjectAllocation::class)]
#[UsesClass(ProjectManager::class)]
#[UsesClass(ClientAccountManager::class)]
#[UsesClass(HolidayCalendar::class)]
#[UsesClass(CalendarHoliday::class)]
#[UsesClass(MemberHolidayCalendar::class)]
#[UsesClass(ProfitabilityAccess::class)]
#[UsesClass(AccessScope::class)]
#[UsesClass(ClosedMonthGuard::class)]
#[UsesClass(ClosingCalendar::class)]
#[UsesClass(ClosingCopy::class)]
#[UsesClass(ClosingSettings::class)]
#[UsesClass(MonthState::class)]
#[UsesClass(ClosingSetting::class)]
#[UsesClass(ClosingLength::class)]
#[UsesClass(MemberMonthClosure::class)]
#[UsesClass(ProfitabilityServiceProvider::class)]
class DaysOffTest extends TestCaseWithDatabase
{
    // For closingSettings() and closeMonth(); workWeek() and allocate() below replace the trait's own
    use InteractsWithClosing;

    private const int HOUR = 3600;

    private const string JANUARY_CLOSED = 'Jan 2027 is closed, so your days off in it can\'t change. Ask an Owner or Admin.';

    /**
     * Fails on any key naming money, at any depth (the same pattern as the Phase 8 matrix).
     */
    private const string MONEY_KEY = '/(amount|cost|margin|revenue|cents)/i';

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

    /**
     * createUserWithRole associates the current organization of a non-owner without saving it.
     */
    private function actAs(User $user): void
    {
        $user->save();
        $this->actingAs($user);
    }

    /**
     * @param  array<string, string>  $query
     */
    private function getMine(Organization $organization, array $query = []): TestResponse
    {
        return $this->getJson(route('profitability.me.days_off', [
            'organization' => $organization->getKey(),
            ...$query,
        ], false));
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function postMine(Organization $organization, array $body): TestResponse
    {
        return $this->postJson(route('profitability.me.days_off.store', [
            'organization' => $organization->getKey(),
        ], false), $body);
    }

    private function deleteMine(Organization $organization, string $dayOffId): TestResponse
    {
        return $this->deleteJson(route('profitability.me.days_off.destroy', [
            'organization' => $organization->getKey(),
            'dayOff' => $dayOffId,
        ], false));
    }

    private function calendar(Organization $organization, string $name): HolidayCalendar
    {
        $calendar = new HolidayCalendar;
        $calendar->forceFill(['organization_id' => $organization->getKey(), 'name' => $name]);
        $calendar->save();

        return $calendar;
    }

    private function holiday(HolidayCalendar $calendar, string $date, string $name): CalendarHoliday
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

    private function link(Member $member, HolidayCalendar $calendar): MemberHolidayCalendar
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

    private function dayOff(Member $member, string $startsOn, string $endsOn): MemberDayOff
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
     * @param  array<string, string>  $query
     */
    private function getAdmin(Organization $organization, string $memberId, array $query = []): TestResponse
    {
        return $this->getJson(route('profitability.settings.people.days_off', [
            'organization' => $organization->getKey(),
            'memberId' => $memberId,
            ...$query,
        ], false));
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function postAdmin(Organization $organization, string $memberId, array $body): TestResponse
    {
        return $this->postJson(route('profitability.settings.people.days_off.store', [
            'organization' => $organization->getKey(),
            'memberId' => $memberId,
        ], false), $body);
    }

    private function deleteAdmin(Organization $organization, string $memberId, string $dayOffId): TestResponse
    {
        return $this->deleteJson(route('profitability.settings.people.days_off.destroy', [
            'organization' => $organization->getKey(),
            'memberId' => $memberId,
            'dayOff' => $dayOffId,
        ], false));
    }

    private function override(Member $member, AbsenceOverrideKind $kind, string $startsOn, string $endsOn, ?string $note = null): MemberAbsenceOverride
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

    private function workWeek(Member $member, string $effectiveFrom, int $weeklyHours): MemberWorkWeek
    {
        $week = new MemberWorkWeek;
        $week->forceFill([
            'organization_id' => $member->organization_id,
            'member_id' => $member->getKey(),
            'effective_from' => $effectiveFrom,
            'weekly_seconds' => $weeklyHours * self::HOUR,
            'chargeability_target_percent' => 75,
        ]);
        $week->save();

        return $week;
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

    /**
     * A caller who is not Owner or Admin, in a fresh organization: a project manager, an account manager,
     * a plain employee or a core Manager without any profitability assignment.
     *
     * @return object{user: User, organization: Organization, member: Member, ownerMember: Member}
     */
    private function nonFullActor(string $scope): object
    {
        $role = $scope === 'core_manager' ? Role::Manager : Role::Employee;
        $data = $this->createUserWithRole($role);

        if ($scope === 'project_manager') {
            $project = Project::factory()->forOrganization($data->organization)->billable()->create();
            $assignment = new ProjectManager(['project_id' => $project->getKey(), 'member_id' => $data->member->getKey()]);
            $assignment->organization_id = $data->organization->getKey();
            $assignment->save();
        }
        if ($scope === 'account_manager') {
            $client = Client::factory()->forOrganization($data->organization)->create();
            $assignment = new ClientAccountManager(['client_id' => $client->getKey(), 'member_id' => $data->member->getKey()]);
            $assignment->organization_id = $data->organization->getKey();
            $assignment->save();
        }

        return $data;
    }

    /**
     * The admin days-off routes (name, method) crossed with every caller who is not Owner or Admin.
     *
     * @return array<string, array{string, string, string}>
     */
    public static function nonAdminCalls(): array
    {
        $routes = [
            'index' => ['profitability.settings.people.days_off', 'GET'],
            'store' => ['profitability.settings.people.days_off.store', 'POST'],
            'destroy' => ['profitability.settings.people.days_off.destroy', 'DELETE'],
        ];
        $cases = [];
        foreach (['project_manager', 'account_manager', 'employee', 'core_manager'] as $scope) {
            foreach ($routes as $key => [$name, $method]) {
                $cases[$scope.' '.$key] = [$scope, $name, $method];
            }
        }

        return $cases;
    }

    /**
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

    public function test_employee_adds_own_days_off_and_lists_them_with_working_days(): void
    {
        // Arrange: Good Friday 2027-04-02 is a holiday of the employee's calendar
        $data = $this->createUserWithRole(Role::Employee);
        $calendar = $this->calendar($data->organization, 'Madrid');
        $this->holiday($calendar, '2027-04-02', 'Viernes Santo');
        $this->link($data->member, $calendar);
        $this->actAs($data->user);

        // Act: Monday 29 March to Sunday 4 April
        $store = $this->postMine($data->organization, ['starts_on' => '2027-03-29', 'ends_on' => '2027-04-04']);
        $list = $this->getMine($data->organization);

        // Assert: stored without the weekend at the end; four working days (the holiday is not one)
        $store->assertCreated();
        $id = (string) $store->json('data.id');
        $store->assertExactJson([
            'data' => ['id' => $id, 'starts_on' => '2027-03-29', 'ends_on' => '2027-04-02', 'working_days' => 4],
            'meta' => ['over_allocated' => []],
        ]);
        $row = MemberDayOff::query()->whereKey($id)->sole();
        $this->assertSame($data->organization->getKey(), $row->organization_id);
        $this->assertSame($data->member->getKey(), $row->member_id);
        $this->assertSame('2027-03-29', $row->starts_on->format('Y-m-d'));
        $this->assertSame('2027-04-02', $row->ends_on->format('Y-m-d'));

        $list->assertOk();
        $list->assertExactJson([
            'data' => [
                'calendar' => ['id' => $calendar->getKey(), 'name' => 'Madrid'],
                'days_off' => [
                    ['id' => $id, 'starts_on' => '2027-03-29', 'ends_on' => '2027-04-02', 'working_days' => 4, 'locked' => false],
                ],
                'admin_days_off' => [],
                'holidays' => [
                    ['date' => '2027-04-02', 'name' => 'Viernes Santo', 'works' => false],
                ],
            ],
            'meta' => ['year' => 2027, 'today' => '2027-03-10', 'current_month' => '2027-03-01'],
        ]);
    }

    public function test_range_is_normalised_to_weekdays(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $this->actAs($data->user);

        // Act: Saturday 3 April to Sunday 11 April
        $response = $this->postMine($data->organization, ['starts_on' => '2027-04-03', 'ends_on' => '2027-04-11']);

        // Assert: Monday 5 to Friday 9
        $response->assertCreated();
        $this->assertSame('2027-04-05', $response->json('data.starts_on'));
        $this->assertSame('2027-04-09', $response->json('data.ends_on'));
        $this->assertSame(5, $response->json('data.working_days'));
        $row = MemberDayOff::query()->where('member_id', '=', $data->member->getKey())->sole();
        $this->assertSame('2027-04-05', $row->starts_on->format('Y-m-d'));
        $this->assertSame('2027-04-09', $row->ends_on->format('Y-m-d'));
    }

    public function test_weekend_only_or_holiday_only_range_answers_422_no_working_days(): void
    {
        // Arrange: Good Friday 2 April is a holiday of the employee's calendar
        $data = $this->createUserWithRole(Role::Employee);
        $calendar = $this->calendar($data->organization, 'Madrid');
        $this->holiday($calendar, '2027-04-02', 'Viernes Santo');
        $this->link($data->member, $calendar);
        $this->actAs($data->user);

        // Act
        $weekend = $this->postMine($data->organization, ['starts_on' => '2027-04-10', 'ends_on' => '2027-04-11']);
        $holidayOnly = $this->postMine($data->organization, ['starts_on' => '2027-04-02', 'ends_on' => '2027-04-04']);

        // Assert
        $weekend->assertUnprocessable();
        $weekend->assertJsonValidationErrors(['starts_on' => 'These dates have no working days to mark.']);
        $holidayOnly->assertUnprocessable();
        $holidayOnly->assertJsonValidationErrors(['starts_on' => 'These dates have no working days to mark.']);
        $this->assertSame(0, MemberDayOff::query()->count());
    }

    public function test_end_before_start_answers_422_with_the_copy(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $this->actAs($data->user);

        // Act
        $reversed = $this->postMine($data->organization, ['starts_on' => '2027-04-09', 'ends_on' => '2027-04-05']);
        $missing = $this->postMine($data->organization, []);
        $malformed = $this->postMine($data->organization, ['starts_on' => '09/04/2027', 'ends_on' => '2027-13-01']);
        $outOfBounds = $this->postMine($data->organization, ['starts_on' => '1999-12-31', 'ends_on' => '2101-01-01']);

        // Assert
        $reversed->assertUnprocessable();
        $reversed->assertJsonValidationErrors(['ends_on' => 'The end date must be on or after the start date.']);
        $missing->assertUnprocessable();
        $missing->assertJsonValidationErrors(['starts_on', 'ends_on']);
        $malformed->assertUnprocessable();
        $malformed->assertJsonValidationErrors(['starts_on', 'ends_on']);
        $outOfBounds->assertUnprocessable();
        $outOfBounds->assertJsonValidationErrors(['starts_on', 'ends_on']);
        $this->assertSame(0, MemberDayOff::query()->count());
    }

    public function test_overlap_answers_422_already_marked(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $this->dayOff($data->member, '2027-04-05', '2027-04-09');
        $colleague = Member::factory()->forOrganization($data->organization)->role(Role::Employee)->create();
        $this->dayOff($colleague, '2027-04-19', '2027-04-23');
        $this->actAs($data->user);

        // Act
        $overlap = $this->postMine($data->organization, ['starts_on' => '2027-04-08', 'ends_on' => '2027-04-14']);
        $adjacent = $this->postMine($data->organization, ['starts_on' => '2027-04-12', 'ends_on' => '2027-04-16']);
        $sameAsColleague = $this->postMine($data->organization, ['starts_on' => '2027-04-19', 'ends_on' => '2027-04-23']);

        // Assert: only the person's own ranges count
        $overlap->assertUnprocessable();
        $overlap->assertJsonValidationErrors(['starts_on' => 'These days are already marked.']);
        $adjacent->assertCreated();
        $sameAsColleague->assertCreated();
        $this->assertSame(3, MemberDayOff::query()->where('member_id', '=', $data->member->getKey())->count());
    }

    public function test_range_longer_than_a_year_answers_422(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $this->actAs($data->user);

        // Act: 367 days, then exactly 366 days (2028-01-01 is a Saturday)
        $tooLong = $this->postMine($data->organization, ['starts_on' => '2027-01-01', 'ends_on' => '2028-01-02']);
        $longest = $this->postMine($data->organization, ['starts_on' => '2027-01-01', 'ends_on' => '2028-01-01']);

        // Assert
        $tooLong->assertUnprocessable();
        $tooLong->assertJsonValidationErrors(['ends_on']);
        $longest->assertCreated();
        $this->assertSame('2027-01-01', $longest->json('data.starts_on'));
        $this->assertSame('2027-12-31', $longest->json('data.ends_on'));
        $this->assertSame(1, MemberDayOff::query()->count());
    }

    public function test_employee_removes_own_days_off(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $dayOff = $this->dayOff($data->member, '2027-04-05', '2027-04-09');
        $kept = $this->dayOff($data->member, '2027-05-10', '2027-05-14');
        $this->actAs($data->user);

        // Act
        $response = $this->deleteMine($data->organization, $dayOff->getKey());

        // Assert
        $response->assertNoContent();
        $this->assertNull($dayOff->fresh());
        $this->assertNotNull($kept->fresh());
    }

    public function test_employee_cannot_remove_another_members_day_off(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $colleague = Member::factory()->forOrganization($data->organization)->role(Role::Employee)->create();
        $theirs = $this->dayOff($colleague, '2027-04-05', '2027-04-09');
        $other = $this->createUserWithRole(Role::Owner);
        $foreign = $this->dayOff($other->member, '2027-04-05', '2027-04-09');
        $this->actAs($data->user);

        // Act
        $colleagues = $this->deleteMine($data->organization, $theirs->getKey());
        $foreigners = $this->deleteMine($data->organization, $foreign->getKey());
        $unknown = $this->deleteMine($data->organization, '00000000-0000-4000-8000-000000000000');

        // Assert
        $colleagues->assertNotFound();
        $foreigners->assertNotFound();
        $unknown->assertNotFound();
        $this->assertNotNull($theirs->fresh());
        $this->assertNotNull($foreign->fresh());
    }

    public function test_admin_manages_anyones_days_off(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Admin);
        $employee = Member::factory()->forOrganization($data->organization)->role(Role::Employee)->create();
        $colleague = Member::factory()->forOrganization($data->organization)->role(Role::Employee)->create();
        $colleagues = $this->dayOff($colleague, '2027-06-07', '2027-06-11');
        $this->actAs($data->user);

        // Act
        $store = $this->postAdmin($data->organization, $employee->getKey(), ['starts_on' => '2027-04-05', 'ends_on' => '2027-04-09']);
        $id = (string) $store->json('data.id');
        $list = $this->getAdmin($data->organization, $employee->getKey());
        $wrongMember = $this->deleteAdmin($data->organization, $employee->getKey(), $colleagues->getKey());
        $destroy = $this->deleteAdmin($data->organization, $employee->getKey(), $id);

        // Assert
        $store->assertCreated();
        $store->assertExactJson([
            'data' => ['id' => $id, 'starts_on' => '2027-04-05', 'ends_on' => '2027-04-09', 'working_days' => 5],
            'meta' => ['over_allocated' => []],
        ]);
        $list->assertOk();
        $this->assertSame([
            ['id' => $id, 'starts_on' => '2027-04-05', 'ends_on' => '2027-04-09', 'working_days' => 5],
        ], $list->json('data.days_off'));
        $wrongMember->assertNotFound();
        $destroy->assertNoContent();
        $this->assertSame(0, MemberDayOff::query()->where('member_id', '=', $employee->getKey())->count());
        $this->assertNotNull($colleagues->fresh());
    }

    public function test_admin_payload_has_no_admin_days_off_list(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Owner);
        $employee = Member::factory()->forOrganization($data->organization)->role(Role::Employee)->create();
        $this->override($employee, AbsenceOverrideKind::DayOff, '2027-05-10', '2027-05-14', 'Abroad');
        $this->actAs($data->user);

        // Act
        $response = $this->getAdmin($data->organization, $employee->getKey());

        // Assert: the Admin sees extra days off in the overrides list, not duplicated here
        $response->assertOk();
        $this->assertSame(['calendar', 'days_off', 'holidays'], array_keys((array) $response->json('data')));
        $this->assertSame(['year' => 2027, 'today' => '2027-03-10', 'current_month' => '2027-03-01'], $response->json('meta'));
    }

    public function test_self_payload_lists_admin_extra_days_off_without_notes(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $this->override($data->member, AbsenceOverrideKind::DayOff, '2027-05-10', '2027-05-14', 'Abroad in Mexico');
        $this->override($data->member, AbsenceOverrideKind::Works, '2027-01-06', '2027-01-06', 'Covering the release');
        $this->actAs($data->user);

        // Act
        $response = $this->getMine($data->organization);

        // Assert: only the extra days off, without id or note
        $response->assertOk();
        $this->assertSame([
            ['starts_on' => '2027-05-10', 'ends_on' => '2027-05-14', 'working_days' => 5],
        ], $response->json('data.admin_days_off'));
        $this->assertSame([], $response->json('data.days_off'));
        $this->assertStringNotContainsString('Abroad in Mexico', (string) $response->getContent());
        $this->assertStringNotContainsString('Covering the release', (string) $response->getContent());
    }

    public function test_store_reports_over_allocated_months(): void
    {
        // Arrange: 40 h a week. February 2027 has 20 weekdays (160 h), March 23 (184 h), April 22 (176 h),
        // May 21 (168 h). Today is 10 March, so February is history.
        $data = $this->createUserWithRole(Role::Employee);
        $this->workWeek($data->member, '2027-01-01', 40);
        $project = Project::factory()->forOrganization($data->organization)->create();
        $february = $this->allocate($project, $data->member, '2027-02-01', 150);
        $march = $this->allocate($project, $data->member, '2027-03-01', 180);
        $april = $this->allocate($project, $data->member, '2027-04-01', 170);
        $may = $this->allocate($project, $data->member, '2027-05-01', 100);
        $this->actAs($data->user);

        // Act: a week in February and March, then a week in April and May
        $first = $this->postMine($data->organization, ['starts_on' => '2027-02-22', 'ends_on' => '2027-03-05']);
        $second = $this->postMine($data->organization, ['starts_on' => '2027-04-26', 'ends_on' => '2027-05-07']);

        // Assert: March (144 h left) and April (136 h left) are over; February is not reported, May fits
        $first->assertCreated();
        $this->assertSame(10, $first->json('data.working_days'));
        $this->assertSame([
            ['month' => '2027-03-01', 'assigned_seconds' => 180 * self::HOUR, 'available_seconds' => 144 * self::HOUR],
        ], $first->json('meta.over_allocated'));
        $second->assertCreated();
        $this->assertSame([
            ['month' => '2027-04-01', 'assigned_seconds' => 170 * self::HOUR, 'available_seconds' => 136 * self::HOUR],
        ], $second->json('meta.over_allocated'));
        $this->assertSame(150 * self::HOUR, $february->fresh()?->planned_seconds);
        $this->assertSame(180 * self::HOUR, $march->fresh()?->planned_seconds);
        $this->assertSame(170 * self::HOUR, $april->fresh()?->planned_seconds);
        $this->assertSame(100 * self::HOUR, $may->fresh()?->planned_seconds);
        $this->assertSame(4, ProjectAllocation::query()->count());
    }

    public function test_year_parameter_filters_ranges(): void
    {
        // Arrange: a range across the new year, with holidays on both sides of it
        $data = $this->createUserWithRole(Role::Employee);
        $calendar = $this->calendar($data->organization, 'Madrid');
        $this->holiday($calendar, '2026-12-31', 'Nochevieja');
        $this->holiday($calendar, '2027-01-01', 'Año Nuevo');
        $this->holiday($calendar, '2027-01-06', 'Reyes');
        $this->holiday($calendar, '2028-01-06', 'Reyes');
        $this->link($data->member, $calendar);
        $june2026 = $this->dayOff($data->member, '2026-06-01', '2026-06-05');
        $newYear = $this->dayOff($data->member, '2026-12-28', '2027-01-05');
        $june2027 = $this->dayOff($data->member, '2027-06-07', '2027-06-11');
        $january2028 = $this->dayOff($data->member, '2028-01-10', '2028-01-14');
        $this->actAs($data->user);

        // Act
        $current = $this->getMine($data->organization);
        $previous = $this->getMine($data->organization, ['year' => '2026']);
        $next = $this->getMine($data->organization, ['year' => '2028']);
        $tooOld = $this->getMine($data->organization, ['year' => '1999']);
        $garbage = $this->getMine($data->organization, ['year' => 'abc']);

        // Assert: seven weekdays across the new year, two of them holidays
        $current->assertOk();
        $this->assertSame([
            ['id' => $newYear->getKey(), 'starts_on' => '2026-12-28', 'ends_on' => '2027-01-05', 'working_days' => 5, 'locked' => false],
            ['id' => $june2027->getKey(), 'starts_on' => '2027-06-07', 'ends_on' => '2027-06-11', 'working_days' => 5, 'locked' => false],
        ], $current->json('data.days_off'));
        $this->assertSame(['2027-01-01', '2027-01-06'], array_column((array) $current->json('data.holidays'), 'date'));
        $this->assertSame(2027, $current->json('meta.year'));

        $this->assertSame([$june2026->getKey(), $newYear->getKey()], array_column((array) $previous->json('data.days_off'), 'id'));
        $this->assertSame(['2026-12-31'], array_column((array) $previous->json('data.holidays'), 'date'));
        $this->assertSame(2026, $previous->json('meta.year'));

        $this->assertSame([$january2028->getKey()], array_column((array) $next->json('data.days_off'), 'id'));
        $this->assertSame(['2028-01-06'], array_column((array) $next->json('data.holidays'), 'date'));

        $this->assertSame(2027, $tooOld->json('meta.year'));
        $this->assertSame(2027, $garbage->json('meta.year'));
    }

    public function test_placeholder_and_users_of_another_organization_get_404_on_self_routes(): void
    {
        // Arrange
        $placeholder = $this->createUserWithRole(Role::Placeholder);
        $placeholderDayOff = $this->dayOff($placeholder->member, '2027-04-05', '2027-04-09');
        $employee = Member::factory()->forOrganization($placeholder->organization)->role(Role::Employee)->create();
        $employeeDayOff = $this->dayOff($employee, '2027-04-05', '2027-04-09');
        $outsider = $this->createUserWithRole(Role::Owner);
        $body = ['starts_on' => '2027-05-10', 'ends_on' => '2027-05-14'];

        foreach ([$placeholder->user, $outsider->user] as $user) {
            $this->actAs($user);

            // Act
            $responses = [
                $this->getMine($placeholder->organization),
                $this->postMine($placeholder->organization, $body),
                $this->deleteMine($placeholder->organization, $placeholderDayOff->getKey()),
                $this->deleteMine($placeholder->organization, $employeeDayOff->getKey()),
            ];

            // Assert
            foreach ($responses as $response) {
                $response->assertNotFound();
            }
        }
        $this->assertSame(2, MemberDayOff::query()->count());
        $this->assertNotNull($placeholderDayOff->fresh());
        $this->assertNotNull($employeeDayOff->fresh());
    }

    #[DataProvider('nonAdminCalls')]
    public function test_non_admin_scopes_get_404_on_admin_routes(string $scope, string $name, string $method): void
    {
        // Arrange
        $data = $this->nonFullActor($scope);
        $employee = Member::factory()->forOrganization($data->organization)->role(Role::Employee)->create();
        $dayOff = $this->dayOff($employee, '2027-04-05', '2027-04-09');
        $this->actAs($data->user);
        $parameters = ['organization' => $data->organization->getKey(), 'memberId' => $employee->getKey()];
        if ($method === 'DELETE') {
            $parameters['dayOff'] = $dayOff->getKey();
        }
        $body = $method === 'POST' ? ['starts_on' => '2027-05-10', 'ends_on' => '2027-05-14'] : [];

        // Act
        $response = $this->json($method, route($name, $parameters, false), $body);

        // Assert
        $response->assertNotFound();
        $this->assertSame(1, MemberDayOff::query()->count());
        $this->assertNotNull($dayOff->fresh());
    }

    public function test_outsider_with_an_invalid_body_gets_404_not_422(): void
    {
        // Arrange: the same body is a 422 for an Admin and for the employee on their own route
        $invalid = ['starts_on' => 'not-a-date'];
        $admin = $this->createUserWithRole(Role::Admin);
        $target = Member::factory()->forOrganization($admin->organization)->role(Role::Employee)->create();
        $this->actAs($admin->user);
        $this->postAdmin($admin->organization, $target->getKey(), $invalid)->assertUnprocessable();

        $employee = $this->createUserWithRole(Role::Employee);
        $colleague = Member::factory()->forOrganization($employee->organization)->role(Role::Employee)->create();
        $this->actAs($employee->user);
        $this->postMine($employee->organization, $invalid)->assertUnprocessable();

        // Act
        $employeeOnAdmin = $this->postAdmin($employee->organization, $colleague->getKey(), $invalid);
        $outsider = $this->createUserWithRole(Role::Owner);
        $this->actAs($outsider->user);
        $outsiderOnSelf = $this->postMine($employee->organization, $invalid);
        $outsiderOnAdmin = $this->postAdmin($employee->organization, $colleague->getKey(), $invalid);
        $placeholder = $this->createUserWithRole(Role::Placeholder);
        $this->actAs($placeholder->user);
        $placeholderOnSelf = $this->postMine($placeholder->organization, $invalid);

        // Assert: no 422 oracle
        foreach ([$employeeOnAdmin, $outsiderOnSelf, $outsiderOnAdmin, $placeholderOnSelf] as $response) {
            $response->assertNotFound();
            $this->assertArrayNotHasKey('errors', (array) $response->json());
        }
        $this->assertSame(0, MemberDayOff::query()->count());
    }

    public function test_payload_has_no_money_key(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Owner);
        $this->workWeek($data->member, '2027-01-01', 40);
        $project = Project::factory()->forOrganization($data->organization)->create();
        $this->allocate($project, $data->member, '2027-04-01', 176);
        $calendar = $this->calendar($data->organization, 'Madrid');
        $this->holiday($calendar, '2027-04-02', 'Viernes Santo');
        $this->link($data->member, $calendar);
        $this->override($data->member, AbsenceOverrideKind::DayOff, '2027-05-10', '2027-05-14', 'Abroad');
        $this->actAs($data->user);

        // Act
        $store = $this->postMine($data->organization, ['starts_on' => '2027-04-05', 'ends_on' => '2027-04-09']);
        $mine = $this->getMine($data->organization);
        $admin = $this->getAdmin($data->organization, $data->member->getKey());

        // Assert
        $store->assertCreated();
        $this->assertCount(1, (array) $store->json('meta.over_allocated'));
        foreach ([$store, $mine, $admin] as $response) {
            $this->assertNoKeyMatches((array) $response->json(), self::MONEY_KEY);
        }
    }

    /**
     * January 2027 closed by the person, in project review and final, for the roles the lock applies to.
     *
     * @return array<string, array{Role, string, bool}>
     */
    public static function closedJanuary(): array
    {
        $cases = [];
        foreach (['employee' => Role::Employee, 'core manager' => Role::Manager] as $name => $role) {
            $cases[$name.', closed by them'] = [$role, '2027-02-03 10:00:00', true];
            $cases[$name.', in review'] = [$role, '2027-02-15 10:00:00', false];
            $cases[$name.', final'] = [$role, '2027-03-10 10:00:00', false];
        }

        return $cases;
    }

    #[DataProvider('closedJanuary')]
    public function test_own_days_off_in_a_closed_month_can_not_change(Role $role, string $now, bool $closedByPerson): void
    {
        // Arrange
        Carbon::setTestNow($now);
        $data = $this->createUserWithRole($role);
        $this->closingSettings($data->organization);
        if ($closedByPerson) {
            $this->closeMonth($data->member, '2027-01-01');
        }
        $existing = $this->dayOff($data->member, '2027-01-11', '2027-01-12');
        $this->actAs($data->user);

        // Act
        $store = $this->postMine($data->organization, ['starts_on' => '2027-01-18', 'ends_on' => '2027-01-19']);
        $destroy = $this->deleteMine($data->organization, $existing->getKey());

        // Assert
        $store->assertUnprocessable()->assertJsonPath('errors.starts_on', [self::JANUARY_CLOSED]);
        $destroy->assertUnprocessable()->assertJsonPath('errors.starts_on', [self::JANUARY_CLOSED]);
        $this->assertSame([$existing->getKey()], MemberDayOff::query()->pluck('id')->all());
    }

    public function test_a_range_is_judged_by_the_months_it_is_stored_in(): void
    {
        // Arrange: 15 February, so January is in review and February is open
        Carbon::setTestNow('2027-02-15 10:00:00');
        $data = $this->createUserWithRole(Role::Employee);
        $this->closingSettings($data->organization);
        $this->actAs($data->user);

        // Act: Friday 29 January to Tuesday 2 February, then Saturday 30 January to Tuesday 2 February
        $spanning = $this->postMine($data->organization, ['starts_on' => '2027-01-29', 'ends_on' => '2027-02-02']);
        $fromWeekend = $this->postMine($data->organization, ['starts_on' => '2027-01-30', 'ends_on' => '2027-02-02']);

        // Assert
        $spanning->assertUnprocessable()->assertJsonPath('errors.starts_on', [self::JANUARY_CLOSED]);
        $fromWeekend->assertCreated()->assertJsonPath('data.starts_on', '2027-02-01');
        $this->assertSame(1, MemberDayOff::query()->count());
    }

    public function test_a_stored_range_that_reaches_into_a_closed_month_can_not_be_removed(): void
    {
        // Arrange: January is in review, February open
        Carbon::setTestNow('2027-02-15 10:00:00');
        $data = $this->createUserWithRole(Role::Employee);
        $this->closingSettings($data->organization);
        $spanning = $this->dayOff($data->member, '2027-01-29', '2027-02-02');
        $this->actAs($data->user);

        // Act
        $response = $this->deleteMine($data->organization, $spanning->getKey());

        // Assert
        $response->assertUnprocessable()->assertJsonPath('errors.starts_on', [self::JANUARY_CLOSED]);
        $this->assertNotNull($spanning->fresh());
    }

    public function test_open_months_and_organizations_without_closing_settings_work_as_before(): void
    {
        // Arrange: March is open with closing settings; the other organization has none
        $data = $this->createUserWithRole(Role::Employee);
        $this->closingSettings($data->organization);
        $unlocked = $this->createUserWithRole(Role::Employee);

        // Act
        $this->actAs($data->user);
        $open = $this->postMine($data->organization, ['starts_on' => '2027-03-22', 'ends_on' => '2027-03-23']);
        $openRemoved = $this->deleteMine($data->organization, (string) $open->json('data.id'));
        $this->actAs($unlocked->user);
        $past = $this->postMine($unlocked->organization, ['starts_on' => '2027-01-18', 'ends_on' => '2027-01-19']);
        $pastRemoved = $this->deleteMine($unlocked->organization, (string) $past->json('data.id'));

        // Assert
        $open->assertCreated();
        $openRemoved->assertNoContent();
        $past->assertCreated();
        $pastRemoved->assertNoContent();
        $this->assertSame(0, MemberDayOff::query()->count());
    }

    /**
     * @return array<string, array{Role}>
     */
    public static function exemptRoles(): array
    {
        return ['owner' => [Role::Owner], 'admin' => [Role::Admin]];
    }

    #[DataProvider('exemptRoles')]
    public function test_owner_and_admin_change_days_off_in_closed_months(Role $role): void
    {
        // Arrange: January is final; the employee had closed it too
        $data = $this->createUserWithRole($role);
        $this->closingSettings($data->organization);
        $employee = Member::factory()->forOrganization($data->organization)->role(Role::Employee)->create();
        $this->closeMonth($employee, '2027-01-01');
        $this->actAs($data->user);
        $body = ['starts_on' => '2027-01-18', 'ends_on' => '2027-01-19'];

        // Act: their own, then the employee's through the settings routes
        $own = $this->postMine($data->organization, $body);
        $ownList = $this->getMine($data->organization);
        $ownRemoved = $this->deleteMine($data->organization, (string) $own->json('data.id'));
        $theirs = $this->postAdmin($data->organization, $employee->getKey(), $body);
        $theirList = $this->getAdmin($data->organization, $employee->getKey());
        $theirsRemoved = $this->deleteAdmin($data->organization, $employee->getKey(), (string) $theirs->json('data.id'));

        // Assert
        $own->assertCreated();
        $ownList->assertOk()->assertJsonPath('data.days_off.0.locked', false);
        $ownRemoved->assertNoContent();
        $theirs->assertCreated();
        $theirList->assertOk();
        $this->assertSame(['id', 'starts_on', 'ends_on', 'working_days'], array_keys((array) $theirList->json('data.days_off.0')));
        $theirsRemoved->assertNoContent();
        $this->assertSame(0, MemberDayOff::query()->count());
    }

    public function test_own_rows_say_whether_they_are_locked(): void
    {
        // Arrange: 3 March. January is final, February closed by the employee, March open. A colleague's
        // closure of March is not the caller's
        Carbon::setTestNow('2027-03-03 10:00:00');
        $data = $this->createUserWithRole(Role::Employee);
        $this->closingSettings($data->organization);
        $this->closeMonth($data->member, '2027-02-01');
        $colleague = Member::factory()->forOrganization($data->organization)->role(Role::Employee)->create();
        $this->closeMonth($colleague, '2027-03-01');
        $this->dayOff($data->member, '2027-01-11', '2027-01-12');
        $this->dayOff($data->member, '2027-02-08', '2027-02-09');
        $this->dayOff($data->member, '2027-02-26', '2027-03-01');
        $this->dayOff($data->member, '2027-03-15', '2027-03-16');
        $this->actAs($data->user);

        // Act
        $response = $this->getMine($data->organization);

        // Assert: a range that only reaches into a closed month is locked too
        $response->assertOk();
        $this->assertSame([true, true, true, false], array_column((array) $response->json('data.days_off'), 'locked'));
    }
}
