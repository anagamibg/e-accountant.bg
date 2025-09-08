import { Link } from '@inertiajs/react';
import { Palette, ShieldCheck, UserRound } from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import type { PropsWithChildren } from 'react';
import { PageHeader } from '@/components/dashboard/page-header';
import { useCurrentUrl } from '@/hooks/use-current-url';
import { useTrans } from '@/lib/i18n';
import { useAccountRoutes } from '@/lib/navigation';
import { cn, toUrl } from '@/lib/utils';
import type { NavItem } from '@/types';

/**
 * The account screens, with the three of them always in view.
 *
 * Side by side on a wide screen, in a row you can swipe on a narrow one: a
 * stack of full-width buttons pushed the actual settings below the fold on a
 * phone, which is where most people open this.
 */
export default function SettingsLayout({ children }: PropsWithChildren) {
    const { isCurrentOrParentUrl } = useCurrentUrl();
    const { t } = useTrans();
    const routes = useAccountRoutes();

    const items: (NavItem & { icon: LucideIcon })[] = [
        {
            title: t('settings.profile_title'),
            href: routes.profile(),
            icon: UserRound,
        },
        {
            title: t('settings.security_title'),
            href: routes.security(),
            icon: ShieldCheck,
        },
        {
            title: t('settings.appearance_title'),
            href: routes.appearance(),
            icon: Palette,
        },
    ];

    return (
        <div className="space-y-6 p-4 md:p-6">
            <PageHeader
                title={t('nav.settings')}
                subtitle={t('settings.subtitle')}
            />

            <div className="flex flex-col gap-6 lg:flex-row lg:gap-8">
                <nav
                    aria-label={t('nav.settings')}
                    className="scrollbar-x -mx-1 flex shrink-0 gap-1 overflow-x-auto px-1 pb-1 lg:mx-0 lg:w-56 lg:flex-col lg:overflow-visible lg:px-0 lg:pb-0"
                >
                    {items.map((item) => {
                        const active = isCurrentOrParentUrl(item.href);

                        return (
                            <Link
                                key={toUrl(item.href)}
                                href={item.href}
                                aria-current={active ? 'page' : undefined}
                                className={cn(
                                    'flex shrink-0 items-center gap-2 rounded-md px-3 py-2 text-sm font-medium whitespace-nowrap transition-colors',
                                    active
                                        ? 'bg-accent text-accent-foreground'
                                        : 'text-muted-foreground hover:bg-muted hover:text-foreground',
                                )}
                            >
                                <item.icon className="size-4 shrink-0" />
                                {item.title}
                            </Link>
                        );
                    })}
                </nav>

                <div className="min-w-0 flex-1 space-y-6 lg:max-w-2xl">
                    {children}
                </div>
            </div>
        </div>
    );
}
