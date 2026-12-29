<?php

declare(strict_types=1);

namespace App\Profitability\Models;

use App\Models\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A holiday calendar made by an Admin (D-05): a named list of whole-day holidays, for example
 * "Madrid 2027". Each person follows at most one calendar (MemberHolidayCalendar, D-13); no external
 * holiday service is used.
 *
 * organization_id is set by code from the route organization, never from request input.
 *
 * Deliberately not audited and not in Filament: it is planning data of the profitability module.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $name
 * @property string|null $hr_id the calendar of the HR app this one is, read-only here
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, CalendarHoliday> $holidays
 */
class HolidayCalendar extends Model
{
    use HasUuids;

    /**
     * @var string
     */
    protected $table = 'holiday_calendars';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'name',
    ];

    /**
     * @return HasMany<CalendarHoliday, $this>
     */
    public function holidays(): HasMany
    {
        return $this->hasMany(CalendarHoliday::class, 'calendar_id')->orderBy('date');
    }
}
