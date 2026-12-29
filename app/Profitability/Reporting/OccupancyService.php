<?php

declare(strict_types=1);

namespace App\Profitability\Reporting;

use App\Enums\Role;
use App\Models\Member;
use App\Models\Organization;
use App\Profitability\Allocation\AllocationTotalsQuery;
use App\Profitability\Closing\ClosingSettings;
use App\Profitability\Closing\MissingHours;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use InvalidArgumentException;

/**
 * Occupancy per person and month (PEOP-05, D-09, UI-SPEC Surface 2): for each month of the window, the
 * person's available hours (AvailabilityService, the one pipeline: working week minus holidays and days
 * off), assigned hours (allocations on every project of the organization) and logged hours
 * (LoggedHoursQuery: work time on projects, absence projects excluded, D-14/A7).
 *
 * - available_seconds is null for a month without a working week in force (D-12).
 * - no_minimum is true for a month with days without minimum hours (O-02, O-03): the whole month without
 *   them has no available, free or missing hours either; a mixed month keeps those of its ordinary days.
 * - logged_seconds is null for months after the current month in the profitability timezone (the view
 *   omits the line instead of showing "Logged 0 h").
 * - Listed: every non-placeholder member, plus placeholders with an allocation or logged time in the
 *   window; sorted by lower-cased name, then id.
 * - KPI of the first month: available = sum of the known available hours; assigned = sum; free = sum,
 *   over people with a working week, of max(available - assigned, 0), so an over-allocated person never
 *   hides another person's free hours; over_count = people with a working week assigned above available,
 *   never in a month with days without minimum hours.
 * - missing_seconds (D-06, UI-D32) is set only for ended months the locks apply to and never for a
 *   placeholder; null otherwise and without a working week.
 * - month_states is the calendar's state per month (null without a lock), whatever any person closed.
 * - team, per month: available, assigned, free and missing cover the current members with available hours
 *   above zero, so the share is a weighted average (UI-D39); the two totals cover everybody listed,
 *   former members included.
 *
 * Hours only and no per-project breakdown (UI-D18): a project manager reads this for everybody and must
 * not learn the names of projects they do not manage. No cost is read. Set-based: a constant number of
 * queries whatever the number of people or months. The caller gates access (canViewOccupancy()).
 */
class OccupancyService
{
    public function __construct(
        private readonly AvailabilityService $availability,
        private readonly AllocationTotalsQuery $allocationTotals,
        private readonly LoggedHoursQuery $logged,
        private readonly ConsumptionQuery $consumption,
        private readonly ClosingSettings $closing,
    ) {}

    /**
     * @param  non-empty-list<string>  $months  first days of the window's months (Y-m-01), oldest first
     * @return array{
     *     people: list<array{member_id: string, name: string, is_placeholder: bool, months: list<array{month: string, available_seconds: int|null, no_minimum: bool, assigned_seconds: int, logged_seconds: int|null, missing_seconds: int|null}>}>,
     *     kpi: array{available_seconds: int, assigned_seconds: int, free_seconds: int, over_count: int},
     *     month_states: array<string, string|null>,
     *     team: list<array{month: string, available_seconds: int, assigned_seconds: int, free_seconds: int, missing_seconds: int|null, total_assigned_seconds: int, total_logged_seconds: int|null}>
     * }
     */
    public function forWindow(Organization $organization, array $months, CarbonImmutable $now): array
    {
        $currentMonth = $now->setTimezone($this->consumption->timezone())->startOfMonth()->format('Y-m-d');
        $windowFrom = $this->month($months[0]);
        $windowTo = $this->month($months[count($months) - 1])->endOfMonth()->startOfDay();

        /** @var Collection<int, Member> $members */
        $members = Member::query()
            ->whereBelongsTo($organization, 'organization')
            ->with('user')
            ->get();

        /** @var list<string> $memberIds */
        $memberIds = $members->map(fn (Member $member): string => $member->getKey())->values()->all();

        $workWeeks = $this->availability->workWeeks($organization, $memberIds);
        $available = $this->availability->monthsFor($organization, $memberIds, $months, $workWeeks);
        $noMinimum = $this->availability->noMinimumMonths($organization, $memberIds, $months, $workWeeks);
        $assigned = $this->allocationTotals->assignedByMemberMonth($organization->getKey(), $months);
        $logged = $this->logged->byMemberMonth(
            $organization->getKey(),
            $windowFrom,
            $windowTo,
            $now,
            $this->logged->absenceProjectIds($organization),
        );

        // One calendar read for the whole window
        $calendar = $this->closing->calendarFor($organization->getKey());
        $today = $this->closing->today();
        $monthStates = [];
        foreach ($months as $month) {
            $monthStates[$month] = $calendar->state($month, $today)?->value;
        }

        $people = [];
        foreach ($members as $member) {
            $memberId = $member->getKey();
            $isPlaceholder = $member->role === Role::Placeholder->value;

            $rows = [];
            $hasActivity = false;
            foreach ($months as $month) {
                $assignedSeconds = $assigned[$memberId][$month] ?? 0;
                $availableSeconds = $available[$memberId][$month] ?? null;
                $loggedSeconds = $month > $currentMonth ? null : ($logged[$memberId][$month] ?? 0);
                // Missing hours: an ended month a lock applies to, never a former member's (UI-D32)
                $missingSeconds = $month < $currentMonth && $monthStates[$month] !== null && ! $isPlaceholder
                    ? MissingHours::seconds($availableSeconds, $logged[$memberId][$month] ?? 0)
                    : null;
                if ($assignedSeconds > 0 || ($logged[$memberId][$month] ?? 0) > 0) {
                    $hasActivity = true;
                }
                $rows[] = [
                    'month' => $month,
                    'available_seconds' => $availableSeconds,
                    'no_minimum' => $noMinimum[$memberId][$month] ?? false,
                    'assigned_seconds' => $assignedSeconds,
                    'logged_seconds' => $loggedSeconds,
                    'missing_seconds' => $missingSeconds,
                ];
            }

            if ($isPlaceholder && ! $hasActivity) {
                continue;
            }

            $people[] = [
                'member_id' => $memberId,
                'name' => $member->user->name,
                'is_placeholder' => $isPlaceholder,
                'months' => $rows,
            ];
        }

        usort($people, fn (array $a, array $b): int => [mb_strtolower($a['name']), $a['member_id']] <=> [mb_strtolower($b['name']), $b['member_id']]);

        return [
            'people' => $people,
            'kpi' => $this->kpi($people),
            'month_states' => $monthStates,
            'team' => $this->team($people, $months, $currentMonth),
        ];
    }

