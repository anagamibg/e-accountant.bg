import { Link } from '@inertiajs/react';
import { Menu, X } from 'lucide-react';
import { useEffect, useState } from 'react';
import AppLogoIcon from '@/components/app-logo-icon';
import { AppearanceToggle } from '@/components/appearance-toggle';
import { LanguageSwitcher } from '@/components/language-switcher';
import { Button } from '@/components/ui/button';
import { useTrans } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import { login } from '@/routes';

/**
 * The section links need a wide screen: the Bulgarian names are long enough
 * that at tablet width the row wrapped and pushed the sign-in button off the
 * edge. Below that they live in the panel behind the button.
 */
const SECTIONS = [
    { href: '#features', label: 'home.nav.features' },
    { href: '#how', label: 'home.nav.how' },
    { href: '#security', label: 'home.nav.security' },
    { href: '#faq', label: 'home.nav.faq' },
];

/**
 * The bar at the top: a floating pill on a wide screen, a sheet on a narrow
 * one. It goes solid once the page has been scrolled, so the links stay
 * readable over whatever is passing underneath.
 */
export function LandingNav() {
    const { t } = useTrans();
    const [scrolled, setScrolled] = useState(false);
    const [open, setOpen] = useState(false);

    useEffect(() => {
        const onScroll = () => setScrolled(window.scrollY > 12);

        onScroll();
        window.addEventListener('scroll', onScroll, { passive: true });

        return () => window.removeEventListener('scroll', onScroll);
    }, []);

    return (
        <header className="fixed inset-x-0 top-0 z-50 px-4 pt-3 sm:px-6 sm:pt-4">
            <nav
                className={cn(
                    'mx-auto flex max-w-6xl items-center gap-3 rounded-xl border px-3 py-2 transition-[background-color,box-shadow,border-color] duration-300 sm:px-4',
                    scrolled
                        ? 'bg-card/85 border-border shadow-sm backdrop-blur-md'
                        : 'border-transparent bg-transparent',
                )}
            >
                <a
                    href="#top"
                    className="flex shrink-0 items-center gap-2"
                    aria-label="e-accountant"
                >
                    <AppLogoIcon className="size-8" />
                    <span className="text-base font-semibold tracking-tight">
                        e-accountant
                    </span>
                </a>

                <div className="mx-auto hidden items-center gap-1 lg:flex">
                    {SECTIONS.map((item) => (
                        <a
                            key={item.href}
                            href={item.href}
                            className="text-muted-foreground hover:text-foreground hover:bg-muted rounded-md px-3 py-1.5 text-sm font-medium transition-colors"
                        >
                            {t(item.label)}
                        </a>
                    ))}
                </div>

                <div className="ml-auto flex items-center gap-1 lg:ml-0">
                    <div className="hidden items-center gap-1 sm:flex">
                        <AppearanceToggle />
                        <LanguageSwitcher />
                    </div>

                    <Button asChild size="sm" className="ml-1">
                        <Link href={login()}>{t('home.nav.login')}</Link>
                    </Button>

                    <Button
                        variant="ghost"
                        size="icon"
                        className="lg:hidden"
                        aria-expanded={open}
                        aria-label={t('home.nav.menu')}
                        onClick={() => setOpen((value) => !value)}
                    >
                        {open ? (
                            <X className="size-5" />
                        ) : (
                            <Menu className="size-5" />
                        )}
                    </Button>
                </div>
            </nav>

            {open && (
                <div className="bg-card/95 border-border mx-auto mt-2 max-w-6xl rounded-xl border p-2 shadow-lg backdrop-blur-md lg:hidden">
                    {SECTIONS.map((item) => (
                        <a
                            key={item.href}
                            href={item.href}
                            onClick={() => setOpen(false)}
                            className="hover:bg-muted block rounded-md px-3 py-2.5 text-sm font-medium"
                        >
                            {t(item.label)}
                        </a>
                    ))}
                    <div className="flex items-center gap-1 px-1 pt-2 sm:hidden">
                        <AppearanceToggle />
                        <LanguageSwitcher />
                    </div>
                </div>
            )}
        </header>
    );
}
