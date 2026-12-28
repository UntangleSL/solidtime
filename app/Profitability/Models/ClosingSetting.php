<?php

declare(strict_types=1);

namespace App\Profitability\Models;

use App\Models\Concerns\HasUuids;
use App\Models\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * From which local month the months of one organization lock (P-09). One row per organization; without a
 * row nothing locks. Written by the migration seed and by Owner/Admin settings.
 *
 * organization_id is set by code from the route organization, never from request input.
 *
 * Deliberately not audited and not in Filament, like the other profitability configuration.
 *
 * @property string $id
 * @property string $organization_id
 * @property CarbonImmutable $first_locked_month
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Organization $organization
 */
class ClosingSetting extends Model
{
    use HasUuids;

    /**
     * @var string
     */
    protected $table = 'profitability_closing_settings';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'first_locked_month',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'first_locked_month' => 'immutable_date',
    ];

    /**
     * @return BelongsTo<Organization, $this>
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'organization_id');
    }
}
