<?php

declare(strict_types=1);

namespace App\Profitability\Allocation;

use App\Profitability\Models\ProjectAllocation;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Planned (assigned) seconds per member and month across all projects of an organization (D-01, D-04):
 * the "assigned" side of the allocation check, the over-allocated notice of days-off writes and
 * Occupancy. One grouped read-only statement on project_allocations, never one query per member or month.
 *
 * Hours only: no cost or money column is read.
 */
class AllocationTotalsQuery
{
    /**
     * @param  list<string>  $months  any date inside each month (Y-m-d), usually the first
     * @param  list<string>|null  $memberIds  only these members; null for every member of the organization
     * @param  string|null  $exceptProjectId  leave this project out (its own cells are being edited)
     * @return array<string, array<string, int>> member id => month (Y-m-01) => assigned seconds; a missing pair means 0
     */
    public function assignedByMemberMonth(string $organizationId, array $months, ?array $memberIds = null, ?string $exceptProjectId = null): array
    {
        $monthKeys = [];
        foreach ($months as $month) {
            $date = CarbonImmutable::createFromFormat('!Y-m-d', substr($month, 0, 10), 'UTC')
                ?: throw new InvalidArgumentException('Invalid month: '.$month);
            $monthKeys[$date->startOfMonth()->format('Y-m-d')] = true;
        }
        if ($monthKeys === [] || $memberIds === []) {
            return [];
        }

        $query = ProjectAllocation::query()
            ->toBase()
            ->select(['member_id', 'month'])
            ->selectRaw('sum("planned_seconds") as assigned_seconds')
            ->where('organization_id', '=', $organizationId)
            ->whereIn('month', array_keys($monthKeys));
        if ($memberIds !== null) {
            $query->whereIn('member_id', $memberIds);
        }
        if ($exceptProjectId !== null) {
            $query->where('project_id', '!=', $exceptProjectId);
        }

        $result = [];
        foreach ($query->groupBy('member_id', 'month')->get() as $row) {
            /** @var object{member_id: string, month: string, assigned_seconds: int|float|string|null} $row */
            $result[(string) $row->member_id][substr((string) $row->month, 0, 10)] = (int) $row->assigned_seconds;
        }

        return $result;
    }
}
