<?php

declare(strict_types=1);

namespace App\Profitability\Http\Controllers;

use App\Models\Organization;
use App\Models\User;
use App\Profitability\Access\ProfitabilityAccess;
use App\Profitability\Hr\HrConfig;
use App\Profitability\Hr\HrException;
use App\Profitability\Hr\HrSyncService;
use Closure;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * The HR app card of the Settings view (N-08): the state of the connection, what a sync would do, and the
 * sync itself, which also turns the hourly run on.
 *
 * Owner and Admin only (isFull()); every other caller gets a plain 404 before anything is read. The key
 * never leaves the server: the answers carry the host at most.
 */
class HrSyncController extends Controller
{
    public function __construct(
        private readonly ProfitabilityAccess $access,
        private readonly HrSyncService $service,
        private readonly HrConfig $config,
    ) {}

    public function show(Request $request, Organization $organization): JsonResponse
    {
        $this->authorizeFull($request, $organization);

        $state = $this->service->state($organization);

        return new JsonResponse(['data' => [
            'configured' => $this->service->serves($organization),
            'host' => $this->service->serves($organization) ? $this->config->host() : null,
            'enabled' => $state?->enabled_at !== null,
            'last_success_at' => $state?->last_success_at?->toIso8601ZuluString(),
            'last_failure' => $state?->last_failure_at === null ? null : [
                'at' => $state->last_failure_at->toIso8601ZuluString(),
                'reason' => $state->last_failure_reason,
            ],
        ]]);
    }

    /**
     * Writes nothing.
     */
    public function preview(Request $request, Organization $organization): JsonResponse
    {
        $this->authorizeFull($request, $organization);

        return $this->answer($organization, fn (): array => $this->service->preview($organization)->toArray());
    }

    public function sync(Request $request, Organization $organization): JsonResponse
    {
        $this->authorizeFull($request, $organization);

        return $this->answer($organization, fn (): array => $this->service->sync($organization)->toArray());
    }

    /**
     * @param  Closure(): array<string, mixed>  $read
     */
    private function answer(Organization $organization, Closure $read): JsonResponse
    {
        if (! $this->service->serves($organization)) {
            return $this->failure(HrException::KEY);
        }
        try {
            return new JsonResponse(['data' => $read()]);
        } catch (HrException $exception) {
            return $this->failure($exception->reason);
        }
    }

    private function failure(string $reason): JsonResponse
    {
        return new JsonResponse(['reason' => $reason], 503);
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
