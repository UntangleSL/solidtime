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
 * How many days the people of one organization have to close a month and how many days the project
 * review lasts (P-07), from a month on. One row applies until the next one, so changing the lengths
 * never reopens an earlier month (O-07). Without a row the lengths are 7 and 23 days.
 *
 * organization_id is set by code from the route organization, never from request input.
 *
 * Deliberately not audited and not in Filament, like the other profitability configuration.
 *
 * @property string $id
 * @property string $organization_id
 * @property CarbonImmutable $from_month
 * @property int $close_days
 * @property int $review_days
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Organization $organization
 */
class ClosingLength extends Model
{
    use HasUuids;

    /**
     * @var string
     */
    protected $table = 'profitability_closing_lengths';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'from_month',
        'close_days',
        'review_days',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'from_month' => 'immutable_date',
        'close_days' => 'integer',
        'review_days' => 'integer',
    ];

    /**
     * @return BelongsTo<Organization, $this>
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'organization_id');
    }
}
