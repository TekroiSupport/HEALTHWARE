/**
 * A date as YYYY-MM-DD in the user's own time zone, `days` from today.
 * (toISOString() gives the UTC date, which before 05:30 in India is yesterday.)
 */
export function localDate(days = 0) {
    const d = new Date();
    d.setDate(d.getDate() + days);
    const pad = (n) => String(n).padStart(2, '0');
    return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
}
