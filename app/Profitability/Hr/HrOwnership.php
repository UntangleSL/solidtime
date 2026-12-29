<?php

declare(strict_types=1);

namespace App\Profitability\Hr;

use App\Profitability\Models\HrPerson;
use Illuminate\Validation\ValidationException;

/**
 * What the HR app owns is read-only in solidtime (N-07): the days off and hours of linked people and the
 * calendars that came from there. Without a configured connection nothing is owned, so nobody is left
 * with data that can't be changed anywhere.
 */
final class HrOwnership
{
    public function __construct(private readonly HrConfig $config) {}

    public function isActive(): bool
    {
        return $this->config->isConfigured();
    }

    public function ownsMember(string $memberId): bool
    {
        return $this->isActive() && HrPerson::query()->where('member_id', '=', $memberId)->exists();
    }

    /**
     * The linked members of the organization, for the lists; empty while nothing is owned.
     *
     * @return array<string, true>
     */
    public function memberIds(string $organizationId): array
    {
        if (! $this->isActive()) {
            return [];
        }
        $ids = [];
        foreach (HrPerson::query()->where('organization_id', '=', $organizationId)->get() as $person) {
            if ($person->member_id !== null) {
                $ids[$person->member_id] = true;
            }
        }

        return $ids;
    }

    /**
     * Where to change it, for the link of the screens; null while nothing is owned.
     */
    public function url(): ?string
    {
        return $this->isActive() ? $this->config->url() : null;
    }

    /**
     * @param  string  $field  the field the message is shown under
     */
    public function refusal(string $field): ValidationException
    {
        return ValidationException::withMessages([$field => [__('profitability.days_off.errors.from_hr')]]);
    }
}
