<?php

declare(strict_types=1);

namespace App\Profitability\Http\Middleware;

use App\Enums\Role;
use App\Models\Organization;
use App\Models\User;
use App\Service\PermissionStore;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * Shares the `workPlanning` prop with every Inertia page (D-10, UI-D23).
 *
 * Every member reads their own assignments, closes their own months and manages their own days off,
 * including members without any Profitability scope. That copy and those URLs travel here, in a prop of their own, so the
 * `profitability` prop stays exactly `['enabled' => false]` for them (Phase 8 invariant).
 *
 * - No signed-in user, no current organization, no membership or a placeholder member: exactly
 *   `['enabled' => false]`, nothing else.
 * - Every other member, on every page: `enabled` and `urls` (their own assignments, days off and months).
 * - On the Dashboard (the "My assignments" card) and on the profitability page (Owner/Admin open the
 *   days-off dialog from Settings): also `labels` with only the `my_assignments` and `days_off` groups.
 * - On the Notifications page and the profile (Phase 11): `labels` with only the `reminders` group.
 *
 * Only flags, the member's own URLs and copy go in: never a figure, never another user's id, never a
 * money key.
 *
 * It lives in a web-group middleware, not in the provider boot(): Octane flushes the Inertia shared
 * props before every request, so anything shared at boot time would disappear after the first one
 * (or, worse, carry one user's URLs into another's request). The closure is lazy: pages that are not
 * Inertia responses never resolve the membership.
 */
class ShareWorkPlanningInertiaData
{
    /**
     * The label groups of the Dashboard and the profitability page.
     */
    private const array LABEL_GROUPS = ['my_assignments', 'days_off'];

    public function __construct(private readonly PermissionStore $permissionStore) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        Inertia::share('workPlanning', function () use ($request): array {
            $user = Auth::guard('web')->user();
            if (! $user instanceof User || $user->current_team_id === null) {
                return ['enabled' => false];
            }

            /** @var Organization|null $organization */
            $organization = Organization::query()->whereKey($user->current_team_id)->first();
            if ($organization === null) {
                return ['enabled' => false];
            }

            $member = $this->permissionStore->getMember($organization, $user);
            if ($member === null || $member->role === Role::Placeholder->value) {
                return ['enabled' => false];
            }

            $organizationUrl = url('profitability/organizations/'.$organization->getKey());
            $data = [
                'enabled' => true,
                'urls' => [
                    'my_assignments' => $organizationUrl.'/me/assignments',
                    'days_off' => $organizationUrl.'/me/days-off',
                    'my_months' => $organizationUrl.'/me/months',
                    'reminders' => $organizationUrl.'/me/reminders',
                    'reminders_page' => url('notifications'),
                    'reminder_emails' => url('profitability/me/reminder-emails'),
                ],
                'nav' => $this->translate('profitability.reminders.nav', 'Notifications'),
            ];

            if ($request->routeIs('dashboard') || $request->routeIs('profitability')) {
                $data['labels'] = $this->labels(self::LABEL_GROUPS);
            } elseif ($request->routeIs('profitability.reminders') || $request->routeIs('profile.show')) {
                $data['labels'] = $this->labels(['reminders']);
            }

            return $data;
        });

        return $next($request);
    }

    /**
     * The given groups of `profitability.*`, resolved for the current locale.
     * The key set comes from the English file (the Spanish mirror has the same keys, enforced by
     * ProfitabilityLangTest).
     *
     * @param  list<string>  $names
     * @return array<string, mixed>
     */
    private function labels(array $names): array
    {
        $english = trans('profitability', [], 'en');
        if (! is_array($english)) {
            return [];
        }

        $groups = array_intersect_key($english, array_flip($names));

        return $this->resolve($groups, 'profitability');
    }

    /**
     * @param  array<array-key, mixed>  $node
     * @return array<string, mixed>
     */
    private function resolve(array $node, string $prefix): array
    {
        $labels = [];
        foreach ($node as $key => $value) {
            $path = $prefix.'.'.$key;
            $labels[(string) $key] = is_array($value)
                ? $this->resolve($value, $path)
                : $this->translate($path, is_string($value) ? $value : '');
        }

        return $labels;
    }

    private function translate(string $key, string $fallback): string
    {
        $value = __($key);

        return is_string($value) ? $value : $fallback;
    }
}
