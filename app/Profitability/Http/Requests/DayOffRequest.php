<?php

declare(strict_types=1);

namespace App\Profitability\Http\Requests;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * A range of whole days, both ends inclusive local dates (D-06): the days off of one person, and the base
 * of an Admin absence override (OverrideRequest). Who the range belongs to comes from the route (the
 * caller's own member on the /me routes, a member of the route organization on the admin routes) and is
 * resolved by the controller before this body is read.
 *
 * A range may span at most MAX_DAYS calendar days, so no input can make the weekday walks long.
 */
class DayOffRequest extends FormRequest
{
    /** The longest range, in calendar days, both ends included. */
    public const int MAX_DAYS = 366;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            // Local calendar dates, bounded so a typo cannot store a range in year 20270
            'starts_on' => ['required', 'string', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before_or_equal:2100-12-31'],
            'ends_on' => ['required', 'string', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before_or_equal:2100-12-31'],
        ];
    }

    /**
     * The order of the two ends and the length of the range, once both dates are valid on their own.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->has('starts_on') || $validator->errors()->has('ends_on')) {
                return;
            }

            $start = $this->parseDate((string) $this->input('starts_on'));
            $end = $this->parseDate((string) $this->input('ends_on'));
            if ($start === null || $end === null) {
                return;
            }

            if ($end->lessThan($start)) {
                $validator->errors()->add('ends_on', __('profitability.days_off.errors.end_before_start'));

                return;
            }

            $last = $start->addDays(self::MAX_DAYS - 1);
            if ($end->greaterThan($last)) {
                $validator->errors()->add('ends_on', __('validation.before_or_equal', [
                    'attribute' => 'ends on',
                    'date' => $last->format('Y-m-d'),
                ]));
            }
        });
    }

    public function startsOn(): string
    {
        return (string) $this->validated('starts_on');
    }

    public function endsOn(): string
    {
        return (string) $this->validated('ends_on');
    }

    private function parseDate(string $value): ?CarbonImmutable
    {
        // Only called once date_format:Y-m-d passed
        return CarbonImmutable::createFromFormat('!Y-m-d', $value, 'UTC');
    }
}
