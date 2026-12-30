<?php

declare(strict_types=1);

namespace App\Profitability\Models;

use App\Models\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Which reminder emails one person wants (R-06). No row means both.
 *
 * @property string $id
 * @property string $user_id
 * @property bool $weekly_email
 * @property bool $closing_email
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class ReminderPreference extends Model
{
    use HasUuids;

    /**
     * @var string
     */
    protected $table = 'reminder_preferences';

    /**
     * Mirrors the column defaults, so an unsaved preference reads as "both".
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'weekly_email' => true,
        'closing_email' => true,
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'weekly_email' => 'boolean',
        'closing_email' => 'boolean',
    ];

    public static function of(string $userId): self
    {
        return self::query()->where('user_id', '=', $userId)->first()
            ?? (new self)->forceFill(['user_id' => $userId]);
    }
}
