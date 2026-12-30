<?php

declare(strict_types=1);

namespace App\Profitability\Reminders;

/**
 * One pending item of one person: what is missing and where it is solved. Calculated, never stored (R-01).
 */
final readonly class Reminder
{
    public const string MISSING_HOURS = 'missing_hours';

    public const string MEETINGS = 'meetings';

    public const string MONTH = 'month';

    public const string PROJECT_OVER = 'project_over';

    public const string PLAN_MISMATCH = 'plan_mismatch';

    public const string UNPLANNED = 'unplanned';

    public const string REVIEW = 'review';

    public const string CONTRACT_ENDS = 'contract_ends';

    public const string PEOPLE = 'people';

    public const string MANAGERS = 'managers';

    public const string HR = 'hr';

    public function __construct(
        public string $kind,
        public string $title,
        public string $detail,
        public string $action,
        public string $url,
    ) {}

    /**
     * @return array{kind: string, title: string, detail: string, action: string, url: string}
     */
    public function toArray(): array
    {
        return [
            'kind' => $this->kind,
            'title' => $this->title,
            'detail' => $this->detail,
            'action' => $this->action,
            'url' => $this->url,
        ];
    }
}
