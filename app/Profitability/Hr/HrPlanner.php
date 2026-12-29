<?php

declare(strict_types=1);

namespace App\Profitability\Hr;

use App\Enums\Role;

/**
 * Who of the HR app is who in solidtime (N-02, O-11, O-13): the linked member, an existing member to link,
 * a new person to create, or somebody to skip with the reason. It never removes anybody and never changes
 * a role.
 *
 * Pure: no database, no clock.
 */
final class HrPlanner
{
    /**
     * @param  list<HrPersonData>  $people
     * @param  array<string, string|null>  $links  HR id => member id, null when that member was removed here
     * @param  list<array{id: string, name: string, email: string, role: string}>  $members  every member, placeholders included
     * @param  list<string>  $otherEmails  addresses of people that have a user but no membership, lower case
     * @param  list<string>  $allowedDomains
     */
    public static function plan(array $people, array $links, array $members, array $otherEmails, array $allowedDomains): HrPlan
    {
        $byId = [];
        $byEmail = [];
        $byLocalPart = [];
        $formerEmails = array_fill_keys($otherEmails, true);
        foreach ($members as $member) {
            $byId[$member['id']] = $member;
            $email = strtolower($member['email']);
            if ($member['role'] === Role::Placeholder->value) {
                $formerEmails[$email] = true;

                continue;
            }
            $byEmail[$email] = $member;
            [$local, $domain] = self::split($email);
            if (in_array($domain, $allowedDomains, true)) {
                $byLocalPart[$local][] = $member;
            }
        }

        // A member linked to a person the HR app no longer lists is free to be linked again
        $listed = [];
        foreach ($people as $person) {
            $listed[$person->id] = true;
        }
        $taken = [];
        foreach ($links as $hrId => $memberId) {
            if ($memberId !== null && isset($listed[$hrId])) {
                $taken[$memberId] = true;
            }
        }

        $linked = $new = $matched = $skipped = [];
        foreach ($people as $person) {
            if (array_key_exists($person->id, $links)) {
                $member = $links[$person->id] === null ? null : ($byId[$links[$person->id]] ?? null);
                if ($member !== null && $member['role'] !== Role::Placeholder->value) {
                    $linked[$person->id] = $member['id'];
                } elseif ($person->active) {
                    $skipped[] = ['name' => $person->name, 'reason' => 'former'];
                }

                continue;
            }
            // Somebody who left before the connection is of no interest here
            if (! $person->active) {
                continue;
            }
            if ($person->email === null) {
                $skipped[] = ['name' => $person->name, 'reason' => 'no_address'];

                continue;
            }

            [$local, $domain] = self::split($person->email);
            $isAllowed = in_array($domain, $allowedDomains, true);
            $member = $byEmail[$person->email] ?? null;
            if ($member === null && $isAllowed && ! isset($formerEmails[$person->email])) {
                $candidates = $byLocalPart[$local] ?? [];
                if (count($candidates) > 1) {
                    $skipped[] = ['name' => $person->name, 'reason' => 'ambiguous'];

                    continue;
                }
                $member = $candidates[0] ?? null;
            }

            if ($member !== null) {
                if (isset($taken[$member['id']])) {
                    $skipped[] = ['name' => $person->name, 'reason' => 'ambiguous'];

                    continue;
                }
                $taken[$member['id']] = true;
                $matched[] = ['person' => $person, 'member_id' => $member['id'], 'member_name' => $member['name'], 'member_email' => $member['email']];
            } elseif (isset($formerEmails[$person->email])) {
                $skipped[] = ['name' => $person->name, 'reason' => 'former'];
            } elseif (! $isAllowed) {
                $skipped[] = ['name' => $person->name, 'reason' => 'domain'];
            } else {
                $new[] = $person;
            }
        }

        return new HrPlan($linked, $matched, $new, $skipped);
    }

    /**
     * @return array{0: string, 1: string}
     */
    private static function split(string $email): array
    {
        $at = strrpos($email, '@');

        return $at === false ? [$email, ''] : [substr($email, 0, $at), substr($email, $at + 1)];
    }
}
