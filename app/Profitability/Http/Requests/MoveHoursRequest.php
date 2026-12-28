<?php

declare(strict_types=1);

namespace App\Profitability\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The body of "Move hours" (P-03, P-06): which of the caller's own entries go to which project. Any
 * non-placeholder member sends it, for their own entries only; MoveHoursController resolves the member and
 * the month before this body is read, and MoveHoursService checks every id against them.
 *
 * `seconds` moves only part of one entry, so it is refused with several ids. Its lower and upper bounds are
 * judged by the service, which answers them with the hours of the entry.
 */
class MoveHoursRequest extends FormRequest
{
    /**
     * The most entries one request moves: more than one per quarter of an hour, day and night, in the
     * longest month (2976), so "select all" of any real month fits. The dialog has no limit of its own.
     */
    public const int MAX_ENTRIES = 3000;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $ids = $this->input('entry_ids');
        $single = is_array($ids) && count($ids) === 1;

        return [
            'entry_ids' => ['required', 'array', 'list', 'min:1', 'max:'.self::MAX_ENTRIES],
            'entry_ids.*' => ['required', 'string', 'uuid', 'distinct'],
            'project_id' => ['required', 'string', 'uuid'],
            'task_id' => ['nullable', 'string', 'uuid'],
            'seconds' => ['nullable', 'integer', 'min:1', Rule::prohibitedIf(! $single)],
        ];
    }

    /**
     * @return list<string>
     */
    public function entryIds(): array
    {
        /** @var list<string> $ids */
        $ids = $this->validated('entry_ids');

        return $ids;
    }

    public function projectId(): string
    {
        return (string) $this->validated('project_id');
    }

    public function taskId(): ?string
    {
        $taskId = $this->validated('task_id');

        return is_string($taskId) ? $taskId : null;
    }

    public function seconds(): ?int
    {
        $seconds = $this->validated('seconds');

        return $seconds === null ? null : (int) $seconds;
    }
}
