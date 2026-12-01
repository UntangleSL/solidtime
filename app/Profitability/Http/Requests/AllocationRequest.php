<?php

declare(strict_types=1);

namespace App\Profitability\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * A save of the "Team assignments" card of a project (D-01, D-14): the changed cells (hours per person and
 * calendar month, in seconds) and the people removed from the project. The body never names an
 * organization or a project: both come from the route, and who may write is the controller's scope check
 * (canEditAllocations), which runs before this request is resolved.
 *
 * Whether a member belongs to the organization, whether a raise fits the person's free hours (D-04) and
 * whether a month is already past (D-14) is decided by AllocationService against the stored data, under
 * the per-member lock.
 *
 * Bounds (T-09-19): at most 600 cells and 200 removals, and at most one month of hours (31 x 24 h) per cell.
 */
class AllocationRequest extends FormRequest
{
    public const int MAX_CELLS = 600;

    public const int MAX_REMOVED = 200;

    /** 31 days x 24 h: no calendar month holds more. */
    public const int MAX_SECONDS = 2678400;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, string|ValidationRule>>
     */
    public function rules(): array
    {
        return [
            'cells' => ['present', 'array', 'max:'.self::MAX_CELLS],
            'cells.*' => ['required', 'array:member_id,month,planned_seconds'],
            'cells.*.member_id' => ['required', 'string', 'uuid'],
            'cells.*.month' => ['required', 'string', 'date_format:Y-m-d', 'ends_with:-01'],
            'cells.*.planned_seconds' => ['required', 'integer', 'min:0', 'max:'.self::MAX_SECONDS],
            'removed_member_ids' => ['sometimes', 'array', 'max:'.self::MAX_REMOVED],
            'removed_member_ids.*' => ['required', 'string', 'uuid', 'distinct'],
        ];
    }

    /**
     * A (member, month) pair may appear only once: two values for one cell have no defined meaning.
     *
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }
                $cells = $this->input('cells');
                if (! is_array($cells)) {
                    return;
                }
                $seen = [];
                foreach ($cells as $cell) {
                    if (! is_array($cell) || ! is_string($cell['member_id'] ?? null) || ! is_string($cell['month'] ?? null)) {
                        continue;
                    }
                    $key = mb_strtolower($cell['member_id']).'|'.$cell['month'];
                    if (isset($seen[$key])) {
                        $validator->errors()->add('cells', self::label('validation.distinct', ['attribute' => 'cells']));

                        return;
                    }
                    $seen[$key] = true;
                }
            },
        ];
    }

    /**
     * The changed cells in the order sent (the index is the one the errors are keyed with).
     *
     * @return list<array{member_id: string, month: string, planned_seconds: int}>
     */
    public function cells(): array
    {
        $cells = $this->validated('cells');
        $result = [];
        if (! is_array($cells)) {
            return $result;
        }
        foreach ($cells as $cell) {
            if (! is_array($cell)) {
                continue;
            }
            $seconds = $cell['planned_seconds'] ?? null;
            $result[] = [
                'member_id' => mb_strtolower(is_string($cell['member_id'] ?? null) ? $cell['member_id'] : ''),
                'month' => is_string($cell['month'] ?? null) ? $cell['month'] : '',
                'planned_seconds' => is_numeric($seconds) ? (int) $seconds : 0,
            ];
        }

        return $result;
    }

    /**
     * The members whose rows on the project are cleared from the current month on.
     *
     * @return list<string>
     */
    public function removedMemberIds(): array
    {
        $ids = $this->validated('removed_member_ids');
        if (! is_array($ids)) {
            return [];
        }

        return array_values(array_filter(
            array_map(static fn (mixed $id): string => is_string($id) ? mb_strtolower($id) : '', $ids),
            static fn (string $id): bool => $id !== '',
        ));
    }

    /**
     * @param  array<string, string>  $replace
     */
    private static function label(string $key, array $replace = []): string
    {
        $value = __($key, $replace);

        return is_string($value) ? $value : $key;
    }
}
