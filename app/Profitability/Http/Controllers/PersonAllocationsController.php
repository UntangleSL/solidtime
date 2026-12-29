<?php

declare(strict_types=1);

namespace App\Profitability\Http\Controllers;

use App\Enums\Role;
use App\Models\Member;
use App\Models\Organization;
use App\Models\Project;
use App\Models\User;
use App\Profitability\Access\AccessScope;
use App\Profitability\Access\ProfitabilityAccess;
use App\Profitability\Allocation\AllocationService;
use App\Profitability\Allocation\AllocationTotalsQuery;
use App\Profitability\Http\Requests\PersonAllocationRequest;
use App\Profitability\Models\ProjectAllocation;
use App\Profitability\Reporting\AvailabilityService;
use App\Profitability\Reporting\ConsumptionQuery;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Illuminate\Support\Collection;
use stdClass;

/**
 * One person's planned hours per project and calendar month (PEOP-01, PEOP-02, PEOP-05, D-03, D-04, D-09,
 * D-12, D-14, D-15, D-16): the API behind the panel the Occupancy tab opens when a person's name is
 * clicked (owner request 2026-12-03).
 *
 * Who may read and write: whoever may view Occupancy (D-09: Owner, Admin and every project manager).
 * Anyone else (an account manager who manages no project, a core Manager, an employee), and a target
 * member that is a placeholder, of another organization or unknown, get the same plain 404 for the same
 * model and id (no oracle), checked before the body is read.
 *
 * GET ?from=YYYY-MM (missing, malformed or outside 2000-2100: the current month in the module's
 * timezone) returns six months from `from`:
 * - months: the person's available seconds (null without a working week, D-12), whether the month has days
 *   without minimum hours and so no ceiling (O-02, O-03), and their total assigned seconds on every project
 *   per month;
 * - projects: every project the caller can view (canViewProject) on which the person has hours in a window
 *   month or in any month from the current month on, with can_edit = canEditAllocations;
 * - other_months (DC-1, T-09-20): the hours on projects the caller cannot view, summed per window month,
 *   never named nor identified; always empty for Owner and Admin;
 * - assignable_projects: every project the caller may allocate that is not yet a row, archived ones
 *   included and listed after the active ones (D-15, DC-4).
 *
 * PUT checks, before the body is validated, that every project id the raw body names (as a uuid) is a
 * project of the organization the caller may edit; any other uuid is a plain 404 and nothing is written.
 * A value that is not a uuid names no project and is left to PersonAllocationRequest (422). The save
 * itself is AllocationService::saveForMember (the per-person lock of D-16, past months read-only, the
 * over-allocation rule against the month total after the whole save, DC-2, all-or-nothing) and answers
 * 204, or 422 keyed per cell. Hours only: no money key is ever returned.
 */
class PersonAllocationsController extends Controller
{
    /** Months shown by the panel, the same window as Occupancy. */
    public const int WINDOW_MONTHS = 6;

    private const string UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

    public function __construct(
        private readonly ProfitabilityAccess $access,
        private readonly ConsumptionQuery $consumption,
        private readonly AvailabilityService $availability,
        private readonly AllocationTotalsQuery $totals,
        private readonly AllocationService $allocations,
    ) {}

