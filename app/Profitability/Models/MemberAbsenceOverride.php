<?php

declare(strict_types=1);

namespace App\Profitability\Models;

use App\Models\Concerns\HasUuids;
use App\Models\Member;
use App\Profitability\Enums\AbsenceOverrideKind;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A range of whole days of one person that an Admin marks as working or as an extra day off (D-07, D-11),
 * both ends inclusive local dates. The person's assigned calendar is not changed.
 *
 * organization_id is set by code from the route organization, never from request input.
 *
 * Deliberately not audited and not in Filament: it is HR data of the profitability module and its note is
 * for Owner and Admin only.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $member_id
 * @property AbsenceOverrideKind $kind
 * @property CarbonImmutable $starts_on
 * @property CarbonImmutable $ends_on
 * @property string|null $note
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Member $member
 */
class MemberAbsenceOverride extends Model
{
    use HasUuids;

    /**
     * @var string
     */
    protected $table = 'member_absence_overrides';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'member_id',
        'kind',
        'starts_on',
        'ends_on',
        'note',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'kind' => AbsenceOverrideKind::class,
        'starts_on' => 'immutable_date',
        'ends_on' => 'immutable_date',
    ];

    /**
     * @return BelongsTo<Member, $this>
     */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'member_id');
    }
}
