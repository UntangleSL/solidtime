<?php

declare(strict_types=1);

use App\Profitability\Http\Controllers\AbsenceOverridesController;
use Illuminate\Support\Facades\Route;

// Absence overrides of a person (D-07, D-11, PEOP-03): "works these days" and "extra days off", set by
// Owner and Admin only; everyone else gets a plain 404 (never 403), before any body is validated. Web
// group only (session + CSRF), never under api/. The member and the override are uuids looked up inside
// the route organization; a foreign or unknown id is a plain 404. Writes are blocked for blocked
// organizations.
Route::middleware(['web', 'auth:web', 'auth.session', 'verified'])
    ->prefix('profitability/organizations/{organization}/settings')
    ->group(function (): void {
        Route::get('/people/{memberId}/overrides', [AbsenceOverridesController::class, 'index'])
            ->whereUuid(['organization', 'memberId'])
            ->middleware('throttle:120,1,profitability-read:')
            ->name('profitability.settings.people.overrides');
        Route::post('/people/{memberId}/overrides', [AbsenceOverridesController::class, 'store'])
            ->whereUuid(['organization', 'memberId'])
            ->middleware(['check-organization-blocked', 'throttle:60,1,profitability-write:'])
            ->name('profitability.settings.people.overrides.store');
        Route::delete('/people/{memberId}/overrides/{override}', [AbsenceOverridesController::class, 'destroy'])
            ->whereUuid(['organization', 'memberId', 'override'])
            ->middleware(['check-organization-blocked', 'throttle:60,1,profitability-write:'])
            ->name('profitability.settings.people.overrides.destroy');
    });