    public function show(Request $request, Organization $organization, string $memberId): JsonResponse
    {
        [$scope, $member] = $this->gate($request, $organization, $memberId);

        $localToday = $this->today();
        $currentMonth = $localToday->startOfMonth();
        $currentKey = $currentMonth->format('Y-m-d');
        $from = $this->fromParameter($request->query('from')) ?? $currentMonth;

        /** @var list<string> $months */
        $months = [];
        for ($i = 0; $i < self::WINDOW_MONTHS; $i++) {
            $months[] = $from->addMonths($i)->format('Y-m-d');
        }

        // DC-3: the projects with hours of the person in a window month or from the current month on
        /** @var array<string, array<string, int>> $windowSeconds project id => month => seconds */
        $windowSeconds = [];
        $allocatedIds = [];
        ProjectAllocation::query()
            ->where('organization_id', '=', $organization->getKey())
            ->where('member_id', '=', $member->getKey())
            ->where(function (Builder $query) use ($months, $currentKey): void {
                $query->whereIn('month', $months)->orWhere('month', '>=', $currentKey);
            })
            ->orderBy('month')
            ->get(['project_id', 'month', 'planned_seconds'])
            ->each(function (ProjectAllocation $row) use (&$windowSeconds, &$allocatedIds, $months): void {
                $allocatedIds[$row->project_id] = true;
                $month = $row->month->format('Y-m-d');
                if (in_array($month, $months, true)) {
                    $windowSeconds[$row->project_id][$month] = $row->planned_seconds;
                }
            });

        /** @var Collection<int, Project> $allocated */
        $allocated = Project::query()
            ->whereBelongsTo($organization, 'organization')
            ->whereIn('id', array_keys($allocatedIds))
            ->with('client')
            ->get();

        $projects = [];
        $listedIds = [];
        /** @var array<string, int> $other */
        $other = [];
        foreach ($allocated as $project) {
            $seconds = $windowSeconds[$project->getKey()] ?? [];
            if (! $scope->canViewProject($project)) {
                // DC-1: a project the caller cannot view is never named, only summed
                foreach ($seconds as $month => $value) {
                    $other[$month] = ($other[$month] ?? 0) + $value;
                }

                continue;
            }
            $listedIds[$project->getKey()] = true;
            $projects[] = $this->projectFields($project) + [
                'can_edit' => $scope->canEditAllocations($project),
                'months' => $seconds === [] ? new stdClass : $seconds,
            ];
        }
        usort($projects, fn (array $a, array $b): int => [mb_strtolower($a['name']), $a['project_id']] <=> [mb_strtolower($b['name']), $b['project_id']]);
        ksort($other);

        $workWeeks = $this->availability->workWeeks($organization, [$member->getKey()]);
        $available = $this->availability->monthsFor($organization, [$member->getKey()], $months, $workWeeks);
        $noMinimum = $this->availability->noMinimumMonths($organization, [$member->getKey()], $months, $workWeeks);
        $assigned = $this->totals->assignedByMemberMonth($organization->getKey(), $months, [$member->getKey()]);
        $byMonth = [];
        foreach ($months as $month) {
            $byMonth[$month] = [
                'available_seconds' => $available[$member->getKey()][$month] ?? null,
                'no_minimum' => $noMinimum[$member->getKey()][$month] ?? false,
                'assigned_seconds' => $assigned[$member->getKey()][$month] ?? 0,
            ];
        }

        return new JsonResponse([
            'data' => [
                'member_id' => $member->getKey(),
                'name' => $member->user->name,
                'months' => $byMonth,
                'projects' => $projects,
                'other_months' => $other === [] ? new stdClass : $other,
                'assignable_projects' => $this->assignableProjects($organization, $scope, $listedIds),
            ],
            'meta' => [
                'from' => $from->format('Y-m'),
                'months' => $months,
                'current_month' => $currentKey,
                'today' => $localToday->format('Y-m-d'),
            ],
        ]);
    }

    public function update(Request $request, Organization $organization, string $memberId): Response
    {
        [$scope, $member] = $this->gate($request, $organization, $memberId);

        // Every project the raw body names must be editable by the caller, before the body is validated
        $this->assertEditableProjects($request, $organization, $scope);

        // Only now, inside the caller's scope, does the body count (no 422 oracle for outsiders)
        $body = app(PersonAllocationRequest::class);

        $this->allocations->saveForMember($organization, $member, $body->cells(), $body->removedProjectIds(), $this->today());

        return response()->noContent();
    }

    /**
     * The caller's scope and the route member, when the caller may view Occupancy and the member is a
     * non-placeholder member of the organization; otherwise the same plain 404 for every case.
     *
     * @return array{AccessScope, Member}
     */
    private function gate(Request $request, Organization $organization, string $memberId): array
    {
        $user = $request->user();
        assert($user instanceof User);

        $scope = $this->access->forUser($organization, $user);
        if (! $scope->canViewOccupancy()) {
            throw (new ModelNotFoundException)->setModel(Member::class, [$memberId]);
        }

        /** @var Member|null $member */
        $member = Member::query()
            ->whereBelongsTo($organization, 'organization')
            ->whereKey($memberId)
            ->with('user')
            ->first();
        if ($member === null || $member->role === Role::Placeholder->value) {
            throw (new ModelNotFoundException)->setModel(Member::class, [$memberId]);
        }

        return [$scope, $member];
    }

