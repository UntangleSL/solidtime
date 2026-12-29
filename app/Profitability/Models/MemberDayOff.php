<?php

declare(strict_types=1);

namespace App\Profitability\Models;

use App\Models\Concerns\HasUuids;
use App\Models\Member;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A range of whole days off of one person (D-06), both ends inclusive local dates. Days off never create
 * time entries (D-08); they only lower the person's available hours.
 *
 * organization_id is set by code from the route organization, never from request input.
 *
 * Deliberately not audited and not in Filament: it is HR data of the profitability module.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $member_id
 * @property CarbonImmutable $starts_on
 * @property CarbonImmutable $ends_on
 * @property bool $from_hr
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Member $member
 */
class MemberDayOff extends Model
{
    use HasUuids;

    /**
     * @var string
     */
    protected $table = 'member_days_off';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'member_id',
        'starts_on',
        'ends_on',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'starts_on' => 'immutable_date',
        'ends_on' => 'immutable_date',
        'from_hr' => 'boolean',
    ];

    /**
     * @return BelongsTo<Member, $this>
     */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'member_id');
    }
}
