import AppLogoIcon from '@/components/app-logo-icon';
import { AppearanceToggle } from '@/components/appearance-toggle';
import { LanguageSwitcher } from '@/components/language-switcher';
import { useTrans } from '@/lib/i18n';
import type { AuthLayoutProps } from '@/types';

/**
 * The sign-in shell. The portal has no public pages, so this is the first
 * thing every visitor sees — and the only place it gets to say what it is
 * for before asking for a password.
 *
 * The form sits on a white card over the tinted page, the same way every
 * other screen puts its content on a card: a form floating directly on the
 * background has no edges, and a field inside it none either.
 */
export default function AuthSimpleLayout({
    children,
    title,
    description,
}: AuthLayoutProps) {
    const { t } = useTrans();

    return (
        <div className="bg-background relative flex min-h-svh flex-col items-center justify-center gap-6 p-4 sm:p-6 md:p-10">
            <div
                aria-hidden="true"
                className="from-primary/10 pointer-events-none absolute inset-x-0 top-0 h-72 bg-gradient-to-b to-transparent"
            />

            <div className="absolute top-4 right-4 flex items-center gap-1">
                <AppearanceToggle />
                <LanguageSwitcher />
            </div>

            <div className="relative w-full max-w-md">
                <div className="flex flex-col items-center gap-4 text-center">
                    <AppLogoIcon className="size-14" />

                    <div className="space-y-2">
                        <p className="text-muted-foreground text-xs font-medium tracking-[0.18em] uppercase">
                            e-accountant
                        </p>
                        <p className="text-lg font-semibold tracking-tight text-balance sm:text-xl">
                            {t('auth.tagline')}
                        </p>
                        <p className="text-muted-foreground mx-auto max-w-sm text-sm text-balance">
                            {t('auth.tagline_body')}
                        </p>
                    </div>
                </div>

                <div className="bg-card border-border mt-7 rounded-xl border p-6 shadow-sm sm:p-8">
                    <div className="mx-auto flex max-w-sm flex-col gap-6">
                        <div className="space-y-1.5 text-center">
                            <h1 className="text-xl font-semibold">{title}</h1>
                            {description && (
                                <p className="text-muted-foreground text-sm text-balance">
                                    {description}
                                </p>
                            )}
                        </div>

                        {children}
                    </div>
                </div>

                <p className="text-muted-foreground mt-6 text-center text-xs text-balance">
                    {t('auth.no_account')}
                </p>
            </div>
        </div>
    );
}
