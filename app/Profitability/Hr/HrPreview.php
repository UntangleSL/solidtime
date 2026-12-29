<?php

declare(strict_types=1);

namespace App\Profitability\Hr;

/**
 * What a sync does, in the words of the settings card.
 */
final readonly class HrPreview
{
    /**
     * @param  list<string>  $withoutHours  names of active people who need weekly hours in the HR app
     * @param  int  $absences  approved absences in the window, overlapping ones as one
     */
    public function __construct(
        public HrPlan $plan,
        public array $withoutHours,
        public int $absences,
        public int $holidays,
    ) {}

    /**
     * @return array{new: list<array{name: string, email: string|null}>, matched: list<array{name: string, email: string|null, member_name: string, member_email: string}>, skipped: list<array{name: string, reason: string}>, linked: int, without_hours: list<string>, absences: int, holidays: int}
     */
    public function toArray(): array
    {
        return [
            'new' => array_map(static fn (HrPersonData $person): array => ['name' => $person->name, 'email' => $person->email], $this->plan->new),
            'matched' => array_map(static fn (array $match): array => [
                'name' => $match['person']->name,
                'email' => $match['person']->email,
                'member_name' => $match['member_name'],
                'member_email' => $match['member_email'],
            ], $this->plan->matched),
            'skipped' => $this->plan->skipped,
            'linked' => count($this->plan->linked),
            'without_hours' => $this->withoutHours,
            'absences' => $this->absences,
            'holidays' => $this->holidays,
        ];
    }
}
