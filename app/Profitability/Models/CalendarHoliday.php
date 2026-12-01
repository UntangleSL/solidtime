<?php

declare(strict_types=1);

namespace App\Profitability\Models;

use App\Models\Concerns\HasUuids;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One whole-day holiday of a holiday calendar (D-05, D-06). A date appears at most once per calendar.
 *
 * organization_id is set by code from the route organization, never from request input.
 *
 * Deliberately not audited and not in Filament: it is planning data of the profitability module.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $calendar_id
 * @property CarbonImmutable $date
 * @property string $name
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read HolidayCalendar $calendar
 */
class CalendarHoliday extends Model
{
    use HasUuids;

    /**
     * @var string
     */
    protected $table = 'calendar_holidays';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'calendar_id',
        'date',
        'name',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'date' => 'immutable_date',
    ];

    /**
     * @return BelongsTo<HolidayCalendar, $this>
     */
    public function calendar(): BelongsTo
    {
        return $this->belongsTo(HolidayCalendar::class, 'calendar_id');
    }
}
