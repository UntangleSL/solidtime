<?php

declare(strict_types=1);

namespace App\Profitability\Models;

use App\Models\Concerns\HasUuids;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Which member a person of the HR app is (N-02). Holds no personal data of its own.
 *
 * Deliberately not audited and not in Filament.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $hr_id
 * @property string|null $member_id null once the member was removed in solidtime
 * @property string $contract_type
 * @property CarbonImmutable|null $type_changed_on
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class HrPerson extends Model
{
    use HasUuids;

    /**
     * @var string
     */
    protected $table = 'hr_people';

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'type_changed_on' => 'immutable_date',
    ];
}
