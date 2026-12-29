<?php

declare(strict_types=1);

namespace App\Profitability\Http\Controllers;

use App\Models\Member;
use App\Models\Organization;
use App\Models\User;
use App\Profitability\Access\ProfitabilityAccess;
use App\Profitability\Hr\HrOwnership;
use App\Profitability\Http\Requests\CalendarRequest;
use App\Profitability\Http\Requests\HolidayRequest;
use App\Profitability\Http\Requests\PersonCalendarRequest;
use App\Profitability\Models\CalendarHoliday;
use App\Profitability\Models\HolidayCalendar;
use App\Profitability\Models\MemberHolidayCalendar;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Ramsey\Uuid\Uuid;

/**
 * Holiday calendars of the organization and the calendar each person follows (D-05, D-13, PEOP-03).
 * A calendar is a named list of whole-day holidays; each person follows at most one, undated, so the
 * choice applies to their past and future availability alike. Deleting a calendar is allowed while
 * people use it: its holidays and the links go with it (FK cascade) and those people have "No calendar".
 *
 * Owner and Admin only: the gate is isFull() alone and runs first in every action, before any id is
 * looked up and before the body is read, so project managers, account managers, core managers,
 * employees, placeholders and outsiders get the same plain 404 whatever they send (no 422 oracle,
 * Phase 8 D-16). Every id is looked up inside the route organization (a holiday inside its calendar);
 * a foreign or unknown id is a plain 404, organization_id always comes from the route.
 *
 * A calendar that came from the HR app is changed there (Phase 10, N-07): every write on it is a 422, and
 * so is moving a linked person off it. While the connection is on, the rows say so with `from_hr`.
 *
 * Names and dates are never logged; responses are explicit arrays, never models.
 */
class HolidayCalendarsController extends Controller
{
    public function __construct(
        private readonly ProfitabilityAccess $access,
        private readonly HrOwnership $hr,
    ) {}

    /**
     * Every calendar sorted by name, with its holiday and people counts, and the calendar of every person
     * who has one (for the People settings table).
     */
    public function index(Request $request, Organization $organization): JsonResponse
    {
        $this->authorizeFull($request, $organization);

        /** @var array<string, int> $holidayCounts */
        $holidayCounts = [];
        CalendarHoliday::query()
            ->where('organization_id', '=', $organization->getKey())
            ->select('calendar_id')
            ->selectRaw('count(*) as holidays_count')
            ->groupBy('calendar_id')
            ->toBase()
            ->get()
            ->each(function (object $row) use (&$holidayCounts): void {
                /** @var object{calendar_id: string, holidays_count: int|string} $row */
                $holidayCounts[(string) $row->calendar_id] = (int) $row->holidays_count;
            });

        /** @var array<string, int> $peopleCounts */
        $peopleCounts = [];
        $memberCalendars = [];
        MemberHolidayCalendar::query()
            ->where('organization_id', '=', $organization->getKey())
            ->orderBy('member_id')
            ->get(['member_id', 'calendar_id'])
            ->each(function (MemberHolidayCalendar $link) use (&$peopleCounts, &$memberCalendars): void {
                $peopleCounts[$link->calendar_id] = ($peopleCounts[$link->calendar_id] ?? 0) + 1;
                $memberCalendars[] = [
                    'member_id' => $link->member_id,
                    'calendar_id' => $link->calendar_id,
                ];
            });

        $rows = [];
        foreach (HolidayCalendar::query()->where('organization_id', '=', $organization->getKey())->get() as $calendar) {
            $rows[] = $this->calendarRow(
                $calendar,
                $holidayCounts[$calendar->getKey()] ?? 0,
                $peopleCounts[$calendar->getKey()] ?? 0,
            );
        }

        usort($rows, fn (array $a, array $b): int => [mb_strtolower($a['name']), $a['id']] <=> [mb_strtolower($b['name']), $b['id']]);

        return new JsonResponse([
            'data' => $rows,
            'meta' => ['member_calendars' => $memberCalendars],
        ]);
    }

    /**
     * A new empty calendar. A name already used in the organization is a 422.
     */
    public function store(Request $request, Organization $organization): JsonResponse
    {
        $this->authorizeFull($request, $organization);

        // Only now, inside the caller's scope, does the body count (no 422 oracle for outsiders)
        $name = app(CalendarRequest::class)->name();
        $this->assertNameIsFree($organization, $name, null);

        $calendar = new HolidayCalendar;
        try {
            DB::transaction(function () use ($calendar, $organization, $name): void {
                $calendar->forceFill([
                    'organization_id' => $organization->getKey(),
                    'name' => $name,
                ])->save();
            });
        } catch (UniqueConstraintViolationException) {
            // A concurrent request took the same name between the check and the insert
            throw $this->duplicateName();
        }

        return new JsonResponse(['data' => $this->calendarRow($calendar, 0, 0)], 201);
    }

