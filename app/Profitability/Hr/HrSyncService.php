<?php

declare(strict_types=1);

namespace App\Profitability\Hr;

use App\Microsoft365\Auth\MicrosoftUserProvisioner;
use App\Models\Member;
use App\Models\Organization;
use App\Models\User;
use App\Profitability\Closing\ClosingSettings;
use App\Profitability\Models\CalendarHoliday;
use App\Profitability\Models\HolidayCalendar;
use App\Profitability\Models\HrPerson;
use App\Profitability\Models\HrSync;
use App\Profitability\Models\MemberDayOff;
use App\Profitability\Models\MemberHolidayCalendar;
use App\Profitability\Models\MemberWorkWeek;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Makes solidtime equal to the HR app for the people it lists: who exists, their working weeks, holiday
 * calendar and days off (N-01 to N-08). It never removes a member, never brings back one that was removed
 * or deactivated here, and never changes a role or logged time.
 *
 * The HR app is read completely before the transaction starts, so a failure changes nothing (N-08). One
 * run at a time per organization.
 */
class HrSyncService
{
    private const string LOCK_PREFIX = 'hr-sync:';

    public function __construct(
        private readonly HrConfig $config,
        private readonly HrClient $client,
        private readonly ClosingSettings $closing,
        private readonly MicrosoftUserProvisioner $provisioner,
    ) {}

    /**
     * Whether this organization is the one the connection serves.
     */
    public function serves(Organization $organization): bool
    {
        return $this->config->isConfigured() && $this->config->organizationId() === $organization->getKey();
    }

    /**
     * What a sync would do now. Writes nothing.
     *
     * @throws HrException
     */
    public function preview(Organization $organization): HrPreview
    {
        [$from, $to] = $this->window($organization);
        $snapshot = $this->client->snapshot($from, $to);

        return $this->describe($this->plan($organization, $snapshot), $snapshot);
    }

    /**
     * Reads the HR app and applies it. The first call turns the hourly run on.
     *
     * @throws HrException
     */
    public function sync(Organization $organization): HrPreview
    {
        try {
            [$from, $to] = $this->window($organization);
            $snapshot = $this->client->snapshot($from, $to);
            /** @var HrPreview $done */
            $done = DB::transaction(function () use ($organization, $snapshot, $from, $to): HrPreview {
                DB::select('select pg_advisory_xact_lock(hashtext(?))', [self::LOCK_PREFIX.$organization->getKey()]);

                // Planned inside the lock: people may have been added since the preview
                $plan = $this->plan($organization, $snapshot);
                $this->apply($organization, $snapshot, $plan, $from, $to);

                $state = $this->state($organization) ?? (new HrSync)->forceFill(['organization_id' => $organization->getKey()]);
                $state->forceFill([
                    'enabled_at' => $state->enabled_at ?? now(),
                    'last_success_at' => now(),
                    'last_failure_at' => null,
                    'last_failure_reason' => null,
                ])->save();

                return $this->describe($plan, $snapshot);
            });

            return $done;
        } catch (UniqueConstraintViolationException) {
            // A first sign-in or a second person editing at the same moment; the next run sees their rows
            $exception = new HrException(HrException::CONFLICT);
        } catch (HrException $exception) {
            // Stored below
        }

        $state = $this->state($organization) ?? (new HrSync)->forceFill(['organization_id' => $organization->getKey()]);
        $state->forceFill(['last_failure_at' => now(), 'last_failure_reason' => $exception->reason])->save();

        throw $exception;
    }

    public function state(Organization $organization): ?HrSync
    {
        return HrSync::query()->where('organization_id', '=', $organization->getKey())->first();
    }

    /**
     * From the first day of the oldest month that is not final to the end of next year (N-06).
     *
     * @return array{0: string, 1: string}
     */
    private function window(Organization $organization): array
    {
        $today = $this->closing->today();
        $from = $this->closing->calendarFor((string) $organization->getKey())
            ->oldestMonthNotFinal(substr($today, 0, 7).'-01', $today);

        return [$from, ((int) substr($today, 0, 4) + 1).'-12-31'];
    }

    private function plan(Organization $organization, HrSnapshot $snapshot): HrPlan
    {
        $links = [];
        foreach (HrPerson::query()->where('organization_id', '=', $organization->getKey())->get() as $link) {
            $links[$link->hr_id] = $link->member_id;
        }

        $members = [];
        foreach (Member::query()->whereBelongsTo($organization, 'organization')->with('user')->get() as $member) {
            $members[] = [
                'id' => $member->getKey(),
                'name' => $member->user->name,
                'email' => $member->user->email,
                'role' => $member->role,
            ];
        }

        $emails = array_values(array_filter(array_map(static fn (HrPersonData $person): ?string => $person->email, $snapshot->people)));
        /** @var list<string> $withUser */
        $withUser = User::query()
            ->where('is_placeholder', '=', false)
            ->whereIn(DB::raw('lower(email)'), $emails)
            ->whereDoesntHave('organizations', fn ($query) => $query->whereKey($organization->getKey()))
            ->pluck('email')
            ->map(static fn (string $email): string => strtolower($email))
            ->values()
            ->all();

        return HrPlanner::plan($snapshot->people, $links, $members, $withUser, $this->config->allowedDomains());
    }

