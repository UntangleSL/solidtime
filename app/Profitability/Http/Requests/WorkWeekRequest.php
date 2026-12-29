<?php

declare(strict_types=1);

namespace App\Profitability\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * A new dated working week with its chargeability target for one member (D-13, CHRG-01). The member
 * comes from the route and is looked up inside the route organization; who may write it (Owner and
 * Admin) is the controller's scope check.
 *
 * With no_minimum the person has no minimum hours from that date on (O-01) and both figures may be left
 * out; an ordinary working week needs both.
 */
class WorkWeekRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'effective_from' => ['required', 'string', 'date_format:Y-m-d'],
            'no_minimum' => ['sometimes', 'boolean'],
            // 0 to 168 hours a week, in seconds
            'weekly_seconds' => ['required_unless:no_minimum,true', 'nullable', 'integer', 'min:0', 'max:604800'],
            'target_percent' => ['required_unless:no_minimum,true', 'nullable', 'integer', 'min:0', 'max:100'],
        ];
    }

    public function effectiveFrom(): string
    {
        return (string) $this->validated('effective_from');
    }

    public function noMinimum(): bool
    {
        return $this->boolean('no_minimum');
    }

    /**
     * 0 when left out, which only a row without minimum hours can do.
     */
    public function weeklySeconds(): int
    {
        return (int) $this->validated('weekly_seconds');
    }

    /**
     * Null when left out, which only a row without minimum hours can do.
     */
    public function targetPercent(): ?int
    {
        $target = $this->validated('target_percent');

        return $target === null ? null : (int) $target;
    }
}
