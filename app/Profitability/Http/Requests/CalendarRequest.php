<?php

declare(strict_types=1);

namespace App\Profitability\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * The name of a holiday calendar, on create and on rename (D-05). The organization comes from the route;
 * who may write it (Owner and Admin) is the controller's scope check, done before this body is read.
 */
class CalendarRequest extends FormRequest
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
            'name' => ['required', 'string', 'max:120'],
        ];
    }

    public function name(): string
    {
        return trim((string) $this->validated('name'));
    }
}
