<?php

declare(strict_types=1);

use App\Profitability\Http\Controllers\ClosingSettingsController;
use Illuminate\Support\Facades\Route;

// The month closing rules of Owner and Admin (P-07): read and save the close days, the review days and the
// first month that closes. Web group only (session + CSRF), never under api/. Every other scope gets a
// plain 404. The write is blocked for blocked organizations.
Route::middleware(['web', 'auth:web', 'auth.session', 'verified'])
    ->prefix('profitability/organizations/{organization}/settings')
    ->group(function (): void {
        Route::get('/closing', [ClosingSettingsController::class, 'show'])
            ->whereUuid('organization')
            ->middleware('throttle:120,1,profitability-read:')
            ->name('profitability.settings.closing');
        Route::put('/closing', [ClosingSettingsController::class, 'update'])
            ->whereUuid('organization')
            ->middleware(['check-organization-blocked', 'throttle:60,1,profitability-write:'])
            ->name('profitability.settings.closing.update');
    });
