<?php

declare(strict_types=1);

namespace App\Profitability\Http\Controllers;

use App\Models\Organization;
use App\Models\User;
use App\Profitability\Access\ProfitabilityAccess;
use App\Profitability\Mail\ReminderMail;
use App\Profitability\Models\ReminderSetting;
use App\Profitability\Reminders\ReminderService;
use App\Service\PermissionStore;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * The reminder emails of the organization (R-07): on or off, and a test that only the caller receives.
 * Owner and Admin only; every other caller gets a plain 404 before anything is read.
 */
class ReminderSettingsController extends Controller
{
    /** Mailers that accept an email and never deliver it. */
    private const array SILENT_MAILERS = ['log', 'array'];

    public function __construct(
        private readonly ProfitabilityAccess $access,
        private readonly PermissionStore $permissionStore,
        private readonly ReminderService $reminders,
    ) {}

    public function show(Request $request, Organization $organization): JsonResponse
    {
        $this->authorizeFull($request, $organization);

        return $this->answer($organization);
    }

    public function update(Request $request, Organization $organization): JsonResponse
    {
        $this->authorizeFull($request, $organization);
        $enabled = $request->validate(['enabled' => ['required', 'boolean']])['enabled'];

        DB::transaction(function () use ($organization, $enabled): void {
            DB::select('select pg_advisory_xact_lock(hashtext(?))', ['reminder-settings:'.$organization->getKey()]);
            $setting = $this->setting($organization)
                ?? (new ReminderSetting)->forceFill(['organization_id' => $organization->getKey()]);
            $setting->forceFill(['emails_enabled_at' => $enabled ? ($setting->emails_enabled_at ?? now()) : null])->save();
        });

        return $this->answer($organization);
    }

    /**
     * Sends the Monday summary to the caller now, whatever the switches say. 503 when it can not leave.
     */
    public function test(Request $request, Organization $organization): JsonResponse
    {
        $user = $this->authorizeFull($request, $organization);
        $member = $this->permissionStore->getMember($organization, $user);
        assert($member !== null);

        try {
            if (in_array(config('mail.default'), self::SILENT_MAILERS, true)) {
                return new JsonResponse(['reason' => 'mail'], 503);
            }
            Mail::to($user->email)->send(new ReminderMail(ReminderMail::WEEKLY, $this->reminders->for($organization, $member)));
        } catch (Throwable $exception) {
            // The class only: the message can hold the address or the mail account
            Log::warning('Reminder test email failed', ['exception' => $exception::class]);

            return new JsonResponse(['reason' => 'mail'], 503);
        }

        return new JsonResponse(['data' => ['email' => $user->email]]);
    }

    private function answer(Organization $organization): JsonResponse
    {
        return new JsonResponse(['data' => [
            'enabled_at' => $this->setting($organization)?->emails_enabled_at?->toIso8601ZuluString(),
        ]]);
    }

    private function setting(Organization $organization): ?ReminderSetting
    {
        return ReminderSetting::query()->where('organization_id', '=', $organization->getKey())->first();
    }

    private function authorizeFull(Request $request, Organization $organization): User
    {
        $user = $request->user();
        assert($user instanceof User);

        if (! $this->access->forUser($organization, $user)->isFull()) {
            throw (new ModelNotFoundException)->setModel(Organization::class);
        }

        return $user;
    }
}
