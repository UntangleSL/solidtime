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
 * and the caller's days off this month (holidays not counted, D-14/A8). The client derives the remaining
 * hours.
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

        $logged = $allocations->isEmpty() ? [] : $this->logged->byProjectForMember(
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

        return new JsonResponse([
            'data' => [
                'month' => $month,
                'projects' => $projects,
                'days_off_count' => $this->availability->daysOffCount($organization, $memberId, $monthStart, $monthEnd),
            ],
            'meta' => [
                'current_month' => $month,
                'today' => $today->format('Y-m-d'),
            ],
        ]);
    }
}
