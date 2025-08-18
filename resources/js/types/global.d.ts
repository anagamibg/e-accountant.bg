import type { Auth } from '@/types/auth';

declare module 'react' {
    interface InputHTMLAttributes<T> {
        passwordrules?: string;
    }
}

declare module '@inertiajs/core' {
    export interface InertiaConfig {
        sharedPageProps: {
            name: string;
            auth: Auth;
            locale: string;
            locales: Record<string, string>;
            flash: {
                success?: string | null;
                error?: string | null;
                status?: string | null;
            };
            sidebarOpen: boolean;
            [key: string]: unknown;
        };
    }
}