    /**
     * One calendar with its holidays in ascending date order, for the editor.
     */
    public function show(Request $request, Organization $organization, string $calendar): JsonResponse
    {
        $this->authorizeFull($request, $organization);
        $model = $this->findCalendar($organization, $calendar);

        return new JsonResponse(['data' => $this->calendarDetail($model)]);
    }

    /**
     * Renames the calendar; its holidays and people stay.
     */
    public function update(Request $request, Organization $organization, string $calendar): JsonResponse
    {
        $this->authorizeFull($request, $organization);
        $model = $this->findCalendar($organization, $calendar);
        $this->assertOurs($model, 'name');

        // Only now, inside the caller's scope, does the body count (no 422 oracle for outsiders)
        $name = app(CalendarRequest::class)->name();
        $this->assertNameIsFree($organization, $name, $model->getKey());

        try {
            DB::transaction(function () use ($model, $name): void {
                $model->forceFill(['name' => $name])->save();
            });
        } catch (UniqueConstraintViolationException) {
            // A concurrent request took the same name between the check and the update
            throw $this->duplicateName();
        }

        return new JsonResponse(['data' => $this->calendarDetail($model)]);
    }

    /**
     * Deletes the calendar. Its holidays and the person links cascade, so its people have no calendar.
     */
    public function destroy(Request $request, Organization $organization, string $calendar): Response
    {
        $this->authorizeFull($request, $organization);
        $model = $this->findCalendar($organization, $calendar);
        $this->assertOurs($model, 'name');

        $model->delete();

        return response()->noContent();
    }

    /**
     * A new named holiday of the calendar. A second holiday on the same date is a 422.
     */
    public function storeHoliday(Request $request, Organization $organization, string $calendar): JsonResponse
    {
        $this->authorizeFull($request, $organization);
        $model = $this->findCalendar($organization, $calendar);
        $this->assertOurs($model, 'date');

        // Only now, inside the caller's scope, does the body count (no 422 oracle for outsiders)
        $body = app(HolidayRequest::class);
        $date = $body->holidayDate();
        $name = $body->name();

        $exists = CalendarHoliday::query()
            ->where('calendar_id', '=', $model->getKey())
            ->where('date', '=', $date)
            ->exists();
        if ($exists) {
            throw $this->duplicateDate();
        }

        $holiday = new CalendarHoliday;
        try {
            DB::transaction(function () use ($holiday, $organization, $model, $date, $name): void {
                $holiday->forceFill([
                    'organization_id' => $organization->getKey(),
                    'calendar_id' => $model->getKey(),
                    'date' => $date,
                    'name' => $name,
                ])->save();
            });
        } catch (UniqueConstraintViolationException) {
            // A concurrent request stored the same date between the check and the insert
            throw $this->duplicateDate();
        }

        return new JsonResponse(['data' => $this->holidayRow($holiday->refresh())], 201);
    }

    public function destroyHoliday(Request $request, Organization $organization, string $calendar, string $holiday): Response
    {
        $this->authorizeFull($request, $organization);
        $model = $this->findCalendar($organization, $calendar);

        /** @var CalendarHoliday $row */
        $row = CalendarHoliday::query()
            ->where('organization_id', '=', $organization->getKey())
            ->where('calendar_id', '=', $model->getKey())
            ->whereKey($holiday)
            ->firstOrFail();
        $this->assertOurs($model, 'date');
        $row->delete();

        return response()->noContent();
    }

    /**
     * Sets the calendar the person follows; null removes it ("No calendar"). The calendar must be one of
     * this organization, otherwise 422 on calendar_id and nothing is written.
     */
    public function assign(Request $request, Organization $organization, string $memberId): JsonResponse
    {
        $this->authorizeFull($request, $organization);
        $member = $this->findMember($organization, $memberId);

        // Only now, inside the caller's scope, does the body count (no 422 oracle for outsiders)
        $calendarId = app(PersonCalendarRequest::class)->calendarId();

        $current = MemberHolidayCalendar::query()->where('member_id', '=', $member->getKey())->first();
        if ($current !== null && $current->calendar_id !== $calendarId && $this->hr->ownsMember($member->getKey())) {
            $this->assertOurs($this->findCalendar($organization, $current->calendar_id), 'calendar_id');
        }

        if ($calendarId === null) {
            MemberHolidayCalendar::query()
                ->where('organization_id', '=', $organization->getKey())
                ->where('member_id', '=', $member->getKey())
                ->delete();

            return new JsonResponse(['data' => ['member_id' => $member->getKey(), 'calendar_id' => null]]);
        }

        $calendarExists = HolidayCalendar::query()
            ->where('organization_id', '=', $organization->getKey())
            ->whereKey($calendarId)
            ->exists();
        if (! $calendarExists) {
            throw ValidationException::withMessages([
                'calendar_id' => [__('validation.exists', ['attribute' => 'calendar id'])],
            ]);
        }

        // One statement, atomic on the unique member_id: creates the link or moves it to the new calendar
        // (Eloquent adds created_at and updated_at; the uuid is explicit because upsert fires no model event)
        DB::transaction(function () use ($organization, $member, $calendarId): void {
            MemberHolidayCalendar::query()->upsert([[
                'id' => Uuid::uuid4()->toString(),
                'organization_id' => $organization->getKey(),
                'member_id' => $member->getKey(),
                'calendar_id' => $calendarId,
            ]], ['member_id'], ['calendar_id']);
        });

        return new JsonResponse(['data' => ['member_id' => $member->getKey(), 'calendar_id' => $calendarId]]);
    }

