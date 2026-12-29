<?php

declare(strict_types=1);

use App\Profitability\Http\Controllers\HrSyncController;
use Illuminate\Support\Facades\Route;

// The HR app connection of Owner and Admin (Phase 10, N-08): its state, a preview that writes nothing and
// the sync. Web group only (session + CSRF), never under api/. Every other scope gets a plain 404. Both
// posts read the HR app, so they are throttled harder than the rest.
Route::middleware(['web', 'auth:web', 'auth.session', 'verified'])
    ->prefix('profitability/organizations/{organization}/settings/hr')
    ->group(function (): void {
        Route::get('/', [HrSyncController::class, 'show'])
            ->whereUuid('organization')
            ->middleware('throttle:120,1,profitability-read:')
            ->name('profitability.settings.hr');
        Route::post('/preview', [HrSyncController::class, 'preview'])
            ->whereUuid('organization')
            ->middleware('throttle:10,1,profitability-hr:')
            ->name('profitability.settings.hr.preview');
        Route::post('/sync', [HrSyncController::class, 'sync'])
            ->whereUuid('organization')
            ->middleware(['check-organization-blocked', 'throttle:10,1,profitability-hr:'])
            ->name('profitability.settings.hr.sync');
    });
