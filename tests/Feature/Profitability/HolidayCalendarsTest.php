<?php

declare(strict_types=1);

namespace Tests\Feature\Profitability;

use App\Enums\Role;
use App\Models\Client;
use App\Models\Member;
use App\Models\Organization;
use App\Models\Project;
use App\Models\User;
use App\Profitability\Access\AccessScope;
use App\Profitability\Access\ProfitabilityAccess;
use App\Profitability\Http\Controllers\HolidayCalendarsController;
use App\Profitability\Http\Requests\CalendarRequest;
use App\Profitability\Http\Requests\HolidayRequest;
use App\Profitability\Http\Requests\PersonCalendarRequest;
use App\Profitability\Models\CalendarHoliday;
use App\Profitability\Models\ClientAccountManager;
use App\Profitability\Models\HolidayCalendar;
use App\Profitability\Models\MemberHolidayCalendar;
use App\Profitability\Models\ProjectManager;
use App\Profitability\ProfitabilityServiceProvider;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use Tests\TestCaseWithDatabase;

#[CoversClass(HolidayCalendarsController::class)]
#[CoversClass(CalendarRequest::class)]
#[CoversClass(HolidayRequest::class)]
#[CoversClass(PersonCalendarRequest::class)]
#[UsesClass(HolidayCalendar::class)]
#[UsesClass(CalendarHoliday::class)]
#[UsesClass(MemberHolidayCalendar::class)]
#[UsesClass(ProjectManager::class)]
#[UsesClass(ClientAccountManager::class)]
#[UsesClass(ProfitabilityAccess::class)]
#[UsesClass(AccessScope::class)]
#[UsesClass(ProfitabilityServiceProvider::class)]
class HolidayCalendarsTest extends TestCaseWithDatabase
{
    /**
     * The callers who are not Owner or Admin: profitability assignments (project manager, account
     * manager), plain employee, core Manager and placeholder member.
     */
    private const array NON_FULL_SCOPES = ['project_manager', 'account_manager', 'employee', 'core_manager', 'placeholder'];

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

    /**
     * The eight calendar routes: route name and HTTP method.
     *
     * @return array<string, array{string, string}>
     */
    public static function calendarRoutes(): array
    {
        return [
            'index' => ['profitability.settings.calendars', 'GET'],
            'store' => ['profitability.settings.calendars.store', 'POST'],
            'show' => ['profitability.settings.calendars.show', 'GET'],
            'update' => ['profitability.settings.calendars.update', 'PUT'],
            'destroy' => ['profitability.settings.calendars.destroy', 'DELETE'],
            'holidays.store' => ['profitability.settings.calendars.holidays.store', 'POST'],
            'holidays.destroy' => ['profitability.settings.calendars.holidays.destroy', 'DELETE'],
            'people.calendar' => ['profitability.settings.people.calendar', 'PUT'],
        ];
    }

