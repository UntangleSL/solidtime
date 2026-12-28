<?php

declare(strict_types=1);

namespace App\Profitability\Exceptions;

use App\Exceptions\Api\ApiException;
use App\Profitability\Closing\ClosingCopy;
use Override;

/**
 * A write to closed time was refused. Thrown by ClosedMonthGuard before any SQL; core renders it as
 * 400 {error, key, message}, and the Outlook conversion catches it per meeting like every ApiException.
 * The message lives in the module's own lang file (profitability.closing.errors), not in core's
 * exceptions file.
 */
class ClosedMonthException extends ApiException
{
    public const string KEY = 'time_entry_month_closed';

    /**
     * @param  'closed'|'review'|'final'|'other_person'|'absence_project'|'needs_project'  $reason
     * @param  string  $month  The locked local month, YYYY-MM-01
     */
    public function __construct(
        private readonly string $reason,
        private readonly string $month,
    ) {
        parent::__construct();
    }

    #[Override]
    public function getTranslatedMessage(): string
    {
        return ClosingCopy::text('profitability.closing.errors.'.$this->reason, [
            'month' => ClosingCopy::month($this->month),
        ]);
    }

    /**
     * A refused save is expected behaviour, not an error to log.
     *
     * @return bool true means the exception handler will not report it again
     */
    #[Override]
    public function report(): bool
    {
        return true;
    }
}