    /**
     * The KPI strip of the first month of the window.
     *
     * @param  list<array{member_id: string, name: string, is_placeholder: bool, months: list<array{month: string, available_seconds: int|null, no_minimum: bool, assigned_seconds: int, logged_seconds: int|null, missing_seconds: int|null}>}>  $people
     * @return array{available_seconds: int, assigned_seconds: int, free_seconds: int, over_count: int}
     */
    private function kpi(array $people): array
    {
        $available = 0;
        $assigned = 0;
        $free = 0;
        $over = 0;
        foreach ($people as $person) {
            $first = $person['months'][0] ?? null;
            if ($first === null) {
                continue;
            }
            $assigned += $first['assigned_seconds'];
            if ($first['available_seconds'] === null) {
                continue;
            }
            $available += $first['available_seconds'];
            $free += max($first['available_seconds'] - $first['assigned_seconds'], 0);
            if (! $first['no_minimum'] && $first['assigned_seconds'] > $first['available_seconds']) {
                $over++;
            }
        }

        return [
            'available_seconds' => $available,
            'assigned_seconds' => $assigned,
            'free_seconds' => $free,
            'over_count' => $over,
        ];
    }

    /**
     * The Team row (UI-D39), one entry per month of the window. Each person's months are in window order.
     *
     * @param  list<array{member_id: string, name: string, is_placeholder: bool, months: list<array{month: string, available_seconds: int|null, no_minimum: bool, assigned_seconds: int, logged_seconds: int|null, missing_seconds: int|null}>}>  $people
     * @param  non-empty-list<string>  $months
     * @return list<array{month: string, available_seconds: int, assigned_seconds: int, free_seconds: int, missing_seconds: int|null, total_assigned_seconds: int, total_logged_seconds: int|null}>
     */
    private function team(array $people, array $months, string $currentMonth): array
    {
        $team = [];
        foreach ($months as $index => $month) {
            $available = 0;
            $assigned = 0;
            $free = 0;
            $missing = null;
            $totalAssigned = 0;
            $totalLogged = $month > $currentMonth ? null : 0;
            foreach ($people as $person) {
                $row = $person['months'][$index] ?? null;
                if ($row === null) {
                    continue;
                }
                $totalAssigned += $row['assigned_seconds'];
                if ($totalLogged !== null) {
                    $totalLogged += $row['logged_seconds'] ?? 0;
                }
                if ($person['is_placeholder'] || $row['available_seconds'] === null || $row['available_seconds'] <= 0) {
                    continue;
                }
                $available += $row['available_seconds'];
                $assigned += $row['assigned_seconds'];
                $free += max($row['available_seconds'] - $row['assigned_seconds'], 0);
                if ($row['missing_seconds'] !== null) {
                    $missing = ($missing ?? 0) + $row['missing_seconds'];
                }
            }

            $team[] = [
                'month' => $month,
                'available_seconds' => $available,
                'assigned_seconds' => $assigned,
                'free_seconds' => $free,
                'missing_seconds' => $missing,
                'total_assigned_seconds' => $totalAssigned,
                'total_logged_seconds' => $totalLogged,
            ];
        }

        return $team;
    }

    /**
     * A Y-m-d month key as a plain local date.
     */
    private function month(string $value): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('!Y-m-d', $value, $this->consumption->timezone())
            ?: throw new InvalidArgumentException('Invalid month: '.$value);
    }
}