    private function authorizeFull(Request $request, Organization $organization): void
    {
        $user = $request->user();
        assert($user instanceof User);

        if (! $this->access->forUser($organization, $user)->isFull()) {
            throw (new ModelNotFoundException)->setModel(HolidayCalendar::class);
        }
    }

    /**
     * @throws ValidationException when the calendar is kept in the HR app
     */
    private function assertOurs(HolidayCalendar $calendar, string $field): void
    {
        if ($calendar->hr_id !== null && $this->hr->isActive()) {
            throw $this->hr->refusal($field);
        }
    }

    private function findCalendar(Organization $organization, string $calendarId): HolidayCalendar
    {
        /** @var HolidayCalendar $model */
        $model = HolidayCalendar::query()
            ->where('organization_id', '=', $organization->getKey())
            ->whereKey($calendarId)
            ->firstOrFail();

        return $model;
    }

    private function findMember(Organization $organization, string $memberId): Member
    {
        /** @var Member $model */
        $model = Member::query()
            ->whereBelongsTo($organization, 'organization')
            ->whereKey($memberId)
            ->firstOrFail();

        return $model;
    }

    /**
     * A calendar name is unique in its organization (exact match, as the database key).
     */
    private function assertNameIsFree(Organization $organization, string $name, ?string $exceptCalendarId): void
    {
        $query = HolidayCalendar::query()
            ->where('organization_id', '=', $organization->getKey())
            ->where('name', '=', $name);
        if ($exceptCalendarId !== null) {
            $query->whereKeyNot($exceptCalendarId);
        }
        if ($query->exists()) {
            throw $this->duplicateName();
        }
    }

    /**
     * @return array{id: string, name: string, holidays_count: int, people_count: int, from_hr?: bool}
     */
    private function calendarRow(HolidayCalendar $calendar, int $holidaysCount, int $peopleCount): array
    {
        return [
            'id' => $calendar->id,
            'name' => $calendar->name,
            'holidays_count' => $holidaysCount,
            'people_count' => $peopleCount,
            ...($this->hr->isActive() ? ['from_hr' => $calendar->hr_id !== null] : []),
        ];
    }

    /**
     * @return array{id: string, name: string, people_count: int, from_hr?: bool, holidays: list<array{id: string, date: string, name: string, is_weekend: bool}>}
     */
    private function calendarDetail(HolidayCalendar $calendar): array
    {
        $peopleCount = MemberHolidayCalendar::query()
            ->where('calendar_id', '=', $calendar->getKey())
            ->count();

        $holidays = [];
        $rows = CalendarHoliday::query()
            ->where('calendar_id', '=', $calendar->getKey())
            ->orderBy('date')
            ->orderBy('id')
            ->get();
        foreach ($rows as $holiday) {
            $holidays[] = $this->holidayRow($holiday);
        }

        return [
            'id' => $calendar->id,
            'name' => $calendar->name,
            'people_count' => $peopleCount,
            ...($this->hr->isActive() ? ['from_hr' => $calendar->hr_id !== null] : []),
            'holidays' => $holidays,
        ];
    }

    /**
     * @return array{id: string, date: string, name: string, is_weekend: bool}
     */
    private function holidayRow(CalendarHoliday $holiday): array
    {
        return [
            'id' => $holiday->id,
            'date' => $holiday->date->format('Y-m-d'),
            'name' => $holiday->name,
            // ISO weekday: 6 is Saturday, 7 is Sunday; such a holiday changes no available hours
            'is_weekend' => $holiday->date->isoWeekday() >= 6,
        ];
    }

    private function duplicateName(): ValidationException
    {
        return ValidationException::withMessages([
            'name' => [__('profitability.admin.calendars.errors.duplicate_name')],
        ]);
    }

    private function duplicateDate(): ValidationException
    {
        return ValidationException::withMessages([
            'date' => [__('profitability.admin.calendars.errors.duplicate_date')],
        ]);
    }
}
