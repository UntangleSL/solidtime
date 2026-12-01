<?php

declare(strict_types=1);

namespace App\Profitability\Reporting;

use App\Enums\Role;
use App\Models\Member;
use App\Models\Organization;
use App\Profitability\Allocation\AllocationTotalsQuery;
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
 * - logged_seconds is null for months after the current month in the profitability timezone (the view
 *   omits the line instead of showing "Logged 0 h").
 * - Listed: every non-placeholder member, plus placeholders with an allocation or logged time in the
 *   window; sorted by lower-cased name, then id.
 * - KPI of the first month: available = sum of the known available hours; assigned = sum; free = sum,
 *   over people with a working week, of max(available - assigned, 0), so an over-allocated person never
 *   hides another person's free hours; over_count = people with a working week assigned above available.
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
    ) {}

    /**
     * @param  non-empty-list<string>  $months  first days of the window's months (Y-m-01), oldest first
     * @return array{
     *     people: list<array{member_id: string, name: string, is_placeholder: bool, months: list<array{month: string, available_seconds: int|null, assigned_seconds: int, logged_seconds: int|null}>}>,
     *     kpi: array{available_seconds: int, assigned_seconds: int, free_seconds: int, over_count: int}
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

        $available = $this->availability->monthsFor($organization, $memberIds, $months);
        $assigned = $this->allocationTotals->assignedByMemberMonth($organization->getKey(), $months);
        $logged = $this->logged->byMemberMonth(
            $organization->getKey(),
            $windowFrom,
            $windowTo,
            $now,
            $this->logged->absenceProjectIds($organization),
        );

        $people = [];
        foreach ($members as $member) {
            $memberId = $member->getKey();
            $isPlaceholder = $member->role === Role::Placeholder->value;

            $rows = [];
            $hasActivity = false;
            foreach ($months as $month) {
                $assignedSeconds = $assigned[$memberId][$month] ?? 0;
                $loggedSeconds = $month > $currentMonth ? null : ($logged[$memberId][$month] ?? 0);
                if ($assignedSeconds > 0 || ($logged[$memberId][$month] ?? 0) > 0) {
                    $hasActivity = true;
                }
                $rows[] = [
                    'month' => $month,
                    'available_seconds' => $available[$memberId][$month] ?? null,
                    'assigned_seconds' => $assignedSeconds,
                    'logged_seconds' => $loggedSeconds,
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

        return ['people' => $people, 'kpi' => $this->kpi($people)];
    }

    /**
     * The KPI strip of the first month of the window.
     *
     * @param  list<array{member_id: string, name: string, is_placeholder: bool, months: list<array{month: string, available_seconds: int|null, assigned_seconds: int, logged_seconds: int|null}>}>  $people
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
            if ($first['assigned_seconds'] > $first['available_seconds']) {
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
     * A Y-m-d month key as a plain local date.
     */
    private function month(string $value): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('!Y-m-d', $value, $this->consumption->timezone())
            ?: throw new InvalidArgumentException('Invalid month: '.$value);
    }
}