    private function apply(Organization $organization, HrSnapshot $snapshot, HrPlan $plan, string $from, string $to): void
    {
        $today = $this->closing->today();
        $calendarIds = $this->applyCalendars($organization, $snapshot->calendars);

        $memberIds = $plan->linked;
        foreach ($plan->matched as $match) {
            $memberIds[$match['person']->id] = $match['member_id'];
        }
        foreach ($plan->new as $person) {
            $memberIds[$person->id] = $this->provisioner
                ->create($organization, $person->name, (string) $person->email, null)
                ->getKey();
        }

        foreach ($snapshot->people as $person) {
            $memberId = $memberIds[$person->id] ?? null;
            if ($memberId === null) {
                continue;
            }
            $link = $this->link($organization, $person, $memberId, $today);
            $this->applyWorkWeeks($organization, $person, $memberId, $link->type_changed_on?->format('Y-m-d'), $today);
            $this->applyDaysOff($organization, $person, $memberId, $from, $to);

            $calendarId = $person->calendarId === null ? null : ($calendarIds[$person->calendarId] ?? null);
            if ($calendarId !== null) {
                $follows = MemberHolidayCalendar::query()->where('member_id', '=', $memberId)->first()
                    ?? (new MemberHolidayCalendar)->forceFill(['organization_id' => $organization->getKey(), 'member_id' => $memberId]);
                $follows->forceFill(['calendar_id' => $calendarId])->save();
            }
        }
    }

    private function link(Organization $organization, HrPersonData $person, string $memberId, string $today): HrPerson
    {
        $link = HrPerson::query()
            ->where('organization_id', '=', $organization->getKey())
            ->where('hr_id', '=', $person->id)
            ->first();
        if ($link === null) {
            // The person was deleted and added again in the HR app: the member follows the new one
            HrPerson::query()->where('member_id', '=', $memberId)->delete();
            $link = (new HrPerson)->forceFill([
                'organization_id' => $organization->getKey(),
                'hr_id' => $person->id,
                'member_id' => $memberId,
            ]);
        } elseif (HrPersonData::isNoMinimumType($link->contract_type) !== $person->hasNoMinimum()) {
            $link->forceFill(['type_changed_on' => $today]);
        }
        $link->forceFill(['contract_type' => $person->contractType])->save();

        return $link;
    }

    private function applyWorkWeeks(Organization $organization, HrPersonData $person, string $memberId, ?string $typeChangedOn, string $today): void
    {
        $stored = MemberWorkWeek::query()
            ->where('organization_id', '=', $organization->getKey())
            ->where('member_id', '=', $memberId)
            ->orderBy('effective_from')
            ->get();

        $current = [];
        foreach ($stored as $row) {
            $current[] = ['from' => $row->effective_from->format('Y-m-d'), 'target_percent' => $row->chargeability_target_percent];
        }
        $wanted = HrRules::workWeeks($person, $typeChangedOn, $current, $today);

        // Ours to replace: what came from the HR app, and everything from its first date on (N-04)
        $first = $wanted[0]['from'] ?? null;
        $replaced = $stored->filter(static fn (MemberWorkWeek $row): bool => $row->from_hr
            || ($first !== null && $row->effective_from->format('Y-m-d') >= $first));
        $before = [];
        foreach ($replaced as $row) {
            $before[] = [
                'from' => $row->effective_from->format('Y-m-d'),
                'weekly_seconds' => $row->weekly_seconds,
                'no_minimum' => $row->no_minimum,
                'target_percent' => $row->chargeability_target_percent,
            ];
        }
        if ($before === $wanted && $replaced->every(static fn (MemberWorkWeek $row): bool => $row->from_hr)) {
            return;
        }

        MemberWorkWeek::query()->whereKey($replaced->modelKeys())->delete();
        foreach ($wanted as $row) {
            (new MemberWorkWeek)->forceFill([
                'organization_id' => $organization->getKey(),
                'member_id' => $memberId,
                'effective_from' => $row['from'],
                'weekly_seconds' => $row['weekly_seconds'],
                'no_minimum' => $row['no_minimum'],
                'chargeability_target_percent' => $row['target_percent'],
                'from_hr' => true,
            ])->save();
        }
    }

