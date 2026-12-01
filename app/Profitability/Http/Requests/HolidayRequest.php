<?php

declare(strict_types=1);

namespace App\Profitability\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * One whole-day named holiday of a holiday calendar (D-05). The calendar comes from the route and is
 * looked up inside the route organization; who may write it (Owner and Admin) is the controller's scope
 * check, done before this body is read.
 */
class HolidayRequest extends FormRequest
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
            // A local calendar date, bounded so a typo cannot store a holiday in year 20270
            'date' => ['required', 'string', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before_or_equal:2100-12-31'],
            'name' => ['required', 'string', 'max:120'],
        ];
    }

    public function holidayDate(): string
    {
        return (string) $this->validated('date');
    }

    public function name(): string
    {
        return trim((string) $this->validated('name'));
    }
}
