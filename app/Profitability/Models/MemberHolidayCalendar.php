<?php

declare(strict_types=1);

namespace App\Profitability\Models;

use App\Models\Concerns\HasUuids;
use App\Models\Member;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * The holiday calendar one person follows (D-05, D-13): at most one per member and undated, so changing
 * it changes the person's past and future availability alike. Deleting the calendar deletes the link and
 * the person has "No calendar".
 *
 * organization_id is set by code from the route organization, never from request input.
 *
 * Deliberately not audited and not in Filament: it is planning data of the profitability module.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $member_id
 * @property string $calendar_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Member $member
 * @property-read HolidayCalendar $calendar
 */
class MemberHolidayCalendar extends Model
{
    use HasUuids;

    /**
     * @var string
     */
    protected $table = 'member_holiday_calendars';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'member_id',
        'calendar_id',
    ];

    /**
     * @return BelongsTo<Member, $this>
     */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'member_id');
    }

    /**
     * @return BelongsTo<HolidayCalendar, $this>
     */
    public function calendar(): BelongsTo
    {
        return $this->belongsTo(HolidayCalendar::class, 'calendar_id');
    }
}
