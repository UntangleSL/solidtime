<?php

declare(strict_types=1);

namespace App\Profitability\Http\Controllers;

use App\Enums\Role;
use App\Models\Member;
use App\Models\Organization;
use App\Models\Project;
use App\Models\User;
use App\Profitability\Access\ProfitabilityAccess;
use App\Profitability\Allocation\AllocationService;
use App\Profitability\Allocation\AllocationTotalsQuery;
use App\Profitability\Allocation\PlannedHoursResolver;
use App\Profitability\Http\Requests\AllocationRequest;
use App\Profitability\Models\ProjectAllocation;
use App\Profitability\Models\ProjectContract;
use App\Profitability\Periods\PeriodMaterializer;
use App\Profitability\Reporting\AvailabilityService;
use App\Profitability\Reporting\ConsumptionQuery;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Illuminate\Support\Collection;
use stdClass;

/**
 * The people allocated to one project and their planned hours per calendar month (PEOP-01, PEOP-02,
 * D-01, D-02, D-03, D-14, D-15): the API behind the project page's "Team assignments" card.
 *
 * Who may read and write: the project managers of the project, Owner and Admin (canEditAllocations).
 * Anyone else (an account manager who is not also project manager, a core Manager, an employee, a
 * placeholder), a project of another organization and an unknown id get the same plain 404, checked
 * before the body is validated (no 422 oracle). Archived projects and projects without contract terms
 * can be allocated; allocating never adds a project member (D-15).
 *
 * GET ?from=YYYY-MM (missing, malformed or outside 2000-2100: the current month in the module's
 * timezone) returns six months from `from`:
 * - people: everyone with at least one allocation on the project in any month, with this project's
 *   seconds for the window months (absent = none);
 * - candidates: every non-placeholder member with their available seconds (null without a working week),
 *   whether the month has days without minimum hours and so no ceiling (O-02, O-03), and the bare total allocated on other projects per month, never which projects (T-09-20);
 * - planned: the project's planned seconds per month, stored or projected (PlannedHoursResolver), null
 *   without a plan. Reading materializes the contract's periods through today first, as the summary does.
 *
 * PUT saves the changed cells and removals through AllocationService (locked, all-or-nothing) and
 * answers 204, or 422 keyed per cell. Hours only: no money key is ever returned.
 */
class ProjectAllocationsController extends Controller
{
    /** Months shown by the card. */
    public const int WINDOW_MONTHS = 6;

    public function __construct(
        private readonly ProfitabilityAccess $access,
        private readonly ConsumptionQuery $consumption,
        private readonly PeriodMaterializer $materializer,
        private readonly PlannedHoursResolver $planned,
        private readonly AvailabilityService $availability,
        private readonly AllocationTotalsQuery $totals,
        private readonly AllocationService $allocations,
    ) {}

