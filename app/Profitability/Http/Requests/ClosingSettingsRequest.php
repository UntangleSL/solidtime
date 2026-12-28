<?php

declare(strict_types=1);

namespace App\Profitability\Http\Requests;

use App\Profitability\Closing\ClosingCopy;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The closing rules an Owner or Admin saves (P-07, UI-D41): how many days people have to close a month, how
 * many days the project review lasts, and the first month that closes (YYYY-MM). Which first months are
 * accepted depends on what is stored, so ClosingSettings::save judges that under its lock.
 */
class ClosingSettingsRequest extends FormRequest
{
    public const int MIN_CLOSE_DAYS = 1;

    /** One close period per month. */
    public const int MAX_CLOSE_DAYS = 28;

    public const int MIN_REVIEW_DAYS = 0;

    public const int MAX_REVIEW_DAYS = 90;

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
            'close_days' => ['required', 'integer', 'min:'.self::MIN_CLOSE_DAYS, 'max:'.self::MAX_CLOSE_DAYS],
            'review_days' => ['required', 'integer', 'min:'.self::MIN_REVIEW_DAYS, 'max:'.self::MAX_REVIEW_DAYS],
            'first_month' => ['required', 'string', 'date_format:Y-m'],
        ];
    }

    /**
     * One text per field, whichever rule fails.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'close_days' => ClosingCopy::text('profitability.admin.closing.errors.close_days'),
            'review_days' => ClosingCopy::text('profitability.admin.closing.errors.review_days'),
            'first_month' => ClosingCopy::text('profitability.admin.closing.errors.first_month'),
        ];
    }

    public function closeDays(): int
    {
        return (int) $this->validated('close_days');
    }

    public function reviewDays(): int
    {
        return (int) $this->validated('review_days');
    }

    /**
     * The first month as YYYY-MM-01.
     */
    public function firstMonth(): string
    {
        return $this->validated('first_month').'-01';
    }
}
