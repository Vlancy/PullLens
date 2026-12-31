/** The clock time of an ISO timestamp in the given timezone, e.g. "09:15 AM". */
export function formatTime(iso: string | null, timezone: string): string {
    if (!iso) {
        return '-';
    }

    return new Date(iso).toLocaleTimeString(undefined, {
        hour: '2-digit',
        minute: '2-digit',
        timeZone: timezone,
    });
}
