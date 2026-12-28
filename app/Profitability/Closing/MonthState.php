<?php

declare(strict_types=1);

namespace App\Profitability\Closing;

/**
 * The state of one person's month under the closing rules (D-03, P-02). It is always derived from dates
 * by ClosingCalendar and never stored; a null state (months before the first locked month) means that no
 * lock applies. Used by the guard and by the endpoints that show or act on a month.
 */
enum MonthState: string
{
    /** Not closed yet: the person creates, changes and deletes their time. */
    case Open = 'open';

    /** Closed early by the person, who may still reopen it. */
    case Closed = 'closed';

    /** The project review: only the project of the hours can still change. */
    case Review = 'review';

    /** Nothing changes any more, except by Owner or Admin. */
    case Final = 'final';
}
