<?php

declare(strict_types=1);

namespace App\Profitability\Http\Controllers;

use App\Models\Organization;
use App\Models\Project;
use App\Models\User;
use App\Profitability\Access\AccessScope;
use App\Profitability\Access\ProfitabilityAccess;
use App\Profitability\Closing\ProjectMonthReviewService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * The API behind the project page's "Month review" block (WORK-05, P-04, UI-D35, UI-D36).
 *
 * Who may read: the project managers of the project, Owner and Admin (canEditAllocations), the audience of
 * the "Team assignments" card. Anyone else, a project of another organization and an unknown id get the
 * same plain 404. Read only: the manager asks the person, this block changes nothing.
 *
 * GET ?month=YYYY-MM answers that month; a missing, malformed, out of range or future value answers the
 * default month. Hours only: no money key is ever returned.
 */
class ProjectMonthReviewController extends Controller
{
    public function __construct(
        private readonly ProfitabilityAccess $access,
        private readonly ProjectMonthReviewService $review,
    ) {}

    public function show(Request $request, Organization $organization, string $project): JsonResponse
    {
        $user = $request->user();
        assert($user instanceof User);
        $scope = $this->access->forUser($organization, $user);
        $model = $this->editableProject($scope, $organization, $project);

        return new JsonResponse($this->review->forMonth(
            $organization,
            $model,
            $this->monthParameter($request->query('month')),
            $scope,
        ));
    }

    /**
     * The route project inside the organization, when the caller may edit its allocations; otherwise the
     * same plain 404 for every case (outside the scope, another organization, unknown id).
     */
    private function editableProject(AccessScope $scope, Organization $organization, string $project): Project
    {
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
     * ?month=YYYY-MM as YYYY-MM-01, or null when missing, malformed or out of range.
     */
    private function monthParameter(mixed $value): ?string
    {
        if (! is_string($value) || preg_match('/^(\d{4})-(\d{2})$/D', $value, $match) !== 1) {
            return null;
        }
        $year = (int) $match[1];
        $month = (int) $match[2];
        if ($year < 2000 || $year > 2100 || $month < 1 || $month > 12) {
            return null;
        }

        return $value.'-01';
    }
}
