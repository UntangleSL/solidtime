<?php

declare(strict_types=1);

use App\Profitability\Http\Controllers\ProjectAllocationsController;
use Illuminate\Support\Facades\Route;

// Monthly allocations of people to a project (PEOP-01, PEOP-02, D-01, D-03): the "Team assignments" card
// of the project page. The project's managers, Owner and Admin only; everyone else gets a plain 404 (never
// 403), before any body is validated. Web group only (session + CSRF), never under api/. Every id is a
// uuid looked up inside the route organization; a foreign or unknown id is a plain 404. Writes are
// blocked for blocked organizations. Route names say "allocations" (Phase 8 owns "assignments" for
// project and account managers); the path keeps the card's "assignments" wording.
Route::middleware(['web', 'auth:web', 'auth.session', 'verified'])
    ->prefix('profitability')
    ->group(function (): void {
        Route::get('/organizations/{organization}/projects/{project}/assignments', [ProjectAllocationsController::class, 'show'])
            ->whereUuid(['organization', 'project'])
            ->middleware('throttle:120,1,profitability-read:')
            ->name('profitability.projects.allocations');
        Route::put('/organizations/{organization}/projects/{project}/assignments', [ProjectAllocationsController::class, 'update'])
            ->whereUuid(['organization', 'project'])
            ->middleware(['check-organization-blocked', 'throttle:60,1,profitability-write:'])
            ->name('profitability.projects.allocations.update');
    });
