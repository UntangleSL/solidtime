<?php

declare(strict_types=1);

namespace App\Profitability\Http\Controllers;

use App\Models\Organization;
use App\Models\User;
use App\Profitability\Access\ProfitabilityAccess;
use App\Profitability\Closing\ClosingCalendar;
use App\Profitability\Closing\ClosingSettings;
use App\Profitability\Http\Requests\ClosingSettingsRequest;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;

/**
 * The "Month closing" settings (P-07, UI-D41, UI-D42): read and save how long people have to close a month,
 * how long the review lasts and the first month that closes. The rules live in ClosingCalendar and
 * ClosingSettings.
 *
 * Owner and Admin only (isFull()); every other caller gets a plain 404, decided before the body is
 * validated.
 */
class ClosingSettingsController extends Controller
{
    public function __construct(
        private readonly ProfitabilityAccess $access,
        private readonly ClosingSettings $settings,
    ) {}

    /**
     * The lengths of the current month, the first month, the months it can be moved to, and the state and
     * dates of every locked month that is not final, oldest first. The client previews a change from these.
     */
    public function show(Request $request, Organization $organization): JsonResponse
    {
        $this->authorizeFull($request, $organization);

        $calendar = $this->settings->calendarFor((string) $organization->getKey());
        $today = $this->settings->today();
        $currentMonth = substr($today, 0, 7).'-01';
        $lengths = $calendar->lengthsFor($currentMonth);

        return new JsonResponse([
            'data' => [
                'close_days' => $lengths['close_days'],
                'review_days' => $lengths['review_days'],
                'first_month' => $calendar->firstLockedMonth(),
                'first_month_fixed' => $calendar->isFirstMonthFixed($today),
                'selectable_months' => $calendar->selectableFirstMonths($currentMonth, $today),
                'months' => $this->monthsInPlay($calendar, $currentMonth, $today),
            ],
            'meta' => [
                'current_month' => $currentMonth,
                'today' => $today,
            ],
        ]);
    }

    /**
     * Saves both lengths and the first month; 422 under the field that is refused.
     */
    public function update(Request $request, Organization $organization): Response
    {
        $this->authorizeFull($request, $organization);

        // Only now, with the caller's scope resolved, does the body count
        $body = app(ClosingSettingsRequest::class);
        $this->settings->save($organization, $body->closeDays(), $body->reviewDays(), $body->firstMonth());

        return response()->noContent();
    }

    /**
     * The ended locked months that are not final, and the current one when it is locked.
     *
     * @return list<array{month: string, state: string|null, closes_on: string, review_ends_on: string}>
     */
    private function monthsInPlay(ClosingCalendar $calendar, string $currentMonth, string $today): array
    {
        $months = array_reverse($calendar->endedMonthsInPlay($currentMonth, $today));
        if ($calendar->appliesTo($currentMonth)) {
            $months[] = $currentMonth;
        }

        return array_map(static fn (string $month): array => [
            'month' => $month,
            'state' => $calendar->state($month, $today)?->value,
            'closes_on' => $calendar->closesOn($month),
            'review_ends_on' => $calendar->reviewEndsOn($month),
        ], $months);
    }

    private function authorizeFull(Request $request, Organization $organization): void
    {
        $user = $request->user();
        assert($user instanceof User);

        if (! $this->access->forUser($organization, $user)->isFull()) {
            throw (new ModelNotFoundException)->setModel(Organization::class);
        }
    }
}
