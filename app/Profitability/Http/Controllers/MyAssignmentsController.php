<?php

declare(strict_types=1);

namespace App\Profitability\Http\Controllers;

use App\Enums\Role;
use App\Models\Organization;
use App\Models\User;
use App\Profitability\Models\ProjectAllocation;
use App\Profitability\Reporting\AvailabilityService;
use App\Profitability\Reporting\ConsumptionQuery;
use App\Profitability\Reporting\LoggedHoursQuery;
use App\Service\PermissionStore;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * The caller's own assignments this month (PEOP-06, D-10): for the current month in the profitability
 * timezone, every project with hours allocated to the caller (name, colour, assigned and logged hours)
 * and the caller's days off this month (holidays not counted, D-14/A8). For pace (D-01, O-06) it also
 * carries the caller's available hours and working days, whole and up to yesterday, the hours logged on
 * projects without an assignment and the available hours not assigned to any project. The client derives
 * the remaining hours. no_minimum says the caller has days without minimum hours this month: nothing is
 * missing then, and available hours are null when it is the whole month (O-02).
 *
 * Any non-placeholder member of the organization; the member is always the caller's own membership
 * (PermissionStore), never an id from the request, so nobody can read someone else's rows. A placeholder
 * or a non-member gets the same plain 404 as an unknown organization. Hours only: no money is read.
 *
 * Logged = work time on the project, absence projects excluded (D-14/A7), in the current month.
 */
class MyAssignmentsController extends Controller
{
    public function __construct(
        private readonly PermissionStore $permissionStore,
        private readonly ConsumptionQuery $consumption,
        private readonly LoggedHoursQuery $logged,
        private readonly AvailabilityService $availability,
    ) {}

    public function show(Request $request, Organization $organization): JsonResponse
    {
        $user = $request->user();
        assert($user instanceof User);
        $member = $this->permissionStore->getMember($organization, $user);
        if ($member === null || $member->role === Role::Placeholder->value) {
            throw (new ModelNotFoundException)->setModel(Organization::class);
        }
        $memberId = $member->getKey();

        $now = now()->toImmutable();
        $today = $now->setTimezone($this->consumption->timezone())->startOfDay();
        $monthStart = $today->startOfMonth();
        $monthEnd = $today->endOfMonth()->startOfDay();
        $month = $monthStart->format('Y-m-d');

        // Only allocations on projects of this organization, joined for the name and colour
        $allocations = ProjectAllocation::query()
            ->toBase()
            ->join('projects', 'projects.id', '=', 'project_allocations.project_id')
            ->where('project_allocations.organization_id', '=', $organization->getKey())
            ->where('projects.organization_id', '=', $organization->getKey())
            ->where('project_allocations.member_id', '=', $memberId)
            ->where('project_allocations.month', '=', $month)
            ->where('project_allocations.planned_seconds', '>', 0)
            ->get(['project_allocations.project_id', 'project_allocations.planned_seconds', 'projects.name', 'projects.color']);

        // Always read, also without assignments: time on other projects is reported too
        $logged = $this->logged->byProjectForMember(
            $organization->getKey(),
            $memberId,
            $monthStart,
            $monthEnd,
            $now,
            $this->logged->absenceProjectIds($organization),
        );

        $projects = [];
        foreach ($allocations as $row) {
            /** @var object{project_id: string, planned_seconds: int|string, name: string, color: string} $row */
            $projectId = (string) $row->project_id;
            $projects[] = [
                'project_id' => $projectId,
                'name' => $row->name,
                'color' => $row->color,
                'assigned_seconds' => (int) $row->planned_seconds,
                'logged_seconds' => $logged[$projectId] ?? 0,
            ];
        }

        usort($projects, fn (array $a, array $b): int => [$b['assigned_seconds'], mb_strtolower($a['name']), $a['project_id']]
            <=> [$a['assigned_seconds'], mb_strtolower($b['name']), $b['project_id']]);

        $progress = $this->availability->monthProgress($organization, [$memberId], $today)[$memberId];
        $available = $progress['available_seconds'];
        $assigned = array_sum(array_column($projects, 'assigned_seconds'));
        $otherLogged = array_sum(array_diff_key($logged, array_flip(array_column($projects, 'project_id'))));

        return new JsonResponse([
            'data' => [
                'month' => $month,
                'projects' => $projects,
                'days_off_count' => $this->availability->daysOffCount($organization, $memberId, $monthStart, $monthEnd),
                'available_seconds' => $available,
                'no_minimum' => $progress['no_minimum'],
                'elapsed_seconds' => $progress['elapsed_seconds'],
                'working_days' => $progress['working_days'],
                'elapsed_working_days' => $progress['elapsed_working_days'],
                'other_logged_seconds' => $otherLogged,
                'unassigned_seconds' => $available === null ? null : max(0, $available - $assigned),
            ],
            'meta' => [
                'current_month' => $month,
                'today' => $today->format('Y-m-d'),
            ],
        ]);
    }
}
