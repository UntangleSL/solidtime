<?php

declare(strict_types=1);

namespace Tests\Feature\Profitability;

use App\Enums\Role;
use App\Models\Member;
use App\Models\Organization;
use App\Models\User;
use App\Profitability\Absence\AbsenceResolver;
use App\Profitability\Access\AccessScope;
use App\Profitability\Access\ProfitabilityAccess;
use App\Profitability\Http\Controllers\DaysOffController;
use App\Profitability\Http\Requests\DayOffRequest;
use App\Profitability\Models\CalendarHoliday;
use App\Profitability\Models\HolidayCalendar;
use App\Profitability\Models\MemberDayOff;
use App\Profitability\Models\MemberHolidayCalendar;
use App\Profitability\ProfitabilityServiceProvider;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Tests\TestCaseWithDatabase;

#[CoversClass(DaysOffController::class)]
#[CoversClass(DayOffRequest::class)]
#[UsesClass(AbsenceResolver::class)]
#[UsesClass(MemberDayOff::class)]
#[UsesClass(HolidayCalendar::class)]
#[UsesClass(CalendarHoliday::class)]
#[UsesClass(MemberHolidayCalendar::class)]
#[UsesClass(ProfitabilityAccess::class)]
#[UsesClass(AccessScope::class)]
#[UsesClass(ProfitabilityServiceProvider::class)]
class DaysOffTest extends TestCaseWithDatabase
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
                    ['id' => $id, 'starts_on' => '2027-03-29', 'ends_on' => '2027-04-02', 'working_days' => 4],
                ],
                'admin_days_off' => [],
                'holidays' => [
                    ['date' => '2027-04-02', 'name' => 'Viernes Santo', 'works' => false],
                ],
            ],
            'meta' => ['year' => 2027, 'today' => '2027-03-10', 'current_month' => '2027-03-01'],
        ]);
    }
}
