<?php

declare(strict_types=1);

namespace App\Profitability\Absence;

use App\Profitability\Enums\AbsenceOverrideKind;
use App\Profitability\Models\MemberAbsenceOverride;
use App\Profitability\Models\MemberDayOff;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Loads the absence inputs of many members of one organization for a local date range (D-05, D-07):
 * the holidays of each member's calendar inside the range, the member's day-off ranges and the "works"
 * and "extra day off" override ranges that overlap the range. Ranges come back as stored (unclipped),
 * dates as Y-m-d. Exactly three queries for any non-empty member list.
 *
 * Inputs only: the rule that turns them into absent days lives in AbsenceResolver (09-02). Every query is
 * set-based and scoped by organization: the loader never queries per member and never writes.
 */
class AbsenceLoader
{
    /**
     * @param  list<string>  $memberIds
     * @return array<string, array{holidays: array<string, true>, days_off: list<array{0: string, 1: string}>, works: list<array{0: string, 1: string}>, extra: list<array{0: string, 1: string}>}>
     */
    public function forMembers(string $organizationId, array $memberIds, CarbonImmutable $from, CarbonImmutable $to): array
    {
        if ($memberIds === []) {
            return [];
        }

        $fromDate = $from->toDateString();
        $toDate = $to->toDateString();

        $result = [];
        foreach ($memberIds as $memberId) {
            $result[$memberId] = ['holidays' => [], 'days_off' => [], 'works' => [], 'extra' => []];
        }

        // Holidays reach a member only through the calendar linked to them (member_holiday_calendars)
        $holidays = DB::table('calendar_holidays')
            ->join('member_holiday_calendars', 'member_holiday_calendars.calendar_id', '=', 'calendar_holidays.calendar_id')
            ->where('member_holiday_calendars.organization_id', '=', $organizationId)
            ->where('calendar_holidays.organization_id', '=', $organizationId)
            ->whereIn('member_holiday_calendars.member_id', $memberIds)
            ->whereBetween('calendar_holidays.date', [$fromDate, $toDate])
            ->select(['member_holiday_calendars.member_id', 'calendar_holidays.date'])
            ->get();
        foreach ($holidays as $holiday) {
            $memberId = (string) $holiday->member_id;
            if (isset($result[$memberId])) {
                $result[$memberId]['holidays'][$this->dateString($holiday->date)] = true;
            }
        }

        $daysOff = MemberDayOff::query()
            ->where('organization_id', '=', $organizationId)
            ->whereIn('member_id', $memberIds)
            ->where('starts_on', '<=', $toDate)
            ->where('ends_on', '>=', $fromDate)
            ->orderBy('starts_on')
            ->orderBy('ends_on')
            ->toBase()
            ->get(['member_id', 'starts_on', 'ends_on']);
        foreach ($daysOff as $dayOff) {
            $memberId = (string) $dayOff->member_id;
            if (isset($result[$memberId])) {
                $result[$memberId]['days_off'][] = [$this->dateString($dayOff->starts_on), $this->dateString($dayOff->ends_on)];
            }
        }

        // One query for both override kinds: works makes days working, day_off adds extra absence
        $overrides = MemberAbsenceOverride::query()
            ->where('organization_id', '=', $organizationId)
            ->whereIn('member_id', $memberIds)
            ->where('starts_on', '<=', $toDate)
            ->where('ends_on', '>=', $fromDate)
            ->orderBy('starts_on')
            ->orderBy('ends_on')
            ->toBase()
            ->get(['member_id', 'kind', 'starts_on', 'ends_on']);
        foreach ($overrides as $override) {
            $memberId = (string) $override->member_id;
            if (! isset($result[$memberId])) {
                continue;
            }
            $range = [$this->dateString($override->starts_on), $this->dateString($override->ends_on)];
            if ($override->kind === AbsenceOverrideKind::Works->value) {
                $result[$memberId]['works'][] = $range;
            } elseif ($override->kind === AbsenceOverrideKind::DayOff->value) {
                $result[$memberId]['extra'][] = $range;
            }
        }

        return $result;
    }

    /**
     * PostgreSQL returns a date column as "Y-m-d"; keep only the date part whatever the driver returns.
     */
    private function dateString(mixed $value): string
    {
        return substr((string) $value, 0, 10);
    }
}
