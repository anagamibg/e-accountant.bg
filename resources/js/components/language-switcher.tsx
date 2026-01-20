import { router, usePage } from '@inertiajs/react';
import { Languages } from 'lucide-react';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { loadTranslations, useTrans } from '@/lib/i18n';
import { update } from '@/routes/locale';

/**
 * Language picker.
 *
 * The choice is persisted on the account when signed in and in the session
 * otherwise, so the sign-in screen can be read in either language.
 */
export function LanguageSwitcher({
    variant = 'ghost',
}: {
    variant?: 'ghost' | 'outline';
}) {
    const { locale, locales } = usePage().props;
    const { t } = useTrans();

    const change = async (next: string) => {
        if (next === locale) {
            return;
        }

        // The other language's strings are fetched before the page comes
        // back in it, so the switch never shows a screen full of keys.
        await loadTranslations(next);

        router.post(
            update().url,
            { locale: next },
            { preserveScroll: true, preserveState: false },
        );
    };

    return (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                <Button
                    variant={variant}
                    size="sm"
                    className="gap-2"
                    aria-label={t('common.language')}
                >
                    <Languages className="size-4" />
                    <span className="text-xs font-medium uppercase">
                        {locale}
                    </span>
                </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="end">
                {Object.entries(locales).map(([code, label]) => (
                    <DropdownMenuItem
                        key={code}
                        onSelect={() => void change(code)}
                        className={code === locale ? 'font-semibold' : ''}
                    >
                        {label}
                    </DropdownMenuItem>
                ))}
            </DropdownMenuContent>
        </DropdownMenu>
    );
}
