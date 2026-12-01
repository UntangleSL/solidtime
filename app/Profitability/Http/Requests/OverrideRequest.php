<?php

declare(strict_types=1);

namespace App\Profitability\Http\Requests;

use App\Profitability\Enums\AbsenceOverrideKind;
use Illuminate\Validation\Rule;

/**
 * One absence override of a person, set by an Admin (D-07, D-11): a range of whole days that are working
 * days ("works") or extra days off ("day_off"), with an optional note for Owner and Admin only. The range
 * rules (dates, order, at most 366 days) are those of DayOffRequest. The member comes from the route and
 * is looked up inside the route organization by the controller, after its scope check.
 */
class OverrideRequest extends DayOffRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'kind' => ['required', 'string', Rule::enum(AbsenceOverrideKind::class)],
            'note' => ['nullable', 'string', 'max:120'],
        ];
    }

    public function kind(): AbsenceOverrideKind
    {
        return AbsenceOverrideKind::from((string) $this->validated('kind'));
    }

    /**
     * The note trimmed; an empty note is null.
     */
    public function note(): ?string
    {
        $note = $this->validated('note');
        if (! is_string($note)) {
            return null;
        }
        $note = trim($note);

        return $note === '' ? null : $note;
    }
}
