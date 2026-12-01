<?php

declare(strict_types=1);

namespace Tests\Feature\Profitability;

use App\Enums\Role;
use App\Models\Member;
use App\Models\Organization;
use App\Models\User;
use App\Profitability\Access\AccessScope;
use App\Profitability\Access\ProfitabilityAccess;
use App\Profitability\Http\Controllers\HolidayCalendarsController;
use App\Profitability\Http\Requests\CalendarRequest;
use App\Profitability\Http\Requests\HolidayRequest;
use App\Profitability\Http\Requests\PersonCalendarRequest;
use App\Profitability\Models\CalendarHoliday;
use App\Profitability\Models\HolidayCalendar;
use App\Profitability\Models\MemberHolidayCalendar;
use App\Profitability\ProfitabilityServiceProvider;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Tests\TestCaseWithDatabase;

#[CoversClass(HolidayCalendarsController::class)]
#[CoversClass(CalendarRequest::class)]
#[CoversClass(HolidayRequest::class)]
#[CoversClass(PersonCalendarRequest::class)]
#[UsesClass(HolidayCalendar::class)]
#[UsesClass(CalendarHoliday::class)]
#[UsesClass(MemberHolidayCalendar::class)]
#[UsesClass(ProfitabilityAccess::class)]
#[UsesClass(AccessScope::class)]
#[UsesClass(ProfitabilityServiceProvider::class)]
class HolidayCalendarsTest extends TestCaseWithDatabase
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

    private function getCalendars(Organization $organization): TestResponse
    {
        return $this->getJson(route('profitability.settings.calendars', [
            'organization' => $organization->getKey(),
        ], false));
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function postCalendar(Organization $organization, array $body): TestResponse
    {
        return $this->postJson(route('profitability.settings.calendars.store', [
            'organization' => $organization->getKey(),
        ], false), $body);
    }

    private function getCalendar(Organization $organization, string $calendarId): TestResponse
    {
        return $this->getJson(route('profitability.settings.calendars.show', [
            'organization' => $organization->getKey(),
            'calendar' => $calendarId,
        ], false));
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function putCalendar(Organization $organization, string $calendarId, array $body): TestResponse
    {
        return $this->putJson(route('profitability.settings.calendars.update', [
            'organization' => $organization->getKey(),
            'calendar' => $calendarId,
        ], false), $body);
    }

    private function deleteCalendar(Organization $organization, string $calendarId): TestResponse
    {
        return $this->deleteJson(route('profitability.settings.calendars.destroy', [
            'organization' => $organization->getKey(),
            'calendar' => $calendarId,
        ], false));
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function postHoliday(Organization $organization, string $calendarId, array $body): TestResponse
    {
        return $this->postJson(route('profitability.settings.calendars.holidays.store', [
            'organization' => $organization->getKey(),
            'calendar' => $calendarId,
        ], false), $body);
    }

    private function deleteHoliday(Organization $organization, string $calendarId, string $holidayId): TestResponse
    {
        return $this->deleteJson(route('profitability.settings.calendars.holidays.destroy', [
            'organization' => $organization->getKey(),
            'calendar' => $calendarId,
            'holiday' => $holidayId,
        ], false));
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function putPersonCalendar(Organization $organization, string $memberId, array $body): TestResponse
    {
        return $this->putJson(route('profitability.settings.people.calendar', [
            'organization' => $organization->getKey(),
            'memberId' => $memberId,
        ], false), $body);
    }

    private function calendar(Organization $organization, string $name): HolidayCalendar
    {
        $calendar = new HolidayCalendar(['name' => $name]);
        $calendar->organization_id = $organization->getKey();
        $calendar->save();

        return $calendar;
    }

    private function holiday(HolidayCalendar $calendar, string $date, string $name): CalendarHoliday
    {
        $holiday = new CalendarHoliday(['calendar_id' => $calendar->getKey(), 'date' => $date, 'name' => $name]);
        $holiday->organization_id = $calendar->organization_id;
        $holiday->save();

        return $holiday;
    }

    private function link(Member $member, HolidayCalendar $calendar): MemberHolidayCalendar
    {
        $link = new MemberHolidayCalendar(['member_id' => $member->getKey(), 'calendar_id' => $calendar->getKey()]);
        $link->organization_id = $member->organization_id;
        $link->save();

        return $link;
    }

    public function test_admin_creates_a_calendar_adds_a_holiday_and_assigns_it_to_a_person(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Admin);
        $employee = Member::factory()->forOrganization($data->organization)->role(Role::Employee)->create();
        $this->actAs($data->user);

        // Act
        $store = $this->postCalendar($data->organization, ['name' => 'Madrid']);
        $calendarId = (string) $store->json('data.id');
        $holiday = $this->postHoliday($data->organization, $calendarId, [
            'date' => '2027-05-01',
            'name' => 'Fiesta del Trabajo',
        ]);
        $assign = $this->putPersonCalendar($data->organization, $employee->getKey(), ['calendar_id' => $calendarId]);
        $list = $this->getCalendars($data->organization);

        // Assert
        $store->assertCreated();
        $store->assertExactJson(['data' => [
            'id' => $calendarId,
            'name' => 'Madrid',
            'holidays_count' => 0,
            'people_count' => 0,
        ]]);
        $calendar = HolidayCalendar::query()->whereKey($calendarId)->sole();
        $this->assertSame($data->organization->getKey(), $calendar->organization_id);

        $holiday->assertCreated();
        $holiday->assertJsonPath('data.date', '2027-05-01');
        $holiday->assertJsonPath('data.name', 'Fiesta del Trabajo');
        $row = CalendarHoliday::query()->where('calendar_id', '=', $calendarId)->sole();
        $this->assertSame($data->organization->getKey(), $row->organization_id);
        $holiday->assertJsonPath('data.id', $row->getKey());

        $assign->assertOk();
        $assign->assertExactJson(['data' => ['member_id' => $employee->getKey(), 'calendar_id' => $calendarId]]);
        $link = MemberHolidayCalendar::query()->where('member_id', '=', $employee->getKey())->sole();
        $this->assertSame($calendarId, $link->calendar_id);
        $this->assertSame($data->organization->getKey(), $link->organization_id);

        $list->assertOk();
        $list->assertExactJson([
            'data' => [[
                'id' => $calendarId,
                'name' => 'Madrid',
                'holidays_count' => 1,
                'people_count' => 1,
            ]],
            'meta' => ['member_calendars' => [
                ['member_id' => $employee->getKey(), 'calendar_id' => $calendarId],
            ]],
        ]);
    }
}
