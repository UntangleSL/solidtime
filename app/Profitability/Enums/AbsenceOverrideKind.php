<?php

declare(strict_types=1);

namespace App\Profitability\Enums;

/**
 * What an absence override does to a person's days (D-07, D-11) without changing their calendar: Works
 * makes the days working days even if they are holidays or days off; DayOff adds them as extra absence.
 */
enum AbsenceOverrideKind: string
{
    case Works = 'works';
    case DayOff = 'day_off';
}
