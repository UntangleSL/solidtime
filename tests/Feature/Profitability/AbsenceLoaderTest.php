<?php

declare(strict_types=1);

namespace Tests\Feature\Profitability;

use App\Enums\Role;
use App\Models\Member;
use App\Models\Organization;
use App\Profitability\Absence\AbsenceLoader;
use App\Profitability\Models\CalendarHoliday;
use App\Profitability\Models\HolidayCalendar;
use App\Profitability\Models\MemberDayOff;
use App\Profitability\Models\MemberHolidayCalendar;
use App\Profitability\ProfitabilityServiceProvider;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Tests\TestCaseWithDatabase;

#[CoversClass(AbsenceLoader::class)]
#[UsesClass(HolidayCalendar::class)]
#[UsesClass(CalendarHoliday::class)]
#[UsesClass(MemberHolidayCalendar::class)]
#[UsesClass(MemberDayOff::class)]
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
}
