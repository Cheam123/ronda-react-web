/**
 * Dates and times as the whole app writes them, matching the server's PHP
 * formats: "4 Dec 2026" (j M Y), "3:40 PM" (g:i A), "4 Dec 2026, 3:40 PM".
 *
 * Built by hand rather than with Intl: en-GB writes September as "Sept" and
 * times as "3:40 pm", so pages formatting in the browser drifted from the
 * labels the server sends. Times are the browser's local time, which for
 * Ronda's users is the app's timezone (Malaysia).
 */

const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

type DateInput = Date | string | number | null | undefined;

/**
 * A Date from what the server sends. "2026-12-04" is that calendar day here,
 * not midnight UTC; "2026-12-04 15:40:00" is local time; ISO strings and
 * timestamps are taken as they are. Null when it can't be read.
 */
export function toDate(value: DateInput): Date | null {
    if (value === null || value === undefined || value === '') return null;
    if (value instanceof Date) return Number.isNaN(value.getTime()) ? null : value;

    let date: Date;
    if (typeof value === 'number') {
        date = new Date(value);
    } else if (/^\d{4}-\d{2}-\d{2}$/.test(value)) {
        date = new Date(`${value}T00:00:00`);
    } else if (/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}(:\d{2})?$/.test(value)) {
        date = new Date(value.replace(' ', 'T'));
    } else {
        date = new Date(value);
    }

    return Number.isNaN(date.getTime()) ? null : date;
}

/** "4 Dec 2026" */
export function formatDate(value: DateInput): string {
    const date = toDate(value);
    return date ? `${date.getDate()} ${MONTHS[date.getMonth()]} ${date.getFullYear()}` : '';
}

/** "4 Dec" */
export function formatDayMonth(value: DateInput): string {
    const date = toDate(value);
    return date ? `${date.getDate()} ${MONTHS[date.getMonth()]}` : '';
}

/** "December 2026" */
export function formatMonthYear(value: DateInput): string {
    const date = toDate(value);
    return date ? `${date.toLocaleString('en-GB', { month: 'long' })} ${date.getFullYear()}` : '';
}

/** "3:40 PM" from a date, or from a time of day ("15:40" or "15:40:33"). */
export function formatTime(value: DateInput): string {
    if (typeof value === 'string' && /^\d{1,2}:\d{2}(:\d{2})?$/.test(value)) {
        const [hours, minutes] = value.split(':').map(Number);
        return clock(hours, minutes);
    }

    const date = toDate(value);
    return date ? clock(date.getHours(), date.getMinutes()) : '';
}

/** "4 Dec 2026, 3:40 PM" */
export function formatDateTime(value: DateInput): string {
    const date = toDate(value);
    return date ? `${formatDate(date)}, ${formatTime(date)}` : '';
}

/** "4 Dec 2026, 3:40 PM" from a date column and an optional time column; "4 Dec 2026" without a time. */
export function formatDateAndTime(date: string | null | undefined, time: string | null | undefined): string {
    if (!date) return '';
    return time ? `${formatDate(date.slice(0, 10))}, ${formatTime(time)}` : formatDate(date.slice(0, 10));
}

/** "2026-12-04": today (or `days` from today) as a date input's value, in local time. */
export function isoDay(days = 0): string {
    const date = new Date(Date.now() + days * 86_400_000);
    const pad = (n: number) => String(n).padStart(2, '0');
    return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`;
}

function clock(hours: number, minutes: number): string {
    return `${hours % 12 || 12}:${String(minutes).padStart(2, '0')} ${hours < 12 ? 'AM' : 'PM'}`;
}
