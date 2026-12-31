import type { Auth } from '@/types/auth';

declare module 'react' {
    // eslint-disable-next-line @typescript-eslint/no-unused-vars
    interface InputHTMLAttributes<T> {
        passwordrules?: string;
    }
}

declare module '@inertiajs/core' {
    export interface InertiaConfig {
        sharedPageProps: {
            name: string;
            timezone: string;
            auth: Auth;
            sidebarOpen: boolean;
            telescope_enabled: boolean;
            horizon_enabled: boolean;
            [key: string]: unknown;
        };
    }
}
