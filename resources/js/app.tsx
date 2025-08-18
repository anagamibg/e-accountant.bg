import { createInertiaApp } from '@inertiajs/react';
import { Toaster } from '@/components/ui/sonner';
import { TooltipProvider } from '@/components/ui/tooltip';
import { initializeTheme } from '@/hooks/use-appearance';
import AppLayout from '@/layouts/app-layout';
import AuthLayout from '@/layouts/auth-layout';
import SettingsLayout from '@/layouts/settings/layout';
import { fallbackLocale, loadTranslations } from '@/lib/i18n';

const appName = import.meta.env.VITE_APP_NAME || 'e-accountant';

/**
 * The language the server rendered this page in.
 *
 * Read out of the page payload in the markup rather than from a prop,
 * because the strings have to be in hand before the first component renders
 * and props are not available until Inertia has started.
 */
function initialLocale(): string {
    try {
        const payload =
            document.querySelector('script[data-page]')?.textContent;

        return (
            (JSON.parse(payload ?? '{}') as { props?: { locale?: string } })
                .props?.locale ?? fallbackLocale
        );
    } catch {
        return fallbackLocale;
    }
}

void boot();

async function boot() {
    // Before the application mounts, so nothing is ever drawn with the keys
    // instead of the words.
    await loadTranslations(initialLocale());

    await start();
}

function start() {
    return createInertiaApp({
        title: (title) => (title ? `${title} - ${appName}` : appName),
        layout: (name) => {
            switch (true) {
                // The landing page is the only screen with no portal around it:
                // it is what a visitor sees before there is an account to frame.
                case name === 'home':
                    return undefined;
                case name.startsWith('auth/'):
                    return AuthLayout;
                case name.startsWith('settings/'):
                    return [AppLayout, SettingsLayout];
                default:
                    return AppLayout;
            }
        },
        strictMode: true,
        withApp(app) {
            return (
                <TooltipProvider delayDuration={0}>
                    {app}
                    <Toaster />
                </TooltipProvider>
            );
        },
        progress: {
            color: '#1760d9',
        },
    });
}

// This will set light / dark mode on load...
initializeTheme();
