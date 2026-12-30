<?php

declare(strict_types=1);

namespace App\Profitability\Models;

use App\Models\Concerns\HasUuids;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Whether an organization sends reminder emails (R-07). No row means no.
 *
 * @property string $id
 * @property string $organization_id
 * @property CarbonImmutable|null $emails_enabled_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class ReminderSetting extends Model
{
    use HasUuids;

    /**
     * @var string
     */
    protected $table = 'reminder_settings';

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'emails_enabled_at' => 'immutable_datetime',
    ];
}
