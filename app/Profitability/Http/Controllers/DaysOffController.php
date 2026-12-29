<?php

declare(strict_types=1);

namespace App\Profitability\Http\Controllers;

use App\Enums\Role;
use App\Models\Member;
use App\Models\Organization;
use App\Models\User;
use App\Profitability\Absence\AbsenceResolver;
use App\Profitability\Absence\OverAllocationNotice;
use App\Profitability\Access\ProfitabilityAccess;
use App\Profitability\Closing\ClosedMonthGuard;
use App\Profitability\Closing\ClosingCopy;
use App\Profitability\Closing\ClosingSettings;
use App\Profitability\Closing\MonthState;
use App\Profitability\Enums\AbsenceOverrideKind;
use App\Profitability\Hr\HrOwnership;
use App\Profitability\Http\Requests\DayOffRequest;
use App\Profitability\Models\CalendarHoliday;
use App\Profitability\Models\HolidayCalendar;
use App\Profitability\Models\MemberAbsenceOverride;
use App\Profitability\Models\MemberDayOff;
use App\Profitability\Models\MemberHolidayCalendar;
use App\Profitability\Models\MemberMonthClosure;
use App\Profitability\Reporting\ConsumptionQuery;
use App\Service\PermissionStore;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Days off of a person (D-06, D-07, D-10, PEOP-03): whole-day ranges, both ends inclusive, that lower the
 * person's available hours through AvailabilityService. No approval, no time entries, no allocation is
 * ever created or changed here (D-04, D-08).
 *
 * Two doors to the same rows:
 *
 * - The /me routes (`mine`, `storeMine`, `destroyMine`) belong to every non-placeholder member and take no
 *   member id: the member is always the caller's own, resolved through PermissionStore::getMember. A
 *   placeholder, a user outside the organization and a day off of somebody else are the same plain 404.
 * - The admin routes (`index`, `store`, `destroy`) take a {memberId} and belong to Owner and Admin only
 *   (isFull()); every other caller gets a plain 404 before any id is looked up or any body is read.
 *
 * A stored range is normalised to its first and last weekday; a range without a working day (a weekday that
 * is not a holiday of the person's calendar) and an overlap with an existing range of the person are 422.
 * The overlap check and the insert run under a per-member advisory lock, so two concurrent requests cannot
 * both store overlapping ranges.
 *
 * Own days off are fixed in closed months (O-01): the /me routes refuse to add or remove a range that
 * touches a month the caller closed, or one in review or final, unless the caller is Owner or Admin, and
 * the /me list marks those rows `locked`. The admin routes are not restricted: they belong to Owner and
 * Admin, so the rule lives in the /me actions and never in what both doors share.
 *
 * The days off of people linked to the HR app are kept there (Phase 10, N-07): nobody adds ranges for them
 * here and the ranges that came from there can't be removed, through either door. While the
 * connection is on, the lists say so with `hr_url` and `from_hr`.
 *
 * A store answers with the months from the current month on that the new range leaves over-allocated
 * (OverAllocationNotice, D-04); assignments are never changed.
 *
 * Dates and notes are HR data: never logged; responses are explicit arrays, never models.
 */
class DaysOffController extends Controller
{
    /** The years the ?year= parameter accepts; anything else falls back to the current year. */
    private const int MIN_YEAR = 2000;

    private const int MAX_YEAR = 2100;

    public function __construct(
        private readonly ProfitabilityAccess $access,
        private readonly PermissionStore $permissionStore,
        private readonly ConsumptionQuery $consumption,
        private readonly OverAllocationNotice $notice,
        private readonly ClosingSettings $closing,
        private readonly ClosedMonthGuard $guard,
        private readonly HrOwnership $hr,
    ) {}

    /**
     * The caller's own days off of a year, their holiday calendar and the extra days off an Admin set for
     * them (without the Admin's note).
     */
    public function mine(Request $request, Organization $organization): JsonResponse
    {
        $member = $this->ownMember($request, $organization);

        return $this->listResponse($request, $organization, $member, true);
    }

    /**
     * A new range of the caller's own days off, without approval.
     */
    public function storeMine(Request $request, Organization $organization): JsonResponse
    {
        $member = $this->ownMember($request, $organization);

        // Only now, with the caller's own member resolved, does the body count
        $body = app(DayOffRequest::class);

        // Judged on the range that would be stored; one without a weekday is left to storeFor to refuse
        $normalized = AbsenceResolver::normalizeRange($body->startsOn(), $body->endsOn());
        if ($normalized !== null) {
            $this->assertOwnRangeCanChange($request, $organization, $member, $normalized[0], $normalized[1]);
        }

        return $this->storeFor($organization, $member, $body);
    }

    /**
     * Removes one range of the caller's own days off; a range of anyone else is a plain 404.
     */
    public function destroyMine(Request $request, Organization $organization, string $dayOff): Response
    {
        $member = $this->ownMember($request, $organization);

        // A range that is not the caller's is a 404 before any month is looked at
        $row = $this->findDayOff($organization, $member, $dayOff);
        $this->assertOwnRangeCanChange($request, $organization, $member, $row->starts_on->format('Y-m-d'), $row->ends_on->format('Y-m-d'));

        return $this->destroyFor($organization, $member, $dayOff);
    }

    /**
     * The days off of any member of the organization, for Owner and Admin (their extra days off are in the
     * overrides list instead, so there is no admin_days_off here).
     */
    public function index(Request $request, Organization $organization, string $memberId): JsonResponse
    {
        $this->authorizeFull($request, $organization);
        $member = $this->findMember($organization, $memberId);

        return $this->listResponse($request, $organization, $member, false);
    }

    /**
     * A new range of days off of any member, for Owner and Admin.
     */
    public function store(Request $request, Organization $organization, string $memberId): JsonResponse
    {
        $this->authorizeFull($request, $organization);
        $member = $this->findMember($organization, $memberId);

        // Only now, inside the caller's scope, does the body count (no 422 oracle for outsiders)
        return $this->storeFor($organization, $member, app(DayOffRequest::class));
    }

    public function destroy(Request $request, Organization $organization, string $memberId, string $dayOff): Response
    {
        $this->authorizeFull($request, $organization);
        $member = $this->findMember($organization, $memberId);

        return $this->destroyFor($organization, $member, $dayOff);
    }

    private function listResponse(Request $request, Organization $organization, Member $member, bool $self): JsonResponse
    {
        $today = $this->today();
        $year = $this->year($request, (int) substr($today, 0, 4));
        $yearStart = sprintf('%04d-01-01', $year);
        $yearEnd = sprintf('%04d-12-31', $year);

        /** @var list<MemberDayOff> $daysOff */
        $daysOff = MemberDayOff::query()
            ->where('organization_id', '=', $organization->getKey())
            ->where('member_id', '=', $member->getKey())
            ->where('starts_on', '<=', $yearEnd)
            ->where('ends_on', '>=', $yearStart)
            ->orderBy('starts_on')
            ->orderBy('ends_on')
            ->get()
            ->all();

        /** @var list<MemberAbsenceOverride> $overrides */
        $overrides = MemberAbsenceOverride::query()
            ->where('organization_id', '=', $organization->getKey())
            ->where('member_id', '=', $member->getKey())
            ->where('starts_on', '<=', $yearEnd)
            ->where('ends_on', '>=', $yearStart)
            ->orderBy('starts_on')
            ->orderBy('ends_on')
            ->get()
            ->all();
        $extra = array_values(array_filter($overrides, fn (MemberAbsenceOverride $row): bool => $row->kind === AbsenceOverrideKind::DayOff));
        $works = array_values(array_filter($overrides, fn (MemberAbsenceOverride $row): bool => $row->kind === AbsenceOverrideKind::Works));

        // A listed range may cross the year boundary: its working days need the holidays on both sides
        $windowFrom = $yearStart;
        $windowTo = $yearEnd;
        foreach ([...$daysOff, ...($self ? $extra : [])] as $range) {
            $windowFrom = min($windowFrom, $range->starts_on->format('Y-m-d'));
            $windowTo = max($windowTo, $range->ends_on->format('Y-m-d'));
        }

        $link = MemberHolidayCalendar::query()
            ->where('organization_id', '=', $organization->getKey())
            ->where('member_id', '=', $member->getKey())
            ->first();
        $calendar = $link === null ? null : HolidayCalendar::query()
            ->where('organization_id', '=', $organization->getKey())
            ->whereKey($link->calendar_id)
            ->first();

        /** @var list<CalendarHoliday> $holidayRows */
        $holidayRows = $calendar === null ? [] : CalendarHoliday::query()
            ->where('organization_id', '=', $organization->getKey())
            ->where('calendar_id', '=', $calendar->getKey())
            ->whereBetween('date', [$windowFrom, $windowTo])
            ->orderBy('date')
            ->get()
            ->all();

        /** @var array<string, true> $holidaySet */
        $holidaySet = [];
        foreach ($holidayRows as $holiday) {
            $holidaySet[$holiday->date->format('Y-m-d')] = true;
        }

        $workRanges = array_map(fn (MemberAbsenceOverride $row): array => $this->range($row), $works);
        $holidays = [];
        foreach ($holidayRows as $holiday) {
            $date = $holiday->date->format('Y-m-d');
            if ($date < $yearStart || $date > $yearEnd) {
                continue;
            }
            $holidays[] = [
                'date' => $date,
                'name' => $holiday->name,
                'works' => $this->covers($workRanges, $date),
            ];
        }

        $rows = array_map(fn (MemberDayOff $row): array => $this->dayOffRow($row, $holidaySet), $daysOff);
        if ($self) {
            // One read of the closing calendar and closures for all the rows
            $fixed = $rows === [] ? [] : $this->fixedMonths(
                $request,
                $organization,
                $member,
                min(array_column($rows, 'starts_on')),
                max(array_column($rows, 'ends_on')),
            );
            $rows = array_map(fn (array $row): array => [
                ...$row,
                'locked' => $this->touches($row['starts_on'], $row['ends_on'], $fixed),
            ], $rows);
        }

        $data = [
            'calendar' => $calendar === null ? null : ['id' => $calendar->getKey(), 'name' => $calendar->name],
            'days_off' => $rows,
        ];
        if ($this->hr->ownsMember($member->getKey())) {
            $data['hr_url'] = $this->hr->url();
        }
        if ($self) {
            // The Admin's extra days off, read-only for the employee: no id, never the note (D-07, D-11)
            $data['admin_days_off'] = array_map(fn (MemberAbsenceOverride $row): array => [
                'starts_on' => $row->starts_on->format('Y-m-d'),
                'ends_on' => $row->ends_on->format('Y-m-d'),
                'working_days' => AbsenceResolver::countWeekdays($row->starts_on->format('Y-m-d'), $row->ends_on->format('Y-m-d'), $holidaySet),
            ], $extra);
        }
        $data['holidays'] = $holidays;

        return new JsonResponse([
            'data' => $data,
            'meta' => [
                'year' => $year,
                'today' => $today,
                'current_month' => substr($today, 0, 8).'01',
            ],
        ]);
    }

    private function storeFor(Organization $organization, Member $member, DayOffRequest $body): JsonResponse
    {
        if ($this->hr->ownsMember($member->getKey())) {
            throw $this->hr->refusal('starts_on');
        }

        $normalized = AbsenceResolver::normalizeRange($body->startsOn(), $body->endsOn());
        if ($normalized === null) {
            throw $this->noWorkingDays();
        }
        [$from, $to] = $normalized;

        $holidaySet = $this->holidaySet($organization, $member, $from, $to);
        if (AbsenceResolver::countWeekdays($from, $to, $holidaySet) === 0) {
            throw $this->noWorkingDays();
        }

        $dayOff = new MemberDayOff;
        DB::transaction(function () use ($organization, $member, $from, $to, $dayOff): void {
            // One writer per person at a time: the overlap check and the insert cannot interleave
            DB::select('select pg_advisory_xact_lock(hashtext(?))', ['absence:'.$member->getKey()]);

            $overlaps = MemberDayOff::query()
                ->where('organization_id', '=', $organization->getKey())
                ->where('member_id', '=', $member->getKey())
                ->where('starts_on', '<=', $to)
                ->where('ends_on', '>=', $from)
                ->exists();
            if ($overlaps) {
                throw ValidationException::withMessages([
                    'starts_on' => [__('profitability.days_off.errors.already_marked')],
                ]);
            }

            $dayOff->forceFill([
                'organization_id' => $organization->getKey(),
                'member_id' => $member->getKey(),
                'starts_on' => $from,
                'ends_on' => $to,
            ])->save();
        });

        // D-04: the assignments stay; the months that are now over-allocated are reported, never fixed
        $currentMonth = substr($this->today(), 0, 8).'01';

        return new JsonResponse([
            'data' => $this->dayOffRow($dayOff->refresh(), $holidaySet),
            'meta' => ['over_allocated' => $this->notice->forRange($organization, $member->getKey(), $from, $to, $currentMonth)],
        ], 201);
    }

    private function destroyFor(Organization $organization, Member $member, string $dayOff): Response
    {
        $row = $this->findDayOff($organization, $member, $dayOff);
        if ($row->from_hr && $this->hr->isActive()) {
            throw $this->hr->refusal('starts_on');
        }
        $row->delete();

        return response()->noContent();
    }

    /**
     * One range of the member; anything else is a plain 404.
     */
    private function findDayOff(Organization $organization, Member $member, string $dayOff): MemberDayOff
    {
        /** @var MemberDayOff $row */
        $row = MemberDayOff::query()
            ->where('organization_id', '=', $organization->getKey())
            ->where('member_id', '=', $member->getKey())
            ->whereKey($dayOff)
            ->firstOrFail();

        return $row;
    }

    /**
     * Refuses a change of the caller's own days off that touches a fixed month, naming the first one.
     *
     * @throws ValidationException
     */
    private function assertOwnRangeCanChange(Request $request, Organization $organization, Member $member, string $from, string $to): void
    {
        $fixed = $this->fixedMonths($request, $organization, $member, $from, $to);
        if ($fixed !== []) {
            throw ValidationException::withMessages([
                'starts_on' => [ClosingCopy::text('profitability.days_off.errors.month_closed', [
                    'month' => ClosingCopy::month($fixed[0]),
                ])],
            ]);
        }
    }

    /**
     * The months between two dates in which the caller's own days off are fixed (O-01): closed by them, in
     * review or final. None for Owner and Admin, whom the closing locks exempt.
     *
     * @return list<string> months (Y-m-01), oldest first
     */
    private function fixedMonths(Request $request, Organization $organization, Member $member, string $from, string $to): array
    {
        $user = $request->user();
        assert($user instanceof User);
        if ($this->guard->isExempt($organization, $user)) {
            return [];
        }

        $first = substr($from, 0, 7).'-01';
        $last = substr($to, 0, 7).'-01';
        $calendar = $this->closing->calendarFor($organization->getKey());
        $today = $this->closing->today();
        $closed = MemberMonthClosure::query()
            ->where('organization_id', '=', $organization->getKey())
            ->where('member_id', '=', $member->getKey())
            ->whereBetween('month', [$first, $last])
            ->get(['month'])
            ->map(static fn (MemberMonthClosure $closure): string => $closure->month->format('Y-m-d'))
            ->all();

        $fixed = [];
        for ($month = $first; $month <= $last; $month = CarbonImmutable::parse($month, 'UTC')->addMonthNoOverflow()->format('Y-m-d')) {
            $state = $calendar->state($month, $today, in_array($month, $closed, true));
            if ($state !== null && $state !== MonthState::Open) {
                $fixed[] = $month;
            }
        }

        return $fixed;
    }

    /**
     * Whether a range has days in any of the months.
     *
     * @param  list<string>  $months  months (Y-m-01)
     */
    private function touches(string $from, string $to, array $months): bool
    {
        foreach ($months as $month) {
            if ($month <= $to && substr($from, 0, 7).'-01' <= $month) {
                return true;
            }
        }

        return false;
    }

    /**
     * The caller's own member of the organization; a placeholder or a non-member is a plain 404.
     */
    private function ownMember(Request $request, Organization $organization): Member
    {
        $user = $request->user();
        assert($user instanceof User);

        $member = $this->permissionStore->getMember($organization, $user);
        if ($member === null || $member->role === Role::Placeholder->value) {
            throw (new ModelNotFoundException)->setModel(MemberDayOff::class);
        }

        return $member;
    }

    private function authorizeFull(Request $request, Organization $organization): void
    {
        $user = $request->user();
        assert($user instanceof User);

        if (! $this->access->forUser($organization, $user)->isFull()) {
            throw (new ModelNotFoundException)->setModel(MemberDayOff::class);
        }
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
     * The holidays of the member's calendar inside an inclusive range.
     *
     * @return array<string, true>
     */
    private function holidaySet(Organization $organization, Member $member, string $from, string $to): array
    {
        $set = [];
        DB::table('calendar_holidays')
            ->join('member_holiday_calendars', 'member_holiday_calendars.calendar_id', '=', 'calendar_holidays.calendar_id')
            ->where('member_holiday_calendars.organization_id', '=', $organization->getKey())
            ->where('calendar_holidays.organization_id', '=', $organization->getKey())
            ->where('member_holiday_calendars.member_id', '=', $member->getKey())
            ->whereBetween('calendar_holidays.date', [$from, $to])
            ->pluck('calendar_holidays.date')
            ->each(function (mixed $date) use (&$set): void {
                $set[substr((string) $date, 0, 10)] = true;
            });

        return $set;
    }

    /**
     * The ?year= parameter when it is a year between MIN_YEAR and MAX_YEAR, otherwise the current year.
     */
    private function year(Request $request, int $currentYear): int
    {
        $raw = $request->query('year');
        if (is_string($raw) && preg_match('/^\d{4}$/', $raw) === 1) {
            $year = (int) $raw;
            if ($year >= self::MIN_YEAR && $year <= self::MAX_YEAR) {
                return $year;
            }
        }

        return $currentYear;
    }

    /**
     * Today as a local date of the profitability timezone, the same one every period and month uses.
     */
    private function today(): string
    {
        return now()->toImmutable()->setTimezone($this->consumption->timezone())->format('Y-m-d');
    }

    /**
     * @param  array<string, true>  $holidaySet
     * @return array{id: string, starts_on: string, ends_on: string, working_days: int, from_hr?: bool}
     */
    private function dayOffRow(MemberDayOff $row, array $holidaySet): array
    {
        $from = $row->starts_on->format('Y-m-d');
        $to = $row->ends_on->format('Y-m-d');

        return [
            'id' => $row->getKey(),
            'starts_on' => $from,
            'ends_on' => $to,
            'working_days' => AbsenceResolver::countWeekdays($from, $to, $holidaySet),
            ...($this->hr->isActive() ? ['from_hr' => $row->from_hr] : []),
        ];
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function range(MemberAbsenceOverride $row): array
    {
        return [$row->starts_on->format('Y-m-d'), $row->ends_on->format('Y-m-d')];
    }

    /**
     * @param  list<array{0: string, 1: string}>  $ranges
     */
    private function covers(array $ranges, string $date): bool
    {
        foreach ($ranges as [$start, $end]) {
            if ($start <= $date && $date <= $end) {
                return true;
            }
        }

        return false;
    }

    private function noWorkingDays(): ValidationException
    {
        return ValidationException::withMessages([
            'starts_on' => [__('profitability.days_off.errors.no_working_days')],
        ]);
    }
}
