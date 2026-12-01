import dayjs from 'dayjs';

// The six-month window of the project assignments card and the Occupancy tab (UI-D19): six
// consecutive months, arrows move six months, the default starts at the current month. "Now" always
// comes from the server (`meta.current_month`), never from the browser clock, so the window and the
// past/current marks agree with the server's time zone. Pure: no Vue, no request.

export const WINDOW_SIZE = 6;

const EN_DASH = '–';

/** Year and zero-based month of `YYYY-MM` or `YYYY-MM-DD`; null when malformed. */
function parse(month: string): { year: number; month: number } | null {
    const match = /^(\d{4})-(\d{2})/.exec(month);
    if (!match) return null;
    const monthNumber = Number(match[2]);
    if (monthNumber < 1 || monthNumber > 12) return null;
    return { year: Number(match[1]), month: monthNumber - 1 };
}

function format(year: number, month: number): string {
    return `${String(year).padStart(4, '0')}-${String(month + 1).padStart(2, '0')}`;
}

/** `YYYY-MM` of a `YYYY-MM` or `YYYY-MM-DD` value (a malformed value is returned unchanged). */
export function monthKey(month: string): string {
    const parsed = parse(month);
    return parsed ? format(parsed.year, parsed.month) : month;
}

/**
 * The window start `from` (`YYYY-MM`, a `YYYY-MM-DD` is accepted) moved by whole months; negative
 * deltas move back, across year boundaries. A malformed value is returned unchanged.
 */
export function shiftWindow(from: string, delta: number): string {
    const parsed = parse(from);
    if (!parsed) return from;
    const index = parsed.year * 12 + parsed.month + Math.trunc(delta);
    return format(Math.floor(index / 12), ((index % 12) + 12) % 12);
}

/** The six months of the window starting at `from`, as `YYYY-MM-01`. */
export function windowMonths(from: string): string[] {
    if (!parse(from)) return [];
    return Array.from({ length: WINDOW_SIZE }, (_, offset) => `${shiftWindow(from, offset)}-01`);
}

/**
 * The window label (UI-SPEC "Month window"): `MMM – MMM YYYY` within one year (`Mar – Aug 2027`),
 * `MMM YYYY – MMM YYYY` across a year boundary (`Nov 2027 – Apr 2028`). Empty for no months.
 */
export function windowLabel(months: readonly string[]): string {
    const first = months[0];
    const last = months[months.length - 1];
    if (first === undefined || last === undefined) return '';
    const start = dayjs(`${monthKey(first)}-01`);
    const end = dayjs(`${monthKey(last)}-01`);
    if (start.isSame(end, 'month')) return start.format('MMM YYYY');
    if (start.year() === end.year()) {
        return `${start.format('MMM')} ${EN_DASH} ${end.format('MMM YYYY')}`;
    }
    return `${start.format('MMM YYYY')} ${EN_DASH} ${end.format('MMM YYYY')}`;
}

/** Whether `month` lies before the server's current month (both `YYYY-MM` or `YYYY-MM-DD`). */
export function isPastMonth(month: string, currentMonth: string): boolean {
    return monthKey(month) < monthKey(currentMonth);
}

/** Whether `month` is the server's current month (both `YYYY-MM` or `YYYY-MM-DD`). */
export function isCurrentMonth(month: string, currentMonth: string): boolean {
    return monthKey(month) === monthKey(currentMonth);
}
