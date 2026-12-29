<?php

declare(strict_types=1);

namespace App\Profitability\Models;

use App\Models\Concerns\HasUuids;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * State of the HR app connection of one organization: whether the hourly run is on and how the last read
 * went.
 *
 * @property string $id
 * @property string $organization_id
 * @property CarbonImmutable|null $enabled_at
 * @property CarbonImmutable|null $last_success_at
 * @property CarbonImmutable|null $last_failure_at
 * @property string|null $last_failure_reason one of HrException::REASONS
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class HrSync extends Model
{
    use HasUuids;

    /**
     * @var string
     */
    protected $table = 'hr_syncs';

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'enabled_at' => 'immutable_datetime',
        'last_success_at' => 'immutable_datetime',
        'last_failure_at' => 'immutable_datetime',
    ];
}
