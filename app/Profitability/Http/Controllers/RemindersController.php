<?php

declare(strict_types=1);

namespace App\Profitability\Http\Controllers;

use App\Enums\Role;
use App\Models\Member;
use App\Models\Organization;
use App\Models\User;
use App\Profitability\Models\ReminderPreference;
use App\Profitability\Models\ReminderSetting;
use App\Profitability\Reminders\Reminder;
use App\Profitability\Reminders\ReminderService;
use App\Service\PermissionStore;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * The caller's own reminders (R-01) and which emails they want (R-06). No route names a person. A
 * placeholder or a non-member gets a plain 404.
 */
class RemindersController extends Controller
{
    public function __construct(
        private readonly PermissionStore $permissionStore,
        private readonly ReminderService $reminders,
    ) {}

    public function index(Request $request, Organization $organization): JsonResponse
    {
        $member = $this->ownMember($this->user($request), $organization);

        return new JsonResponse(['data' => array_map(
            static fn (Reminder $reminder): array => $reminder->toArray(),
            $this->reminders->for($organization, $member),
        )]);
    }

    public function emails(Request $request): JsonResponse
    {
        $user = $this->user($request);

        return $this->emailAnswer($user, ReminderPreference::of($user->getKey()));
    }

    public function updateEmails(Request $request): JsonResponse
    {
        /** @var array{weekly: bool, closing: bool} $input */
        $input = $request->validate(['weekly' => ['required', 'boolean'], 'closing' => ['required', 'boolean']]);
        $user = $this->user($request);

        ReminderPreference::query()->getConnection()->transaction(function () use ($user, $input): void {
            // Two saves at once: the second waits for the first instead of colliding on the unique user
            User::query()->whereKey($user->getKey())->lockForUpdate()->first();
            ReminderPreference::of($user->getKey())->forceFill([
                'weekly_email' => $input['weekly'],
                'closing_email' => $input['closing'],
            ])->save();
        });

        return $this->emailAnswer($user, ReminderPreference::of($user->getKey()));
    }

    private function emailAnswer(User $user, ReminderPreference $preference): JsonResponse
    {
        return new JsonResponse(['data' => [
            'weekly' => $preference->weekly_email,
            'closing' => $preference->closing_email,
            // Whether the current organization sends them at all (R-07)
            'enabled' => $user->current_team_id !== null && ReminderSetting::query()
                ->where('organization_id', '=', $user->current_team_id)
                ->whereNotNull('emails_enabled_at')
                ->exists(),
        ]]);
    }

    private function ownMember(User $user, Organization $organization): Member
    {
        $member = $this->permissionStore->getMember($organization, $user);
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