    /**
     * A caller of the given non-full scope, in a fresh organization.
     *
     * @return object{user: User, organization: Organization, member: Member, ownerMember: Member}
     */
    private function nonFullActor(string $scope): object
    {
        $role = match ($scope) {
            'core_manager' => Role::Manager,
            'placeholder' => Role::Placeholder,
            default => Role::Employee,
        };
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
     * Calls one calendar route with exactly the route parameters it takes.
     *
     * @param  array<string, mixed>  $body
     */
    private function callRoute(
        string $name,
        string $method,
        Organization $organization,
        string $calendarId,
        string $holidayId,
        string $memberId,
        array $body,
    ): TestResponse {
        $parameters = ['organization' => $organization->getKey()];
        if (in_array($name, [
            'profitability.settings.calendars.show',
            'profitability.settings.calendars.update',
            'profitability.settings.calendars.destroy',
            'profitability.settings.calendars.holidays.store',
            'profitability.settings.calendars.holidays.destroy',
        ], true)) {
            $parameters['calendar'] = $calendarId;
        }
        if ($name === 'profitability.settings.calendars.holidays.destroy') {
            $parameters['holiday'] = $holidayId;
        }
        if ($name === 'profitability.settings.people.calendar') {
            $parameters['memberId'] = $memberId;
        }

        return $this->json($method, route($name, $parameters, false), $body);
    }

    /**
     * A body that would succeed for an Owner or Admin.
     *
     * @return array<string, mixed>
     */
    private function validBody(string $name, string $calendarId): array
    {
        return match ($name) {
            'profitability.settings.calendars.store' => ['name' => 'Valencia'],
            'profitability.settings.calendars.update' => ['name' => 'Madrid 2027'],
            'profitability.settings.calendars.holidays.store' => ['date' => '2027-03-19', 'name' => 'San José'],
            'profitability.settings.people.calendar' => ['calendar_id' => $calendarId],
            default => [],
        };
    }

    /**
     * A body that fails validation (a 422 for an Owner or Admin).
     *
     * @return array<string, mixed>
     */
    private function invalidBody(string $name): array
    {
        return match ($name) {
            'profitability.settings.calendars.store', 'profitability.settings.calendars.update' => ['name' => ''],
            'profitability.settings.calendars.holidays.store' => ['date' => 'not-a-date', 'name' => ''],
            'profitability.settings.people.calendar' => ['calendar_id' => 'not-a-uuid'],
            default => [],
        };
    }

    /**
     * Nothing a refused call could have changed has changed.
     */
    private function assertUntouched(Organization $organization, HolidayCalendar $calendar, CalendarHoliday $holiday, Member $linked): void
    {
        $this->assertSame(1, HolidayCalendar::query()->where('organization_id', '=', $organization->getKey())->count());
        $this->assertSame('Madrid', $calendar->fresh()?->name);
        $this->assertSame(1, CalendarHoliday::query()->where('organization_id', '=', $organization->getKey())->count());
        $this->assertNotNull($holiday->fresh());
        $this->assertSame(1, MemberHolidayCalendar::query()->where('organization_id', '=', $organization->getKey())->count());
        $this->assertSame($calendar->getKey(), MemberHolidayCalendar::query()->where('member_id', '=', $linked->getKey())->sole()->calendar_id);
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

    public function test_duplicate_calendar_name_answers_422_with_the_copy(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Owner);
        $madrid = $this->calendar($data->organization, 'Madrid');
        $barcelona = $this->calendar($data->organization, 'Barcelona');
        $this->actAs($data->user);

        // Act
        $store = $this->postCalendar($data->organization, ['name' => 'Madrid']);
        $storeTrimmed = $this->postCalendar($data->organization, ['name' => '  Madrid  ']);
        $rename = $this->putCalendar($data->organization, $barcelona->getKey(), ['name' => 'Madrid']);

        // Assert
        foreach ([$store, $storeTrimmed, $rename] as $response) {
            $response->assertUnprocessable();
            $response->assertJsonValidationErrors(['name' => 'There is already a calendar with this name.']);
        }
        $this->assertSame(2, HolidayCalendar::query()->where('organization_id', '=', $data->organization->getKey())->count());
        $this->assertSame('Barcelona', $barcelona->fresh()?->name);
        $this->assertSame('Madrid', $madrid->fresh()?->name);
    }

    public function test_same_name_in_another_organization_is_allowed(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Admin);
        $other = $this->createUserWithRole(Role::Owner);
        $this->calendar($other->organization, 'Madrid');
        $this->actAs($data->user);

        // Act
        $response = $this->postCalendar($data->organization, ['name' => 'Madrid']);

        // Assert
        $response->assertCreated();
        $response->assertJsonPath('data.name', 'Madrid');
        $this->assertSame(1, HolidayCalendar::query()->where('organization_id', '=', $data->organization->getKey())->count());
        $this->assertSame(1, HolidayCalendar::query()->where('organization_id', '=', $other->organization->getKey())->count());
    }

    public function test_rename_keeps_holidays_and_people(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Admin);
        $calendar = $this->calendar($data->organization, 'Madrid');
        $holiday = $this->holiday($calendar, '2027-01-06', 'Reyes');
        $this->link($data->ownerMember, $calendar);
        $this->actAs($data->user);

        // Act
        $rename = $this->putCalendar($data->organization, $calendar->getKey(), ['name' => 'Madrid 2027']);
        $sameName = $this->putCalendar($data->organization, $calendar->getKey(), ['name' => 'Madrid 2027']);

