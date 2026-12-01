<?php

declare(strict_types=1);

use App\Profitability\Http\Controllers\DaysOffController;
use Illuminate\Support\Facades\Route;

// Days off (D-06, D-07, D-10, PEOP-03). The /me routes belong to every non-placeholder member and take no
// member id: the member is always the caller's own (a placeholder or an outsider gets a plain 404). Web
// group only (session + CSRF), never under api/. A day off id is a uuid looked up with the caller's own
// member; a foreign or unknown id is a plain 404. Writes are blocked for blocked organizations. The
// admin routes below take a {memberId} looked up inside the route organization.
Route::middleware(['web', 'auth:web', 'auth.session', 'verified'])
    ->prefix('profitability/organizations/{organization}')
    ->group(function (): void {
        Route::get('/me/days-off', [DaysOffController::class, 'mine'])
            ->whereUuid('organization')
            ->middleware('throttle:120,1,profitability-read:')
            ->name('profitability.me.days_off');
        Route::post('/me/days-off', [DaysOffController::class, 'storeMine'])
            ->whereUuid('organization')
            ->middleware(['check-organization-blocked', 'throttle:60,1,profitability-write:'])
            ->name('profitability.me.days_off.store');
        Route::delete('/me/days-off/{dayOff}', [DaysOffController::class, 'destroyMine'])
            ->whereUuid(['organization', 'dayOff'])
            ->middleware(['check-organization-blocked', 'throttle:60,1,profitability-write:'])
            ->name('profitability.me.days_off.destroy');

        // The days off of any member, for Owner and Admin only; everyone else gets a plain 404 (never 403)
        // before any id is looked up or any body is validated
        Route::get('/settings/people/{memberId}/days-off', [DaysOffController::class, 'index'])
            ->whereUuid(['organization', 'memberId'])
            ->middleware('throttle:120,1,profitability-read:')
            ->name('profitability.settings.people.days_off');
        Route::post('/settings/people/{memberId}/days-off', [DaysOffController::class, 'store'])
            ->whereUuid(['organization', 'memberId'])
            ->middleware(['check-organization-blocked', 'throttle:60,1,profitability-write:'])
            ->name('profitability.settings.people.days_off.store');
        Route::delete('/settings/people/{memberId}/days-off/{dayOff}', [DaysOffController::class, 'destroy'])
            ->whereUuid(['organization', 'memberId', 'dayOff'])
            ->middleware(['check-organization-blocked', 'throttle:60,1,profitability-write:'])
            ->name('profitability.settings.people.days_off.destroy');
    });
