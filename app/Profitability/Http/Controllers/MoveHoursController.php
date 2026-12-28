<?php

declare(strict_types=1);

namespace App\Profitability\Http\Controllers;

use App\Enums\Role;
use App\Models\Member;
use App\Models\Organization;
use App\Models\User;
use App\Profitability\Closing\MoveHoursService;
use App\Profitability\Http\Requests\MoveHoursRequest;
use App\Service\PermissionStore;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;

/**
 * "Move hours" (P-03, P-06): the entries of one of the caller's own months with the projects they can go to,
 * and the move itself. The rules live in MoveHoursService.
 *
 * Any non-placeholder member of the organization. No route names a person: the member is always the
 * caller's own membership (PermissionStore), so nobody can read or move somebody else's time, Owner and
 * Admin included (they use the normal editor). A placeholder or a non-member gets the same plain 404 as a
 * month without a lock or in the future, and both are decided before the body is validated.
 */
class MoveHoursController extends Controller
{
    public function __construct(
        private readonly PermissionStore $permissionStore,
        private readonly MoveHoursService $moves,
    ) {}

    /**
     * @param  string  $month  YYYY-MM
     */
    public function entries(Request $request, Organization $organization, string $month): JsonResponse
    {
        $member = $this->ownMember($request, $organization);

        return new JsonResponse($this->moves->entries($organization, $member, $this->user($request), $month.'-01'));
    }

    /**
     * @param  string  $month  YYYY-MM
     */
    public function move(Request $request, Organization $organization, string $month): Response
    {
        $member = $this->ownMember($request, $organization);
        $this->moves->assertStarted($organization, $month.'-01');

        // Only now, with the caller's own member and the month resolved, does the body count
        $body = app(MoveHoursRequest::class);
        $this->moves->move(
            $organization,
            $member,
            $this->user($request),
            $month.'-01',
            $body->entryIds(),
            $body->projectId(),
            $body->taskId(),
            $body->seconds(),
        );

        return response()->noContent();
    }

    private function ownMember(Request $request, Organization $organization): Member
    {
        $member = $this->permissionStore->getMember($organization, $this->user($request));
        if ($member === null || $member->role === Role::Placeholder->value) {
            throw (new ModelNotFoundException)->setModel(Organization::class);
        }

        return $member;
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        assert($user instanceof User);

        return $user;
    }
}
