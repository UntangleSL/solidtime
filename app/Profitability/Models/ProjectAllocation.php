<?php

declare(strict_types=1);

namespace App\Profitability\Models;

use App\Models\Concerns\HasUuids;
use App\Models\Member;
use App\Models\Project;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * The hours planned for one person on one project in one calendar month (D-01), shown as an "assignment"
 * in the UI. month is the first day of the month; a (project, member, month) row is unique. Planned hours
 * never create time entries (D-08).
 *
 * organization_id is set by code from the route organization, never from request input.
 *
 * Deliberately not audited and not in Filament: it is planning data of the profitability module.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $project_id
 * @property string $member_id
 * @property CarbonImmutable $month
 * @property int $planned_seconds
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Project $project
 * @property-read Member $member
 */
class ProjectAllocation extends Model
{
    use HasUuids;

    /**
     * @var string
     */
    protected $table = 'project_allocations';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'project_id',
        'member_id',
        'month',
        'planned_seconds',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'month' => 'immutable_date',
        'planned_seconds' => 'integer',
    ];

    /**
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class, 'project_id');
    }

    /**
     * @return BelongsTo<Member, $this>
     */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'member_id');
    }
}