    public function show(Request $request, Organization $organization, string $project): JsonResponse
    {
        $model = $this->editableProject($request, $organization, $project);

        $localToday = $this->today();
        $currentMonth = $localToday->startOfMonth();
        $from = $this->fromParameter($request->query('from')) ?? $currentMonth;

        /** @var ProjectContract|null $contract */
        $contract = ProjectContract::query()
            ->where('organization_id', '=', $organization->getKey())
            ->where('project_id', '=', $model->getKey())
            ->first();
        if ($contract !== null) {
            $this->materializer->ensureThrough($contract, $localToday);
        }

        /** @var list<string> $months */
        $months = [];
        for ($i = 0; $i < self::WINDOW_MONTHS; $i++) {
            $months[] = $from->addMonths($i)->format('Y-m-d');
        }

        /** @var list<string> $allocatedIds */
        $allocatedIds = array_values(ProjectAllocation::query()
            ->where('organization_id', '=', $organization->getKey())
            ->where('project_id', '=', $model->getKey())
            ->distinct()
            ->pluck('member_id')
            ->map(fn (mixed $id): string => (string) $id)
            ->all());

        /** @var array<string, array<string, int>> $windowSeconds */
        $windowSeconds = [];
        ProjectAllocation::query()
            ->where('organization_id', '=', $organization->getKey())
            ->where('project_id', '=', $model->getKey())
            ->whereIn('month', $months)
            ->orderBy('month')
            ->get(['member_id', 'month', 'planned_seconds'])
            ->each(function (ProjectAllocation $row) use (&$windowSeconds): void {
                $windowSeconds[$row->member_id][$row->month->format('Y-m-d')] = $row->planned_seconds;
            });

        /** @var Collection<int, Member> $members */
        $members = Member::query()
            ->whereBelongsTo($organization, 'organization')
            ->with('user')
            ->get();

        $people = [];
        foreach ($members as $member) {
            if (! in_array($member->getKey(), $allocatedIds, true)) {
                continue;
            }
            $seconds = $windowSeconds[$member->getKey()] ?? [];
            $people[] = [
                'member_id' => $member->getKey(),
                'name' => $member->user->name,
                'is_placeholder' => $member->role === Role::Placeholder->value,
                'months' => $seconds === [] ? new stdClass : $seconds,
            ];
        }
        usort($people, fn (array $a, array $b): int => [mb_strtolower($a['name']), $a['member_id']] <=> [mb_strtolower($b['name']), $b['member_id']]);

        $candidateMembers = $members->filter(fn (Member $member): bool => $member->role !== Role::Placeholder->value);
        /** @var list<string> $candidateIds */
        $candidateIds = array_values($candidateMembers->map(fn (Member $member): string => $member->getKey())->all());
        $workWeeks = $this->availability->workWeeks($organization, $candidateIds);
        $available = $this->availability->monthsFor($organization, $candidateIds, $months, $workWeeks);
        $noMinimum = $this->availability->noMinimumMonths($organization, $candidateIds, $months, $workWeeks);
        $elsewhere = $this->totals->assignedByMemberMonth($organization->getKey(), $months, $candidateIds, $model->getKey());

        $candidates = [];
        foreach ($candidateMembers as $member) {
            $memberId = $member->getKey();
            $byMonth = [];
            foreach ($months as $month) {
                $byMonth[$month] = [
                    'available_seconds' => $available[$memberId][$month] ?? null,
                    'no_minimum' => $noMinimum[$memberId][$month] ?? false,
                    'assigned_elsewhere_seconds' => $elsewhere[$memberId][$month] ?? 0,
                ];
            }
            $candidates[] = [
                'member_id' => $memberId,
                'name' => $member->user->name,
                'months' => $byMonth,
            ];
        }
        usort($candidates, fn (array $a, array $b): int => [mb_strtolower($a['name']), $a['member_id']] <=> [mb_strtolower($b['name']), $b['member_id']]);

        return new JsonResponse([
            'data' => [
                'can_edit' => true,
                'people' => $people,
                'candidates' => $candidates,
                'planned' => $this->planned->forProject($model, $months),
            ],
            'meta' => [
                'from' => $from->format('Y-m'),
                'months' => $months,
                'current_month' => $currentMonth->format('Y-m-d'),
                'today' => $localToday->format('Y-m-d'),
            ],
        ]);
    }

    public function update(Request $request, Organization $organization, string $project): Response
    {
        $model = $this->editableProject($request, $organization, $project);

        // Only now, inside the caller's scope, does the body count (no 422 oracle for outsiders)
        $body = app(AllocationRequest::class);

        $this->allocations->save($organization, $model, $body->cells(), $body->removedMemberIds(), $this->today());

        return response()->noContent();
    }

    /**
     * The route project inside the organization, when the caller may edit its allocations; otherwise the
     * same plain 404 for every case (outside the scope, another organization, unknown id).
     */
    private function editableProject(Request $request, Organization $organization, string $project): Project
    {
        $user = $request->user();
        assert($user instanceof User);

        $scope = $this->access->forUser($organization, $user);
        if (! $scope->hasAnyAccess()) {
            throw (new ModelNotFoundException)->setModel(Project::class, [$project]);
        }

        /** @var Project $model */
        $model = Project::query()
            ->whereBelongsTo($organization, 'organization')
            ->whereKey($project)
            ->firstOrFail();
        if (! $scope->canEditAllocations($model)) {
            throw (new ModelNotFoundException)->setModel(Project::class, [$project]);
        }

        return $model;
    }

    /**
     * Today in the module's timezone (Europe/Madrid), at midnight.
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