    /**
     * Replaces the days off that came from the HR app and touch the window; days typed here stay.
     */
    private function applyDaysOff(Organization $organization, HrPersonData $person, string $memberId, string $from, string $to): void
    {
        // The same lock as the days-off dialog, so both can't write one person at once
        DB::select('select pg_advisory_xact_lock(hashtext(?))', ['absence:'.$memberId]);

        $wanted = [];
        foreach (HrRules::mergeRanges($person->absences) as [$start, $end]) {
            $wanted[$start.'|'.$end] = [$start, $end];
        }

        $stored = MemberDayOff::query()
            ->where('organization_id', '=', $organization->getKey())
            ->where('member_id', '=', $memberId)
            ->where('from_hr', '=', true)
            ->where('starts_on', '<=', $to)
            ->where('ends_on', '>=', $from)
            ->get();
        foreach ($stored as $row) {
            $key = $row->starts_on->format('Y-m-d').'|'.$row->ends_on->format('Y-m-d');
            if (isset($wanted[$key])) {
                unset($wanted[$key]);
            } else {
                $row->delete();
            }
        }
        foreach ($wanted as [$start, $end]) {
            // Its last weekday is before the window (a leave that ended on the weekend the window starts)
            if ($end < $from) {
                continue;
            }
            (new MemberDayOff)->forceFill([
                'organization_id' => $organization->getKey(),
                'member_id' => $memberId,
                'starts_on' => $start,
                'ends_on' => $end,
                'from_hr' => true,
            ])->save();
        }
    }

    /**
     * @param  list<array{id: string, name: string, holidays: array<string, string>}>  $calendars
     * @return array<string, string> HR id => calendar id
     */
    private function applyCalendars(Organization $organization, array $calendars): array
    {
        $ids = [];
        foreach ($calendars as $calendar) {
            $own = HolidayCalendar::query()->where('organization_id', '=', $organization->getKey());
            // By name only the first time: a calendar typed here before the connection is taken over
            $model = (clone $own)->where('hr_id', '=', $calendar['id'])->first()
                ?? (clone $own)->whereNull('hr_id')->whereRaw('lower(name) = ?', [mb_strtolower($calendar['name'])])->first()
                ?? (new HolidayCalendar)->forceFill(['organization_id' => $organization->getKey()]);
            // A name that another calendar has here can't be used twice: ours keeps the one it had
            $name = mb_substr($calendar['name'], 0, 120);
            $isTaken = (clone $own)->where('name', '=', $name)->whereKeyNot($model->getKey())->exists();
            if (! $model->exists || ! $isTaken) {
                $model->name = $isTaken ? mb_substr($name, 0, 100).' ('.mb_substr($calendar['id'], -8).')' : $name;
            }
            $model->forceFill(['hr_id' => $calendar['id']])->save();
            $ids[$calendar['id']] = $model->getKey();

            // Only the years the HR app has holidays for (N-05)
            $years = array_unique(array_map(static fn (string $date): string => substr($date, 0, 4), array_keys($calendar['holidays'])));
            $wanted = $calendar['holidays'];
            foreach ($years as $year) {
                $stored = CalendarHoliday::query()
                    ->where('calendar_id', '=', $model->getKey())
                    ->whereBetween('date', [$year.'-01-01', $year.'-12-31'])
                    ->get();
                foreach ($stored as $holiday) {
                    $date = $holiday->date->format('Y-m-d');
                    if (! isset($wanted[$date])) {
                        $holiday->delete();

                        continue;
                    }
                    $holiday->forceFill(['name' => mb_substr($wanted[$date], 0, 120)])->save();
                    unset($wanted[$date]);
                }
            }
            foreach ($wanted as $date => $holidayName) {
                (new CalendarHoliday)->forceFill([
                    'organization_id' => $organization->getKey(),
                    'calendar_id' => $model->getKey(),
                    'date' => $date,
                    'name' => mb_substr($holidayName, 0, 120),
                ])->save();
            }
        }

        return $ids;
    }

    private function describe(HrPlan $plan, HrSnapshot $snapshot): HrPreview
    {
        $included = $plan->linked;
        foreach ($plan->matched as $match) {
            $included[$match['person']->id] = $match['member_id'];
        }
        foreach ($plan->new as $person) {
            $included[$person->id] = '';
        }

        $withoutHours = [];
        $absences = 0;
        $holidays = 0;
        foreach ($snapshot->people as $person) {
            if (! isset($included[$person->id])) {
                continue;
            }
            $absences += count(HrRules::mergeRanges($person->absences));
            if ($person->active && $person->hours === [] && ! $person->hasNoMinimum()) {
                $withoutHours[] = $person->name;
            }
        }
        foreach ($snapshot->calendars as $calendar) {
            $holidays += count($calendar['holidays']);
        }

        return new HrPreview($plan, $withoutHours, $absences, $holidays);
    }
}
