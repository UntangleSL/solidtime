<?php

declare(strict_types=1);

namespace App\Profitability\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * A save of one person's allocations panel in the Occupancy tab (owner request 2026-12-03, D-01, D-14):
 * the changed cells (hours per project and calendar month, in seconds) and the projects removed from the
 * person. The body never names an organization or a member: both come from the route. Who may write, and
 * on which projects, is the controller's scope check (canViewOccupancy, then canEditAllocations for every
 * project the body names), which runs before this request is resolved.
 *
 * Whether a raise fits the person's free hours (D-04) and whether a month is already past (D-14) is
 * decided by AllocationService::saveForMember against the stored data, under the per-member lock.
 *
 * Bounds (T-ftv-07): the same as AllocationRequest, at most 600 cells and 200 removals, and at most one
 * month of hours (31 x 24 h) per cell.
 */
class PersonAllocationRequest extends FormRequest
{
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
            'cells' => ['present', 'array', 'max:'.AllocationRequest::MAX_CELLS],
            'cells.*' => ['required', 'array:project_id,month,planned_seconds'],
            'cells.*.project_id' => ['required', 'string', 'uuid'],
            'cells.*.month' => ['required', 'string', 'date_format:Y-m-d', 'ends_with:-01'],
            'cells.*.planned_seconds' => ['required', 'integer', 'min:0', 'max:'.AllocationRequest::MAX_SECONDS],
            'removed_project_ids' => ['sometimes', 'array', 'max:'.AllocationRequest::MAX_REMOVED],
            'removed_project_ids.*' => ['required', 'string', 'uuid', 'distinct'],
        ];
    }

    /**
     * A (project, month) pair may appear only once, and a project may not be both edited and removed in
     * the same save (DC-6): either has no defined meaning.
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
                $projects = [];
                foreach ($cells as $cell) {
                    if (! is_array($cell) || ! is_string($cell['project_id'] ?? null) || ! is_string($cell['month'] ?? null)) {
                        continue;
                    }
                    $projectId = mb_strtolower($cell['project_id']);
                    $key = $projectId.'|'.$cell['month'];
                    if (isset($seen[$key])) {
                        $validator->errors()->add('cells', self::label('validation.distinct', ['attribute' => 'cells']));

                        return;
                    }
                    $seen[$key] = true;
                    $projects[$projectId] = true;
                }

                $removed = $this->input('removed_project_ids');
                if (! is_array($removed)) {
                    return;
                }
                foreach ($removed as $projectId) {
                    if (is_string($projectId) && isset($projects[mb_strtolower($projectId)])) {
                        $validator->errors()->add('removed_project_ids', self::label('validation.distinct', ['attribute' => 'removed project ids']));

                        return;
                    }
                }
            },
        ];
    }

    /**
     * The changed cells in the order sent (the index is the one the errors are keyed with).
     *
     * @return list<array{project_id: string, month: string, planned_seconds: int}>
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
                'project_id' => mb_strtolower(is_string($cell['project_id'] ?? null) ? $cell['project_id'] : ''),
                'month' => is_string($cell['month'] ?? null) ? $cell['month'] : '',
                'planned_seconds' => is_numeric($seconds) ? (int) $seconds : 0,
            ];
        }

        return $result;
    }

    /**
     * The projects whose rows of this person are cleared from the current month on.
     *
     * @return list<string>
     */
    public function removedProjectIds(): array
    {
        $ids = $this->validated('removed_project_ids');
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
