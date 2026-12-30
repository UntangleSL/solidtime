<?php

declare(strict_types=1);

namespace App\Profitability\Reminders;

use App\Microsoft365\Graph\GraphAccessGuard;
use App\Microsoft365\Models\MicrosoftAccount;
use App\Microsoft365\Models\OutlookMeeting;
use App\Models\Member;
use App\Models\Organization;
use App\Profitability\Closing\ClosingCopy;
use App\Profitability\Closing\ClosingSettings;
use App\Profitability\Closing\MissingHours;
use App\Profitability\Closing\MonthState;
use App\Profitability\Closing\MyMonthsService;
use App\Profitability\Reporting\AvailabilityService;
use App\Profitability\Reporting\AvailableHoursCalculator;
use App\Profitability\Reporting\ConsumptionQuery;
use App\Profitability\Reporting\LoggedHoursQuery;
use Carbon\CarbonImmutable;

/**
 * What a person still has to do with their own time (R-02): hours missing last week, past meetings without
 * a project and ended months still open. Days of a month the person can no longer change are left out, and
 * people without minimum hours get nothing.
 *
 * Meetings come from the cache, so this never calls Microsoft, and are not read during impersonation.
 */
class PersonalReminders
{
    /** Half an hour missing in a week is not worth a reminder. */
    private const int TOLERANCE_SECONDS = 1800;

    public function __construct(
        private readonly AvailabilityService $availability,
        private readonly LoggedHoursQuery $logged,
        private readonly ClosingSettings $closing,
        private readonly MyMonthsService $months,
        private readonly ConsumptionQuery $consumption,
        private readonly GraphAccessGuard $graphAccess,
    ) {}

    /**
     * @return list<Reminder>
     */
    public function for(Organization $organization, Member $member): array
    {
        $today = $this->closing->today();
        [$monday, $sunday] = ReminderDates::lastWeek($today);
        $from = $this->firstOpenDay($organization, $member, $monday);

        return array_values(array_filter([
            $this->missingHours($organization, $member, $from, $sunday),
            $this->meetings($organization, $member, $from, ReminderDates::date($today)),
            ...$this->openMonths($organization, $member),
        ]));
    }

    /**
     * The ended month as an item, only while the person can still change it and hours are missing: the
     * content of the closing email (R-05).
     */
    public function closingMonth(Organization $organization, Member $member, string $month): ?Reminder
    {
        foreach ($this->months->overview($organization, $member)['data']['ended'] as $row) {
            if ($row['month'] === $month && $row['state'] === MonthState::Open->value
                && ($row['missing_seconds'] ?? 0) >= self::TOLERANCE_SECONDS) {
                return $this->month($month, $row['closes_on'], $row['missing_seconds']);
            }
        }

        return null;
    }

    private function missingHours(Organization $organization, Member $member, CarbonImmutable $from, CarbonImmutable $to): ?Reminder
    {
        if ($from > $to) {
            return null;
        }
        $memberId = $member->getKey();
        $available = $this->availability->rangeFor($organization, [$memberId], $from, $to)[$memberId]['available_seconds'] ?? null;
        if ($available === null || $available === 0) {
            return null;
        }
        $logged = array_sum($this->logged->byProjectForMember(
            $organization->getKey(),
            $memberId,
            $from,
            $to,
            now()->toImmutable(),
            $this->logged->absenceProjectIds($organization),
        ));
        $missing = MissingHours::seconds($available, $logged) ?? 0;
        if ($missing < self::TOLERANCE_SECONDS) {
            return null;
        }

        return ReminderCopy::make(Reminder::MISSING_HOURS, url('calendar').'?date='.$from->format('Y-m-d'), [
            'h' => ClosingCopy::hours($missing),
            'from' => ClosingCopy::date($from->format('Y-m-d')),
            'to' => ClosingCopy::date($to->format('Y-m-d')),
        ]);
    }

    private function meetings(Organization $organization, Member $member, CarbonImmutable $from, CarbonImmutable $today): ?Reminder
    {
        if ($this->graphAccess->blocked()) {
            return null;
        }
        $account = MicrosoftAccount::query()->where('user_id', '=', $member->user_id)->first();
        if ($account === null || $account->calendarAccessState() === 'not_connected') {
            return null;
        }
        $workWeeks = $this->availability->workWeeks($organization, [$member->getKey()])[$member->getKey()] ?? [];
        if (AvailableHoursCalculator::hasNoMinimum($workWeeks, $today, $today)) {
            return null;
        }

        $count = OutlookMeeting::query()
            ->where('user_id', '=', $member->user_id)
            ->where('starts_at', '>=', CarbonImmutable::parse($from->format('Y-m-d'), $this->consumption->timezone())->utc()->format('Y-m-d H:i:s'))
            ->where('ends_at', '<', now()->utc()->format('Y-m-d H:i:s'))
            ->whereNull('dismissed_at')
            ->whereNull('gone_at')
            ->notOfIgnoredSeries()
            ->notConverted()
            ->count();
        if ($count === 0) {
            return null;
        }

        return ReminderCopy::make(Reminder::MEETINGS, url('calendar').'?date='.$from->format('Y-m-d'), [
            'from' => ClosingCopy::date($from->format('Y-m-d')),
        ], $count);
    }

    /**
     * @return list<Reminder>
     */
    private function openMonths(Organization $organization, Member $member): array
    {
        $items = [];
        foreach ($this->months->overview($organization, $member)['data']['ended'] as $row) {
            // Nothing expected and nothing logged: the person was not here yet
            $isEmpty = ($row['available_seconds'] ?? 0) === 0 && $row['logged_seconds'] === 0;
            if ($row['state'] === MonthState::Open->value && ! $row['no_minimum'] && ! $isEmpty) {
                $items[] = $this->month($row['month'], $row['closes_on'], $row['missing_seconds'] ?? 0);
            }
        }

        return $items;
    }

    private function month(string $month, string $closesOn, int $missingSeconds): Reminder
    {
        return ReminderCopy::make(Reminder::MONTH, route('dashboard'), [
            'month' => ClosingCopy::month($month),
            'date' => ClosingCopy::date($closesOn),
            'h' => ClosingCopy::hours($missingSeconds),
        ], null, $missingSeconds >= self::TOLERANCE_SECONDS ? 'detail_missing' : 'detail');
    }

    /**
     * $from, or the 1st of the next month when the person can no longer change the month of $from.
     */
    private function firstOpenDay(Organization $organization, Member $member, CarbonImmutable $from): CarbonImmutable
    {
        $month = $from->format('Y-m-01');
        $state = $this->closing->stateFor($organization->getKey(), $member->getKey(), $month);

        return $state === null || $state === MonthState::Open
            ? $from
            : ReminderDates::date($month)->addMonthNoOverflow();
    }
}
