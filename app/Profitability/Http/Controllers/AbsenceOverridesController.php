<?php

declare(strict_types=1);

namespace App\Profitability\Http\Controllers;

use App\Models\Member;
use App\Models\Organization;
use App\Models\User;
use App\Profitability\Absence\AbsenceResolver;
use App\Profitability\Absence\OverAllocationNotice;
use App\Profitability\Access\ProfitabilityAccess;
use App\Profitability\Http\Requests\OverrideRequest;
use App\Profitability\Models\MemberAbsenceOverride;
use App\Profitability\Reporting\ConsumptionQuery;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Per-person absence overrides (D-07, D-11, PEOP-03): an Admin makes a range of a person's days working
 * days ("works", for example a holiday they work, or the home holidays of someone abroad) or extra days
 * off ("day_off", for example the local holidays abroad) without changing their assigned calendar.
 * Precedence on a weekday lives in AbsenceResolver: extra day off beats works beats holiday or day off.
 *
 * Owner and Admin only: the gate is isFull() alone and runs first in every action, before any id is looked
 * up and before the body is read, so every other caller gets the same plain 404 whatever they send. The
 * member, and the override inside that member, are looked up inside the route organization.
 *
 * A range is normalised to its first and last weekday (none is a 422). Two overrides of the same kind may
 * not overlap; different kinds may. The overlap check and the insert run under the same per-member advisory
 * lock as days off. A store answers with the months from the current month on that are now over-allocated
 * (D-04); assignments are never changed.
 *
 * The note is for Owner and Admin only: it never reaches the employee (DaysOffController lists their extra
 * days off without it). Dates and notes are never logged; responses are explicit arrays, never models.
 */
class AbsenceOverridesController extends Controller
{
    /** The years the ?year= parameter accepts; anything else falls back to the current year. */
    private const int MIN_YEAR = 2000;

    private const int MAX_YEAR = 2100;

    public function __construct(
        private readonly ProfitabilityAccess $access,
        private readonly ConsumptionQuery $consumption,
        private readonly OverAllocationNotice $notice,
    ) {}

    /**
     * The overrides of a member overlapping a year, ascending, with their notes.
     */
    public function index(Request $request, Organization $organization, string $memberId): JsonResponse
    {
        $this->authorizeFull($request, $organization);
        $member = $this->findMember($organization, $memberId);

        $year = $this->year($request, (int) substr($this->today(), 0, 4));

        $rows = MemberAbsenceOverride::query()
            ->where('organization_id', '=', $organization->getKey())
            ->where('member_id', '=', $member->getKey())
            ->where('starts_on', '<=', sprintf('%04d-12-31', $year))
            ->where('ends_on', '>=', sprintf('%04d-01-01', $year))
            ->orderBy('starts_on')
            ->orderBy('ends_on')
            ->get();

        $data = [];
        foreach ($rows as $row) {
            $data[] = $this->overrideRow($row);
        }

        return new JsonResponse([
            'data' => $data,
            'meta' => ['year' => $year],
        ]);
    }

    /**
     * A new override of a member. A same-kind overlap is a 422; a different kind may overlap.
     */
    public function store(Request $request, Organization $organization, string $memberId): JsonResponse
    {
        $this->authorizeFull($request, $organization);
        $member = $this->findMember($organization, $memberId);

        // Only now, inside the caller's scope, does the body count (no 422 oracle for outsiders)
        $body = app(OverrideRequest::class);
        $kind = $body->kind();
        $note = $body->note();

        $normalized = AbsenceResolver::normalizeRange($body->startsOn(), $body->endsOn());
        if ($normalized === null) {
            throw ValidationException::withMessages([
                'starts_on' => [__('profitability.days_off.errors.no_working_days')],
            ]);
        }
        [$from, $to] = $normalized;

        $override = new MemberAbsenceOverride;
        DB::transaction(function () use ($organization, $member, $kind, $note, $from, $to, $override): void {
            // One writer per person at a time, shared with days off: the check and the insert cannot interleave
            DB::select('select pg_advisory_xact_lock(hashtext(?))', ['absence:'.$member->getKey()]);

            $overlaps = MemberAbsenceOverride::query()
                ->where('organization_id', '=', $organization->getKey())
                ->where('member_id', '=', $member->getKey())
                ->where('kind', '=', $kind->value)
                ->where('starts_on', '<=', $to)
                ->where('ends_on', '>=', $from)
                ->exists();
            if ($overlaps) {
                throw ValidationException::withMessages([
                    'starts_on' => [__('profitability.days_off.errors.already_marked')],
                ]);
            }

            $override->forceFill([
                'organization_id' => $organization->getKey(),
                'member_id' => $member->getKey(),
                'kind' => $kind,
                'starts_on' => $from,
                'ends_on' => $to,
                'note' => $note,
            ])->save();
        });

        // D-04: the assignments stay; the months that are now over-allocated are reported, never fixed
        $currentMonth = substr($this->today(), 0, 8).'01';

        return new JsonResponse([
            'data' => $this->overrideRow($override->refresh()),
            'meta' => ['over_allocated' => $this->notice->forRange($organization, $member->getKey(), $from, $to, $currentMonth)],
        ], 201);
    }

    public function destroy(Request $request, Organization $organization, string $memberId, string $override): Response
    {
        $this->authorizeFull($request, $organization);
        $member = $this->findMember($organization, $memberId);

        /** @var MemberAbsenceOverride $row */
        $row = MemberAbsenceOverride::query()
            ->where('organization_id', '=', $organization->getKey())
            ->where('member_id', '=', $member->getKey())
            ->whereKey($override)
            ->firstOrFail();
        $row->delete();

        return response()->noContent();
    }

    private function authorizeFull(Request $request, Organization $organization): void
    {
        $user = $request->user();
        assert($user instanceof User);

        if (! $this->access->forUser($organization, $user)->isFull()) {
            throw (new ModelNotFoundException)->setModel(MemberAbsenceOverride::class);
        }
    }

    private function findMember(Organization $organization, string $memberId): Member
    {
        /** @var Member $model */
        $model = Member::query()
            ->whereBelongsTo($organization, 'organization')
            ->whereKey($memberId)
            ->firstOrFail();

        return $model;
    }

    /**
     * The ?year= parameter when it is a year between MIN_YEAR and MAX_YEAR, otherwise the current year.
     */
    private function year(Request $request, int $currentYear): int
    {
        $raw = $request->query('year');
        if (is_string($raw) && preg_match('/^\d{4}$/', $raw) === 1) {
            $year = (int) $raw;
            if ($year >= self::MIN_YEAR && $year <= self::MAX_YEAR) {
                return $year;
            }
        }

        return $currentYear;
    }

    /**
     * Today as a local date of the profitability timezone, the same one every period and month uses.
     */
    private function today(): string
    {
        return now()->toImmutable()->setTimezone($this->consumption->timezone())->format('Y-m-d');
    }

    /**
     * @return array{id: string, kind: string, starts_on: string, ends_on: string, note: string|null}
     */
    private function overrideRow(MemberAbsenceOverride $row): array
    {
        return [
            'id' => $row->getKey(),
            'kind' => $row->kind->value,
            'starts_on' => $row->starts_on->format('Y-m-d'),
            'ends_on' => $row->ends_on->format('Y-m-d'),
            'note' => $row->note,
        ];
    }
}
