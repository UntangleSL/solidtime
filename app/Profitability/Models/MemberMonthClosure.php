<?php

declare(strict_types=1);

namespace App\Profitability\Models;

use App\Models\Concerns\HasUuids;
use App\Models\Member;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A month one person closed before it closed by itself (D-03, P-05). Reopening deletes the row; the
 * automatic close writes nothing, because month states are derived from dates.
 *
 * organization_id is set by code from the route organization, never from request input.
 *
 * Deliberately not audited and not in Filament.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $member_id
 * @property CarbonImmutable $month
 * @property CarbonImmutable $closed_at
 * @property string|null $closed_by_user_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Member $member
 * @property-read User|null $closedByUser
 */
class MemberMonthClosure extends Model
{
    use HasUuids;

    /**
     * @var string
     */
    protected $table = 'member_month_closures';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'member_id',
        'month',
        'closed_at',
        'closed_by_user_id',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'month' => 'immutable_date',
        'closed_at' => 'immutable_datetime',
    ];

    /**
     * @return BelongsTo<Member, $this>
     */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'member_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function closedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by_user_id');
    }
}
