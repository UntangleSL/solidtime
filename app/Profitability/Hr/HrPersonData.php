<?php

declare(strict_types=1);

namespace App\Profitability\Hr;

/**
 * One person as the HR app describes them today. Dates are Y-m-d.
 */
final readonly class HrPersonData
{
    /** Contract types whose people have no minimum hours (N-03). */
    private const array NO_MINIMUM_TYPES = ['intern', 'freelance'];

    public const array TYPES = ['founder', 'employee', 'freelance', 'intern'];

    /**
     * @param  string|null  $email  lower case
     * @param  string|null  $exitDate  last day worked
     * @param  list<array{from: string, weekly_seconds: int}>  $hours  oldest first, one per date
     * @param  list<array{0: string, 1: string}>  $absences  inclusive ranges, may overlap
     */
    public function __construct(
        public string $id,
        public string $name,
        public ?string $email,
        public string $contractType,
        public bool $active,
        public ?string $entryDate,
        public ?string $contractDate,
        public ?string $exitDate,
        public ?string $calendarId,
        public array $hours,
        public array $absences,
    ) {}

    public function hasNoMinimum(): bool
    {
        return self::isNoMinimumType($this->contractType);
    }

    public static function isNoMinimumType(string $contractType): bool
    {
        return in_array($contractType, self::NO_MINIMUM_TYPES, true);
    }
}
