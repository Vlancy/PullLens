import { router } from '@inertiajs/react';
import { useEffect } from 'react';

const COOKIE = 'timezone';
const MAX_AGE_SECONDS = 365 * 24 * 60 * 60;

/**
 * Tell the server which timezone the browser is in, so "today" and per-day reports
 * follow the viewer's day. When it changed (first visit, or travel), the page is
 * reloaded once because it was rendered for the wrong day.
 */
export function useTimezoneSync(): void {
    useEffect(() => {
        const timezone = Intl.DateTimeFormat().resolvedOptions().timeZone;

        if (!timezone) {
            return;
        }

        const entry = `${COOKIE}=${encodeURIComponent(timezone)}`;
        const isStored = () => document.cookie.split('; ').includes(entry);

        if (isStored()) {
            return;
        }

        document.cookie = `${entry};path=/;max-age=${MAX_AGE_SECONDS};SameSite=Lax`;

        // Cookies may be blocked; reloading would then change nothing.
        if (isStored()) {
            router.reload();
        }
    }, []);
}
