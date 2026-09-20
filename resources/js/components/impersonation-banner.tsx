import { router, usePage } from '@inertiajs/react';
import { UserCog } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { useTrans } from '@/lib/i18n';
import { stop } from '@/routes/impersonate';

/**
 * Makes an impersonated session impossible to miss.
 *
 * Superadmins use impersonation to reproduce what a client reports, so the
 * banner is always visible and offers one click back to their own account.
 */
export function ImpersonationBanner() {
    const { auth } = usePage().props;
    const { t } = useTrans();

    if (!auth.impersonating || !auth.user) {
        return null;
    }

    return (
        <div className="bg-amber-500/15 text-amber-900 dark:text-amber-200">
            <div className="flex flex-wrap items-center gap-x-3 gap-y-1 px-4 py-2 text-sm md:px-6">
                <UserCog className="size-4 shrink-0" />
                <span className="font-medium">
                    {t('impersonation.banner', { name: auth.user.name })}
                </span>
                <span className="text-amber-800/80 dark:text-amber-200/70">
                    {t('impersonation.read_only')}
                </span>
                <Button
                    size="sm"
                    variant="outline"
                    className="ml-auto h-7 border-amber-600/40 bg-transparent"
                    onClick={() => {
                        router.flushAll();
                        router.clearHistory();
                        router.delete(stop().url);
                    }}
                >
                    {t('impersonation.stop')}
                </Button>
            </div>
        </div>
    );
}
