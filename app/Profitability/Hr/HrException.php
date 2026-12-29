<?php

declare(strict_types=1);

namespace App\Profitability\Hr;

use RuntimeException;

/**
 * A reason why nothing was read or applied. The message is one of the fixed reasons, never text of the HR
 * app: it is stored, logged and turned into copy.
 */
final class HrException extends RuntimeException
{
    /** The key is missing, wrong or was replaced. */
    public const string KEY = 'key';

    /** No answer, or an error of the HR app. */
    public const string UNAVAILABLE = 'unavailable';

    /** An answer that is not what its documentation says. */
    public const string MALFORMED = 'malformed';

    /** An answer without people. */
    public const string EMPTY = 'empty';

    /** Somebody signed in or was added at the same moment; the next run solves it. */
    public const string CONFLICT = 'conflict';

    public const array REASONS = [self::KEY, self::UNAVAILABLE, self::MALFORMED, self::EMPTY, self::CONFLICT];

    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }
}
