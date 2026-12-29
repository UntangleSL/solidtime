<?php

declare(strict_types=1);

namespace App\Profitability\Hr;

/**
 * Everything read from the HR app in one go: complete, or it does not exist.
 */
final readonly class HrSnapshot
{
    /**
     * @param  list<HrPersonData>  $people
     * @param  list<array{id: string, name: string, holidays: array<string, string>}>  $calendars  holidays: Y-m-d => name
     */
    public function __construct(
        public array $people,
        public array $calendars,
    ) {}
}
