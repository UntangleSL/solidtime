<?php

declare(strict_types=1);

namespace App\Profitability\Hr;

final readonly class HrPlan
{
    /**
     * @param  array<string, string>  $linked  HR id => member id of the people already linked
     * @param  list<array{person: HrPersonData, member_id: string, member_name: string, member_email: string}>  $matched  members to link now
     * @param  list<HrPersonData>  $new  people to create
     * @param  list<array{name: string, reason: string}>  $skipped  reason: domain|no_address|former|ambiguous
     */
    public function __construct(
        public array $linked,
        public array $matched,
        public array $new,
        public array $skipped,
    ) {}
}
