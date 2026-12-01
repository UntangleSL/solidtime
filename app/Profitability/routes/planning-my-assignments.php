<?php

declare(strict_types=1);

use App\Profitability\Http\Controllers\MyAssignmentsController;
use Illuminate\Support\Facades\Route;

// The caller's own assignments this month (PEOP-06, D-10), read by the Dashboard card of every member.
// The path carries no person: the member is always the caller's own membership. Web group only (session
// + CSRF), never under api/; the /me/ prefix keeps it apart from routes with a person in the path. The
// URL matches workPlanning.urls.my_assignments (ShareWorkPlanningInertiaData).
Route::middleware(['web', 'auth:web', 'auth.session', 'verified'])
    ->prefix('profitability')
    ->group(function (): void {
        Route::get('/organizations/{organization}/me/assignments', [MyAssignmentsController::class, 'show'])
            ->whereUuid('organization')
            ->middleware('throttle:120,1,profitability-read:')
            ->name('profitability.me.assignments');
    });
