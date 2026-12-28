<?php

declare(strict_types=1);

namespace App\Profitability\Models;

use App\Models\Concerns\HasUuids;
use App\Models\Member;
use App\Models\Project;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Hours moved to another project after the person's month closed (P-03), so the managers of both
 * projects see the change. Kept here because core's audit trail is off by default. The entry and the two
 * projects have no foreign key: the record outlives them. A null project means the time had none; the id
 * of a deleted project stays and its relation is null.
 *
 * organization_id is set by code from the route organization, never from request input.
 *
 * Deliberately not audited and not in Filament.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $member_id
 * @property CarbonImmutable $month
 * @property string|null $time_entry_id
 * @property string|null $from_project_id
 * @property string|null $to_project_id
 * @property int $seconds
 * @property string|null $moved_by_user_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Member $member
 * @property-read Project|null $fromProject
 * @property-read Project|null $toProject
 * @property-read User|null $movedByUser
 */
class TimeEntryProjectMove extends Model
{
    use HasUuids;

    /**
     * @var string
     */
    protected $table = 'time_entry_project_moves';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'member_id',
        'month',
        'time_entry_id',
        'from_project_id',
        'to_project_id',
        'seconds',
        'moved_by_user_id',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'month' => 'immutable_date',
        'seconds' => 'integer',
    ];

    /**
     * @return BelongsTo<Member, $this>
     */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'member_id');
    }

    /**
     * @return BelongsTo<Project, $this>
     */
    public function fromProject(): BelongsTo
    {
        return $this->belongsTo(Project::class, 'from_project_id');
    }

    /**
     * @return BelongsTo<Project, $this>
     */
    public function toProject(): BelongsTo
    {
        return $this->belongsTo(Project::class, 'to_project_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function movedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'moved_by_user_id');
    }
}
