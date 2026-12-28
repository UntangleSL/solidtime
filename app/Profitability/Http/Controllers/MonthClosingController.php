<?php

declare(strict_types=1);

namespace App\Profitability\Http\Controllers;

use App\Enums\Role;
use App\Models\Member;
use App\Models\Organization;
use App\Models\User;
use App\Profitability\Closing\ClosedMonthGuard;
use App\Profitability\Closing\MyMonthsService;
use App\Service\PermissionStore;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;

/**
 * The caller's own months (D-03, D-06, P-05): list them with their missing hours, look at one, close it
 * early and reopen it. The rules live in MyMonthsService.
 *
 * Any non-placeholder member of the organization. No route names a person: the member is always the
 * caller's own membership (PermissionStore), so nobody can read, close or reopen somebody else's month.
 * A placeholder or a non-member gets the same plain 404 as an unknown month.
 *
 * `meta.locks_apply` is false for Owner and Admin: closing marks their month as done, but they can still
 * change its time.
 */
class MonthClosingController extends Controller
{
    public function __construct(
        private readonly PermissionStore $permissionStore,
        private readonly MyMonthsService $months,
        private readonly ClosedMonthGuard $guard,
    ) {}

    public function index(Request $request, Organization $organization): JsonResponse
    {
        $member = $this->ownMember($request, $organization);
        $overview = $this->months->overview($organization, $member);

        return new JsonResponse([
            'data' => $overview['data'],
            'meta' => [...$overview['meta'], 'locks_apply' => $this->locksApply($request, $organization)],
        ]);
    }

    /**
     * @param  string  $month  YYYY-MM
     */
    public function show(Request $request, Organization $organization, string $month): JsonResponse
    {
        $member = $this->ownMember($request, $organization);
        $detail = $this->months->detail($organization, $member, $month.'-01');

        return new JsonResponse([
            'data' => $detail['data'],
            'meta' => [...$detail['meta'], 'locks_apply' => $this->locksApply($request, $organization)],
        ]);
    }

    /**
     * @param  string  $month  YYYY-MM
     */
    public function close(Request $request, Organization $organization, string $month): Response
    {
        $member = $this->ownMember($request, $organization);
        $this->months->close($organization, $member, $this->user($request), $month.'-01');

        return response()->noContent();
    }

    /**
     * @param  string  $month  YYYY-MM
     */
    public function reopen(Request $request, Organization $organization, string $month): Response
    {
        $member = $this->ownMember($request, $organization);
        $this->months->reopen($organization, $member, $month.'-01');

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

    private function locksApply(Request $request, Organization $organization): bool
    {
        return ! $this->guard->isExempt($organization, $this->user($request));
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        assert($user instanceof User);

        return $user;
    }
}
