<?php

declare(strict_types=1);

namespace App\Profitability\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * The holiday calendar one person follows (D-05, D-13): a calendar id, or null for "No calendar". The
 * member comes from the route; whether the calendar belongs to the route organization is the
 * controller's check (a foreign id is a 422 on calendar_id, never a write).
 */
class PersonCalendarRequest extends FormRequest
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
            'calendar_id' => ['present', 'nullable', 'string', 'uuid'],
        ];
    }

    public function calendarId(): ?string
    {
        $value = $this->validated('calendar_id');

        return $value === null ? null : (string) $value;
    }
}