        // Assert
        $rename->assertOk();
        $rename->assertExactJson(['data' => [
            'id' => $calendar->getKey(),
            'name' => 'Madrid 2027',
            'people_count' => 1,
            'holidays' => [
                ['id' => $holiday->getKey(), 'date' => '2027-01-06', 'name' => 'Reyes', 'is_weekend' => false],
            ],
        ]]);
        $sameName->assertOk();
        $this->assertSame('Madrid 2027', $calendar->fresh()?->name);
        $this->assertNotNull($holiday->fresh());
        $this->assertSame($calendar->getKey(), MemberHolidayCalendar::query()->where('member_id', '=', $data->ownerMember->getKey())->sole()->calendar_id);
    }

    public function test_duplicate_holiday_date_answers_422_with_the_copy(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Owner);
        $madrid = $this->calendar($data->organization, 'Madrid');
        $barcelona = $this->calendar($data->organization, 'Barcelona');
        $this->holiday($madrid, '2027-01-06', 'Reyes');
        $this->actAs($data->user);

        // Act
        $duplicate = $this->postHoliday($data->organization, $madrid->getKey(), ['date' => '2027-01-06', 'name' => 'Otro']);
        $otherCalendar = $this->postHoliday($data->organization, $barcelona->getKey(), ['date' => '2027-01-06', 'name' => 'Reyes']);

        // Assert: the same date in another calendar is fine
        $duplicate->assertUnprocessable();
        $duplicate->assertJsonValidationErrors(['date' => 'This calendar already has a holiday on this date.']);
        $this->assertSame(1, CalendarHoliday::query()->where('calendar_id', '=', $madrid->getKey())->count());
        $otherCalendar->assertCreated();
        $this->assertSame(1, CalendarHoliday::query()->where('calendar_id', '=', $barcelona->getKey())->count());
    }

    public function test_holiday_and_calendar_input_is_validated(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Admin);
        $calendar = $this->calendar($data->organization, 'Madrid');
        $this->actAs($data->user);

        // Act
        $noName = $this->postCalendar($data->organization, ['name' => '']);
        $longName = $this->postCalendar($data->organization, ['name' => str_repeat('a', 121)]);
        $badDate = $this->postHoliday($data->organization, $calendar->getKey(), ['date' => '06/01/2027', 'name' => 'Reyes']);
        $tooEarly = $this->postHoliday($data->organization, $calendar->getKey(), ['date' => '1999-12-31', 'name' => 'Reyes']);
        $tooLate = $this->postHoliday($data->organization, $calendar->getKey(), ['date' => '2101-01-01', 'name' => 'Reyes']);
        $noHolidayName = $this->postHoliday($data->organization, $calendar->getKey(), ['date' => '2027-01-06', 'name' => '']);
        $missingCalendarId = $this->putPersonCalendar($data->organization, $data->member->getKey(), []);
        $notUuid = $this->putPersonCalendar($data->organization, $data->member->getKey(), ['calendar_id' => 'madrid']);

        // Assert
        $noName->assertJsonValidationErrors(['name']);
        $longName->assertJsonValidationErrors(['name']);
        $badDate->assertJsonValidationErrors(['date']);
        $tooEarly->assertJsonValidationErrors(['date']);
        $tooLate->assertJsonValidationErrors(['date']);
        $noHolidayName->assertJsonValidationErrors(['name']);
        $missingCalendarId->assertJsonValidationErrors(['calendar_id']);
        $notUuid->assertJsonValidationErrors(['calendar_id']);
        $this->assertSame(1, HolidayCalendar::query()->count());
        $this->assertSame(0, CalendarHoliday::query()->count());
        $this->assertSame(0, MemberHolidayCalendar::query()->count());
    }

    public function test_deleting_a_calendar_unlinks_its_people(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Admin);
        $madrid = $this->calendar($data->organization, 'Madrid');
        $barcelona = $this->calendar($data->organization, 'Barcelona');
        $this->holiday($madrid, '2027-01-06', 'Reyes');
        $barcelonaHoliday = $this->holiday($barcelona, '2027-09-24', 'La Mercè');
        $employee = Member::factory()->forOrganization($data->organization)->role(Role::Employee)->create();
        $this->link($employee, $madrid);
        $this->link($data->ownerMember, $barcelona);
        $this->actAs($data->user);

        // Act
        $delete = $this->deleteCalendar($data->organization, $madrid->getKey());
        $list = $this->getCalendars($data->organization);

        // Assert: the person who followed Madrid now has no calendar; Barcelona is untouched
        $delete->assertNoContent();
        $this->assertNull($madrid->fresh());
        $this->assertSame(0, CalendarHoliday::query()->where('calendar_id', '=', $madrid->getKey())->count());
        $this->assertSame(0, MemberHolidayCalendar::query()->where('member_id', '=', $employee->getKey())->count());
        $this->assertNotNull($employee->fresh());
        $this->assertNotNull($barcelonaHoliday->fresh());
        $list->assertOk();
        $list->assertExactJson([
            'data' => [[
                'id' => $barcelona->getKey(),
                'name' => 'Barcelona',
                'holidays_count' => 1,
                'people_count' => 1,
            ]],
            'meta' => ['member_calendars' => [
                ['member_id' => $data->ownerMember->getKey(), 'calendar_id' => $barcelona->getKey()],
            ]],
        ]);
    }

    public function test_deleting_a_holiday_keeps_the_calendar(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Owner);
        $calendar = $this->calendar($data->organization, 'Madrid');
        $reyes = $this->holiday($calendar, '2027-01-06', 'Reyes');
        $hispanidad = $this->holiday($calendar, '2027-10-12', 'Fiesta Nacional');
        $this->link($data->member, $calendar);
        $this->actAs($data->user);

        // Act
        $delete = $this->deleteHoliday($data->organization, $calendar->getKey(), $reyes->getKey());
        $show = $this->getCalendar($data->organization, $calendar->getKey());

        // Assert
        $delete->assertNoContent();
        $this->assertNull($reyes->fresh());
        $this->assertNotNull($calendar->fresh());
        $show->assertOk();
        $show->assertExactJson(['data' => [
            'id' => $calendar->getKey(),
            'name' => 'Madrid',
            'people_count' => 1,
            'holidays' => [
                ['id' => $hispanidad->getKey(), 'date' => '2027-10-12', 'name' => 'Fiesta Nacional', 'is_weekend' => false],
            ],
        ]]);
    }

    public function test_show_lists_holidays_by_date_with_the_weekend_flag(): void
    {
        // Arrange: stored out of date order; 2027-05-01 is a Saturday, 2027-08-15 a Sunday
        $data = $this->createUserWithRole(Role::Admin);
        $calendar = $this->calendar($data->organization, 'Madrid');
        $hispanidad = $this->holiday($calendar, '2027-10-12', 'Fiesta Nacional');
        $trabajo = $this->holiday($calendar, '2027-05-01', 'Fiesta del Trabajo');
        $asuncion = $this->holiday($calendar, '2027-08-15', 'Asunción');
        $reyes = $this->holiday($calendar, '2027-01-06', 'Reyes');
        $this->actAs($data->user);

        // Act
        $response = $this->getCalendar($data->organization, $calendar->getKey());

        // Assert
        $response->assertOk();
        $response->assertExactJson(['data' => [
            'id' => $calendar->getKey(),
            'name' => 'Madrid',
            'people_count' => 0,
            'holidays' => [
                ['id' => $reyes->getKey(), 'date' => '2027-01-06', 'name' => 'Reyes', 'is_weekend' => false],
                ['id' => $trabajo->getKey(), 'date' => '2027-05-01', 'name' => 'Fiesta del Trabajo', 'is_weekend' => true],
                ['id' => $asuncion->getKey(), 'date' => '2027-08-15', 'name' => 'Asunción', 'is_weekend' => true],
                ['id' => $hispanidad->getKey(), 'date' => '2027-10-12', 'name' => 'Fiesta Nacional', 'is_weekend' => false],
            ],
        ]]);
    }

    public function test_index_is_sorted_by_name_with_counts(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Owner);
        $madrid = $this->calendar($data->organization, 'Madrid');
        $barcelona = $this->calendar($data->organization, 'barcelona');
        $andalucia = $this->calendar($data->organization, 'Andalucía');
        $this->holiday($madrid, '2027-01-06', 'Reyes');
        $this->holiday($madrid, '2027-05-02', 'Comunidad de Madrid');
        $this->holiday($andalucia, '2027-02-28', 'Día de Andalucía');
        $first = Member::factory()->forOrganization($data->organization)->role(Role::Employee)->create();
        $second = Member::factory()->forOrganization($data->organization)->role(Role::Employee)->create();
        $this->link($first, $madrid);
        $this->link($second, $madrid);
        $this->link($data->member, $andalucia);
        // A calendar of another organization never shows
        $other = $this->createUserWithRole(Role::Owner);
        $this->calendar($other->organization, 'Aragón');
        $this->actAs($data->user);

        // Act
        $response = $this->getCalendars($data->organization);

        // Assert: case-insensitive name order; links checked by member, not by insertion order
        $response->assertOk();
        $this->assertSame([
            ['id' => $andalucia->getKey(), 'name' => 'Andalucía', 'holidays_count' => 1, 'people_count' => 1],
            ['id' => $barcelona->getKey(), 'name' => 'barcelona', 'holidays_count' => 0, 'people_count' => 0],
            ['id' => $madrid->getKey(), 'name' => 'Madrid', 'holidays_count' => 2, 'people_count' => 2],
        ], $response->json('data'));
        /** @var array<int, array{member_id: string, calendar_id: string}> $links */
        $links = $response->json('meta.member_calendars');
        $this->assertCount(3, $links);
        $byMember = array_column($links, 'calendar_id', 'member_id');
        $this->assertSame($madrid->getKey(), $byMember[$first->getKey()]);
        $this->assertSame($madrid->getKey(), $byMember[$second->getKey()]);
        $this->assertSame($andalucia->getKey(), $byMember[$data->member->getKey()]);
    }

    public function test_assigning_null_removes_the_person_calendar(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Admin);
        $madrid = $this->calendar($data->organization, 'Madrid');
        $barcelona = $this->calendar($data->organization, 'Barcelona');
        $employee = Member::factory()->forOrganization($data->organization)->role(Role::Employee)->create();
        $this->link($employee, $madrid);
        $this->link($data->ownerMember, $madrid);
        $this->actAs($data->user);

        // Act
        $move = $this->putPersonCalendar($data->organization, $employee->getKey(), ['calendar_id' => $barcelona->getKey()]);
        $linksAfterMove = MemberHolidayCalendar::query()->where('member_id', '=', $employee->getKey())->get();
        $remove = $this->putPersonCalendar($data->organization, $employee->getKey(), ['calendar_id' => null]);
        $removeAgain = $this->putPersonCalendar($data->organization, $employee->getKey(), ['calendar_id' => null]);

        // Assert: moving keeps one link row; null removes it and is idempotent; the other person keeps theirs
        $move->assertOk();
        $this->assertCount(1, $linksAfterMove);
        $this->assertSame($barcelona->getKey(), $linksAfterMove->first()?->calendar_id);
        $remove->assertOk();
        $remove->assertExactJson(['data' => ['member_id' => $employee->getKey(), 'calendar_id' => null]]);
        $removeAgain->assertOk();
        $this->assertSame(0, MemberHolidayCalendar::query()->where('member_id', '=', $employee->getKey())->count());
        $this->assertSame($madrid->getKey(), MemberHolidayCalendar::query()->where('member_id', '=', $data->ownerMember->getKey())->sole()->calendar_id);
        $this->assertNotNull($madrid->fresh());
        $this->assertNotNull($barcelona->fresh());
    }

    public function test_assigning_a_calendar_of_another_organization_answers_422(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Owner);
        $own = $this->calendar($data->organization, 'Madrid');
        $this->link($data->member, $own);
        $other = $this->createUserWithRole(Role::Owner);
        $foreign = $this->calendar($other->organization, 'Madrid');
        $this->actAs($data->user);

        // Act
        $foreignCalendar = $this->putPersonCalendar($data->organization, $data->member->getKey(), ['calendar_id' => $foreign->getKey()]);
        $unknownCalendar = $this->putPersonCalendar($data->organization, $data->member->getKey(), ['calendar_id' => '00000000-0000-4000-8000-000000000000']);

        // Assert: nothing written, the person keeps their own calendar
        $foreignCalendar->assertUnprocessable();
        $foreignCalendar->assertJsonValidationErrors(['calendar_id']);
        $unknownCalendar->assertUnprocessable();
        $unknownCalendar->assertJsonValidationErrors(['calendar_id']);
        $this->assertSame($own->getKey(), MemberHolidayCalendar::query()->where('member_id', '=', $data->member->getKey())->sole()->calendar_id);
        $this->assertSame(0, MemberHolidayCalendar::query()->where('calendar_id', '=', $foreign->getKey())->count());
    }

    public function test_owner_and_admin_reach_every_route(): void
    {
        foreach ([Role::Owner, Role::Admin] as $role) {
            // Arrange
            $data = $this->createUserWithRole($role);
            $calendar = $this->calendar($data->organization, 'Madrid');
            $holiday = $this->holiday($calendar, '2027-01-06', 'Reyes');
            $this->actAs($data->user);
            $routes = self::calendarRoutes();
            $statuses = [];

            // Act: every route once, the two deletes last
            foreach (['index', 'store', 'show', 'update', 'holidays.store', 'people.calendar', 'holidays.destroy', 'destroy'] as $key) {
                [$name, $method] = $routes[$key];
                $statuses[$key] = $this->callRoute(
                    $name,
                    $method,
                    $data->organization,
                    $calendar->getKey(),
                    $holiday->getKey(),
                    $data->ownerMember->getKey(),
                    $this->validBody($name, $calendar->getKey()),
                )->getStatusCode();
            }

            // Assert
            $this->assertSame([
                'index' => 200,
                'store' => 201,
                'show' => 200,
                'update' => 200,
                'holidays.store' => 201,
                'people.calendar' => 200,
                'holidays.destroy' => 204,
                'destroy' => 204,
            ], $statuses, $role->value.' must reach every calendar route');
            $this->assertNull($calendar->fresh());
            $this->assertSame(['Valencia'], HolidayCalendar::query()->where('organization_id', '=', $data->organization->getKey())->pluck('name')->all());
        }
    }

    #[DataProvider('calendarRoutes')]
    public function test_other_scopes_get_404_on_every_route(string $name, string $method): void
    {
        foreach (self::NON_FULL_SCOPES as $scope) {
            // Arrange
            $data = $this->nonFullActor($scope);
            $calendar = $this->calendar($data->organization, 'Madrid');
            $holiday = $this->holiday($calendar, '2027-01-06', 'Reyes');
            $this->link($data->ownerMember, $calendar);
            $this->actAs($data->user);

            // Act
            $response = $this->callRoute(
                $name,
                $method,
                $data->organization,
                $calendar->getKey(),
                $holiday->getKey(),
                $data->ownerMember->getKey(),
                $this->validBody($name, $calendar->getKey()),
            );

            // Assert
            $response->assertNotFound();
            $this->assertUntouched($data->organization, $calendar, $holiday, $data->ownerMember);
        }
    }

    public function test_other_scopes_get_404_even_with_an_invalid_body(): void
    {
        $writes = array_filter(
            self::calendarRoutes(),
            fn (array $route): bool => $this->invalidBody($route[0]) !== [],
        );
        $this->assertCount(4, $writes);

        // An Admin gets a 422 for each of these bodies, so a 404 below is the scope check, not luck
        $admin = $this->createUserWithRole(Role::Admin);
        $adminCalendar = $this->calendar($admin->organization, 'Madrid');
        $adminHoliday = $this->holiday($adminCalendar, '2027-01-06', 'Reyes');
        $this->actAs($admin->user);
        foreach ($writes as [$name, $method]) {
            $this->callRoute($name, $method, $admin->organization, $adminCalendar->getKey(), $adminHoliday->getKey(), $admin->member->getKey(), $this->invalidBody($name))
                ->assertUnprocessable();
        }

        foreach (self::NON_FULL_SCOPES as $scope) {
            // Arrange
            $data = $this->nonFullActor($scope);
            $calendar = $this->calendar($data->organization, 'Madrid');
            $holiday = $this->holiday($calendar, '2027-01-06', 'Reyes');
            $this->link($data->ownerMember, $calendar);
            $this->actAs($data->user);

            foreach ($writes as [$name, $method]) {
                // Act
                $response = $this->callRoute(
                    $name,
                    $method,
                    $data->organization,
                    $calendar->getKey(),
                    $holiday->getKey(),
                    $data->ownerMember->getKey(),
                    $this->invalidBody($name),
                );

                // Assert: no 422 oracle
                $response->assertNotFound();
                $this->assertArrayNotHasKey('errors', (array) $response->json());
            }
            $this->assertUntouched($data->organization, $calendar, $holiday, $data->ownerMember);
        }
    }

    public function test_calendar_holiday_and_member_of_another_organization_get_404(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Owner);
        $calendar = $this->calendar($data->organization, 'Madrid');
        $holiday = $this->holiday($calendar, '2027-01-06', 'Reyes');
        $otherCalendar = $this->calendar($data->organization, 'Barcelona');
        $otherCalendarHoliday = $this->holiday($otherCalendar, '2027-09-24', 'La Mercè');
        $other = $this->createUserWithRole(Role::Owner);
        $foreignCalendar = $this->calendar($other->organization, 'Madrid');
        $foreignHoliday = $this->holiday($foreignCalendar, '2027-01-06', 'Reyes');
        $unknown = '00000000-0000-4000-8000-000000000000';
        $this->actAs($data->user);

        // Act
        $responses = [
            'show foreign calendar' => $this->getCalendar($data->organization, $foreignCalendar->getKey()),
            'show unknown calendar' => $this->getCalendar($data->organization, $unknown),
            'rename foreign calendar' => $this->putCalendar($data->organization, $foreignCalendar->getKey(), ['name' => 'Valencia']),
            'delete foreign calendar' => $this->deleteCalendar($data->organization, $foreignCalendar->getKey()),
            'add holiday to foreign calendar' => $this->postHoliday($data->organization, $foreignCalendar->getKey(), ['date' => '2027-03-19', 'name' => 'San José']),
            'delete foreign holiday under its calendar' => $this->deleteHoliday($data->organization, $foreignCalendar->getKey(), $foreignHoliday->getKey()),
            'delete foreign holiday under own calendar' => $this->deleteHoliday($data->organization, $calendar->getKey(), $foreignHoliday->getKey()),
            'delete holiday of another calendar' => $this->deleteHoliday($data->organization, $calendar->getKey(), $otherCalendarHoliday->getKey()),
            'delete unknown holiday' => $this->deleteHoliday($data->organization, $calendar->getKey(), $unknown),
            'assign foreign member' => $this->putPersonCalendar($data->organization, $other->member->getKey(), ['calendar_id' => $calendar->getKey()]),
            'assign unknown member' => $this->putPersonCalendar($data->organization, $unknown, ['calendar_id' => $calendar->getKey()]),
            'list of another organization' => $this->getCalendars($other->organization),
            'create in another organization' => $this->postCalendar($other->organization, ['name' => 'Valencia']),
        ];

        // Assert
        foreach ($responses as $response) {
            $response->assertNotFound();
        }
        $this->assertSame('Madrid', $foreignCalendar->fresh()?->name);
        $this->assertNotNull($foreignHoliday->fresh());
        $this->assertNotNull($otherCalendarHoliday->fresh());
        $this->assertNotNull($holiday->fresh());
        $this->assertSame(1, CalendarHoliday::query()->where('calendar_id', '=', $foreignCalendar->getKey())->count());
        $this->assertSame(1, HolidayCalendar::query()->where('organization_id', '=', $other->organization->getKey())->count());
        $this->assertSame(0, MemberHolidayCalendar::query()->count());
    }

    public function test_guest_is_redirected_or_unauthorized(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Owner);
        $calendar = $this->calendar($data->organization, 'Madrid');

        // Act
        $jsonList = $this->getCalendars($data->organization);
        $jsonStore = $this->postCalendar($data->organization, ['name' => 'Valencia']);
        $jsonDelete = $this->deleteCalendar($data->organization, $calendar->getKey());
        $page = $this->get(route('profitability.settings.calendars', ['organization' => $data->organization->getKey()], false));

        // Assert
        $jsonList->assertUnauthorized();
        $jsonStore->assertUnauthorized();
        $jsonDelete->assertUnauthorized();
        $page->assertRedirect(route('login', [], false));
        $this->assertNotNull($calendar->fresh());
        $this->assertSame(1, HolidayCalendar::query()->count());
    }
}
