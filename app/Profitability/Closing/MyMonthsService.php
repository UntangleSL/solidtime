<?php

declare(strict_types=1);

namespace App\Profitability\Closing;

use App\Enums\TimeEntryType;
use App\Models\Member;
use App\Models\Organization;
use App\Models\TimeEntry;
use App\Models\User;
use App\Profitability\Models\MemberMonthClosure;
use App\Profitability\Reporting\AvailabilityService;
use App\Profitability\Reporting\ConsumptionQuery;
use App\Profitability\Reporting\LoggedHoursQuery;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * One person's months (D-03, D-06, P-05): which ones they can still act on, their available, logged and
 * missing hours, closing early and reopening. Called by MonthClosingController for the caller's own
 * member only; callers pass a member already resolved inside the organization.
 *
 * Months are strings YYYY-MM-01. Figures always cover the whole month. Closing writes one closure row and
 * never a time entry: missing hours stay a calculated figure (P-01). Hours only, no money is read.
 *
 * @phpstan-type MonthRow array{month: string, state: string, closes_on: string, review_ends_on: string, available_seconds: int|null, logged_seconds: int, missing_seconds: int|null}
 * @phpstan-type EntryRow array{id: string, date: string, description: string, seconds: int}
 * @phpstan-type MonthsMeta array{current_month: string, today: string}
 */
class MyMonthsService
{
    private const string LOCK_PREFIX = 'closing:';

    public function __construct(
        private readonly ClosingSettings $settings,
        private readonly AvailabilityService $availability,
        private readonly LoggedHoursQuery $logged,
        private readonly ConsumptionQuery $consumption,
    ) {}

    /**
     * The ended months that are not final (those the person can still close or reopen first, then those in
     * review, newest first) and the current month, null when no lock applies to it.
     *
     * @return array{data: array{ended: list<MonthRow>, current: MonthRow|null}, meta: MonthsMeta}
     */
    public function overview(Organization $organization, Member $member): array
    {
        $calendar = $this->settings->calendarFor($organization->getKey());
        $today = $this->settings->today();
        $currentMonth = self::currentMonth($today);

        $endedMonths = $calendar->endedMonthsInPlay($currentMonth, $today);
        $months = $calendar->appliesTo($currentMonth) ? [$currentMonth, ...$endedMonths] : $endedMonths;
        $rows = $this->rows($organization, $member, $calendar, $today, $months);

        $unclosed = [];
        $inReview = [];
        foreach ($endedMonths as $month) {
            if ($rows[$month]['state'] === MonthState::Review->value) {
                $inReview[] = $rows[$month];
            } else {
                $unclosed[] = $rows[$month];
            }
        }

        return [
            'data' => [
                'ended' => [...$unclosed, ...$inReview],
                'current' => $rows[$currentMonth] ?? null,
            ],
            'meta' => ['current_month' => $currentMonth, 'today' => $today],
        ];
    }

    /**
     * One month with what the person should see before closing it.
     *
     * @return array{data: array{month: string, state: string, closes_on: string, review_ends_on: string, available_seconds: int|null, logged_seconds: int, missing_seconds: int|null, without_project: array{seconds: int, entries: list<EntryRow>}, working_days_left: int, timer_running: bool}, meta: MonthsMeta}
     *
     * @throws ModelNotFoundException<MemberMonthClosure> for a month without a lock or in the future
     */
    public function detail(Organization $organization, Member $member, string $month): array
    {
        $calendar = $this->settings->calendarFor($organization->getKey());
        $today = $this->settings->today();
        $currentMonth = self::currentMonth($today);
        $this->assertStarted($calendar, $month, $currentMonth);

        $entries = $this->entriesWithoutProject($organization, $member, $month);

        return [
            'data' => [
                ...$this->rows($organization, $member, $calendar, $today, [$month])[$month],
                'without_project' => [
                    'seconds' => array_sum(array_column($entries, 'seconds')),
                    'entries' => $entries,
                ],
                'working_days_left' => $month === $currentMonth
                    ? $this->workingDaysAfter($organization, $member->getKey(), $today)
                    : 0,
                'timer_running' => $this->hasRunningTimer($organization, $member, $month),
            ],
            'meta' => ['current_month' => $currentMonth, 'today' => $today],
        ];
    }

