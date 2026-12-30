<?php

declare(strict_types=1);

namespace App\Profitability\Mail;

use App\Profitability\Closing\ClosingCopy;
use App\Profitability\Reminders\Reminder;
use App\Profitability\Reminders\ReminderCopy;
use Illuminate\Mail\Mailable;

/**
 * A reminder email (R-05): the pending items as short lines and one button. The items carry no money and
 * no meeting titles.
 */
class ReminderMail extends Mailable
{
    public const string WEEKLY = 'weekly';

    public const string CLOSING = 'closing';

    /** Longer lists are cut: the page shows them all. */
    public const int MAX_ITEMS = 10;

    /**
     * @param  list<Reminder>  $items
     */
    public function __construct(
        public readonly string $kind,
        public readonly array $items,
    ) {}

    /**
     * Build the message.
     */
    public function build(): self
    {
        $first = $this->items[0] ?? null;
        $title = $this->kind === self::CLOSING && $first !== null
            ? $first->title
            : ReminderCopy::counted('profitability.reminders.mail.weekly.', count($this->items));
        $hidden = max(0, count($this->items) - self::MAX_ITEMS);

        return $this->markdown('emails.profitability-reminder', [
            'title' => $title,
            'intro' => match (true) {
                $first === null => ClosingCopy::text('profitability.reminders.mail.test_line'),
                $this->kind === self::CLOSING => ClosingCopy::text('profitability.reminders.mail.closing_line'),
                default => null,
            },
            'shown' => array_slice($this->items, 0, self::MAX_ITEMS),
            'more' => $hidden === 0 ? null : ClosingCopy::text('profitability.reminders.mail.more', ['n' => (string) $hidden]),
            'pageUrl' => url('notifications'),
            'profileUrl' => route('profile.show'),
        ])->subject($first === null ? ClosingCopy::text('profitability.reminders.emails.title') : $title);
    }
}