    /**
     * 404 when a uuid named in cells[*].project_id or removed_project_ids[*] is not a project of the
     * organization the caller may edit (unknown, foreign or not editable). Values that are not uuid strings
     * name no project and are left to the form request.
     */
    private function assertEditableProjects(Request $request, Organization $organization, AccessScope $scope): void
    {
        $named = [];
        $cells = $request->input('cells');
        if (is_array($cells)) {
            foreach ($cells as $cell) {
                if (is_array($cell)) {
                    $named[] = $cell['project_id'] ?? null;
                }
            }
        }
        $removed = $request->input('removed_project_ids');
        if (is_array($removed)) {
            foreach ($removed as $projectId) {
                $named[] = $projectId;
            }
        }

        $ids = [];
        foreach ($named as $value) {
            if (is_string($value) && preg_match(self::UUID_PATTERN, $value) === 1) {
                $ids[mb_strtolower($value)] = true;
            }
        }
        if ($ids === []) {
            return;
        }

        /** @var Collection<string, Project> $projects */
        $projects = Project::query()
            ->whereBelongsTo($organization, 'organization')
            ->whereIn('id', array_keys($ids))
            ->get()
            ->keyBy(fn (Project $project): string => $project->getKey());
        foreach (array_keys($ids) as $id) {
            $project = $projects->get($id);
            if ($project === null || ! $scope->canEditAllocations($project)) {
                throw (new ModelNotFoundException)->setModel(Project::class, [$id]);
            }
        }
    }

    /**
     * Every project of the organization the caller may allocate that is not already a row, archived ones
     * included (D-15, DC-4): active first, then archived, each by lower-cased name then id.
     *
     * @param  array<string, true>  $listedIds
     * @return list<array{project_id: string, name: string, color: string, client_name: string|null, is_archived: bool}>
     */
    private function assignableProjects(Organization $organization, AccessScope $scope, array $listedIds): array
    {
        $query = Project::query()
            ->whereBelongsTo($organization, 'organization')
            ->with('client');
        if (! $scope->isFull()) {
            $managed = $scope->managedProjectIds();
            if ($managed === []) {
                return [];
            }
            $query->whereIn('id', $managed);
        }

        $result = [];
        foreach ($query->get() as $project) {
            if (isset($listedIds[$project->getKey()]) || ! $scope->canEditAllocations($project)) {
                continue;
            }
            $result[] = $this->projectFields($project);
        }
        usort($result, fn (array $a, array $b): int => [$a['is_archived'], mb_strtolower($a['name']), $a['project_id']] <=> [$b['is_archived'], mb_strtolower($b['name']), $b['project_id']]);

        return $result;
    }

    /**
     * @return array{project_id: string, name: string, color: string, client_name: string|null, is_archived: bool}
     */
    private function projectFields(Project $project): array
    {
        return [
            'project_id' => $project->getKey(),
            'name' => $project->name,
            'color' => $project->color,
            'client_name' => $project->client?->name,
            'is_archived' => $project->archived_at !== null,
        ];
    }

    /**
     * Today in the module's timezone (Europe/Madrid), at midnight (as ProjectAllocationsController).
     */
    private function today(): CarbonImmutable
    {
        return now()->setTimezone($this->consumption->timezone())->toImmutable()->startOfDay();
    }

    /**
     * The first month of the window from ?from=YYYY-MM, or null when missing, malformed or out of range.
     */
    private function fromParameter(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || preg_match('/^(\d{4})-(\d{2})$/', $value, $match) !== 1) {
            return null;
        }
        $year = (int) $match[1];
        $month = (int) $match[2];
        if ($year < 2000 || $year > 2100 || $month < 1 || $month > 12) {
            return null;
        }

        return CarbonImmutable::create($year, $month, 1, 0, 0, 0, 'UTC');
    }
}