    /**
     * The person closes the month early. Closing a month that is already closed changes nothing.
     *
     * @throws ModelNotFoundException<MemberMonthClosure> for a month without a lock or in the future
     * @throws ValidationException after the deadline, or while a timer started in the month is running
     */
    public function close(Organization $organization, Member $member, User $actor, string $month): void
    {
        DB::transaction(function () use ($organization, $member, $actor, $month): void {
            self::lock($member->getKey());

            if ($this->changeableState($organization, $member, $month) === MonthState::Closed) {
                return;
            }
            if ($this->hasRunningTimer($organization, $member, $month)) {
                throw ValidationException::withMessages([
                    'month' => [ClosingCopy::text('profitability.my_assignments.close.timer_running')],
                ]);
            }

            $closure = new MemberMonthClosure([
                'member_id' => $member->getKey(),
                'month' => $month,
                'closed_at' => now(),
                'closed_by_user_id' => $actor->getKey(),
            ]);
            $closure->forceFill(['organization_id' => $organization->getKey()])->save();
        });
    }

    /**
     * The person reopens a month they closed. Reopening an open month changes nothing.
     *
     * @throws ModelNotFoundException<MemberMonthClosure> for a month without a lock or in the future
     * @throws ValidationException after the deadline
     */
    public function reopen(Organization $organization, Member $member, string $month): void
    {
        DB::transaction(function () use ($organization, $member, $month): void {
            self::lock($member->getKey());

            if ($this->changeableState($organization, $member, $month) === MonthState::Open) {
                return;
            }

            MemberMonthClosure::query()
                ->where('organization_id', '=', $organization->getKey())
                ->where('member_id', '=', $member->getKey())
                ->where('month', '=', $month)
                ->delete();
        });
    }

    /**
     * Open or Closed: the states the person can still change. Derived inside the writing transaction.
     *
     * @throws ModelNotFoundException<MemberMonthClosure>
     * @throws ValidationException
     */
    private function changeableState(Organization $organization, Member $member, string $month): MonthState
    {
        $calendar = $this->settings->calendarFor($organization->getKey());
        $today = $this->settings->today();
        $this->assertStarted($calendar, $month, self::currentMonth($today));

        $state = $calendar->state($month, $today, $this->settings->isClosedByPerson($member->getKey(), $month));
        if ($state !== MonthState::Open && $state !== MonthState::Closed) {
            throw ValidationException::withMessages([
                'month' => [ClosingCopy::text('profitability.my_assignments.close.errors.deadline', [
                    'month' => ClosingCopy::month($month),
                    'date' => ClosingCopy::date($calendar->closesOn($month)),
                ])],
            ]);
        }

        return $state;
    }

    /**
     * Only a month that has started and that locks apply to exists here.
     *
     * @throws ModelNotFoundException<MemberMonthClosure>
     */
    private function assertStarted(ClosingCalendar $calendar, string $month, string $currentMonth): void
    {
        if (! $calendar->appliesTo($month) || $month > $currentMonth) {
            throw (new ModelNotFoundException)->setModel(MemberMonthClosure::class);
        }
    }

