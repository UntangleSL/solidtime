<?php

declare(strict_types=1);

use App\Profitability\Http\Controllers\PersonAllocationsController;
use Illuminate\Support\Facades\Route;

// One person's monthly allocations across projects (PEOP-01, PEOP-02, PEOP-05, D-03, D-09): the panel the
// Occupancy tab opens when a person's name is clicked (owner request 2026-12-03). Owner, Admin and every
// project manager only; everyone else, a placeholder, a foreign or an unknown member get a plain 404
// (never 403), before any body is validated. A PUT naming a project the caller may not edit is a 404 too.
// Web group only (session + CSRF), never under api/. The member is a `{memberId}` looked up inside the
// route organization (core binds `{member}`). Writes are blocked for blocked organizations. Route names
// say "allocations" (Phase 8 owns "assignments"); the path keeps the panel's "assignments" wording.
Route::middleware(['web', 'auth:web', 'auth.session', 'verified'])
    ->prefix('profitability')
    ->group(function (): void {
        Route::get('/organizations/{organization}/people/{memberId}/assignments', [PersonAllocationsController::class, 'show'])
            ->whereUuid(['organization', 'memberId'])
            ->middleware('throttle:120,1,profitability-read:')
            ->name('profitability.people.allocations');
        Route::put('/organizations/{organization}/people/{memberId}/assignments', [PersonAllocationsController::class, 'update'])
            ->whereUuid(['organization', 'memberId'])
            ->middleware(['check-organization-blocked', 'throttle:60,1,profitability-write:'])
            ->name('profitability.people.allocations.update');
    });