    /**
     * One row per month, keyed by month, with one availability and one logged query for all of them.
     *
     * @param  list<string>  $months  months the calendar applies to
     * @return array<string, MonthRow>
     */
    private function rows(Organization $organization, Member $member, ClosingCalendar $calendar, string $today, array $months): array
    {
        if ($months === []) {
            return [];
        }
        $memberId = $member->getKey();

        $closed = MemberMonthClosure::query()
            ->where('organization_id', '=', $organization->getKey())
            ->where('member_id', '=', $memberId)
            ->whereIn('month', $months)
            ->get(['month'])
            ->map(static fn (MemberMonthClosure $closure): string => $closure->month->format('Y-m-d'))
            ->all();
        $available = $this->availability->monthsFor($organization, [$memberId], $months)[$memberId] ?? [];
        $logged = $this->logged->byMemberMonth(
            $organization->getKey(),
            self::date(min($months)),
            self::date(max($months))->endOfMonth(),
            now()->toImmutable(),
            $this->logged->absenceProjectIds($organization),
        )[$memberId] ?? [];

        $rows = [];
        foreach ($months as $month) {
            $state = $calendar->state($month, $today, in_array($month, $closed, true));
            if ($state === null) {
                continue;
            }
            $availableSeconds = $available[$month] ?? null;
            $loggedSeconds = $logged[$month] ?? 0;
            $rows[$month] = [
                'month' => $month,
                'state' => $state->value,
                'closes_on' => $calendar->closesOn($month),
                'review_ends_on' => $calendar->reviewEndsOn($month),
                'available_seconds' => $availableSeconds,
                'logged_seconds' => $loggedSeconds,
                'missing_seconds' => MissingHours::seconds($availableSeconds, $loggedSeconds),
            ];
        }

        return $rows;
    }

    /**
     * The person's finished work entries of the month that have no project, oldest first: they count as
     * missing until they have one (O-02).
     *
     * @return list<EntryRow>
     */
    private function entriesWithoutProject(Organization $organization, Member $member, string $month): array
    {
        $timezone = $this->consumption->timezone();

        $rows = $this->monthEntries($organization, $member, $month)
            ->where('type', '=', TimeEntryType::Work->value)
            ->whereNull('project_id')
            ->whereNotNull('end')
            ->orderBy('start')
            ->orderBy('id')
            ->get(['id', 'description', 'start', 'end'])
            ->map(static fn (TimeEntry $entry): array => [
                'id' => $entry->id,
                'date' => $entry->start->toImmutable()->setTimezone($timezone)->format('Y-m-d'),
                'description' => $entry->description,
                'seconds' => $entry->end === null ? 0 : max(0, $entry->end->getTimestamp() - $entry->start->getTimestamp()),
            ])
            ->all();

        return array_values($rows);
    }

    /**
     * A timer started in another month does not matter (O-10).
     */
    private function hasRunningTimer(Organization $organization, Member $member, string $month): bool
    {
        return $this->monthEntries($organization, $member, $month)->whereNull('end')->exists();
    }

    /**
     * The person's entries that belong to the month: those that start in it, in local time.
     *
     * @return Builder<TimeEntry>
     */
    private function monthEntries(Organization $organization, Member $member, string $month): Builder
    {
        $from = CarbonImmutable::parse($month, $this->consumption->timezone())->startOfDay();

        return TimeEntry::query()
            ->where('organization_id', '=', $organization->getKey())
            ->where('member_id', '=', $member->getKey())
            ->where('start', '>=', $from->utc()->format('Y-m-d H:i:s'))
            ->where('start', '<', $from->addMonthNoOverflow()->utc()->format('Y-m-d H:i:s'));
    }

    /**
     * The person's working days left in the current month, today not included: weekdays with a working
     * week above 0 h and no holiday or day off. Asked one day at a time, only for the month detail.
     */
    private function workingDaysAfter(Organization $organization, string $memberId, string $today): int
    {
        $end = self::date($today)->endOfMonth();

        $count = 0;
        for ($day = self::date($today)->addDay(); $day <= $end; $day = $day->addDay()) {
            if ($day->isWeekend()) {
                continue;
            }
            $available = $this->availability->rangeFor($organization, [$memberId], $day, $day)[$memberId]['available_seconds'] ?? null;
            if ($available !== null && $available > 0) {
                $count++;
            }
        }

        return $count;
    }

    private static function currentMonth(string $today): string
    {
        return substr($today, 0, 7).'-01';
    }

    /**
     * A Y-m-d string as midnight UTC: months and days here are plain calendar dates.
     */
    private static function date(string $value): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('!Y-m-d', $value, 'UTC')
            ?: throw new InvalidArgumentException('Invalid date.');
    }

    /**
     * One writer per person at a time: the state check and the write cannot interleave.
     */
    private static function lock(string $memberId): void
    {
        DB::select('select pg_advisory_xact_lock(hashtext(?))', [self::LOCK_PREFIX.$memberId]);
    }
}
