import { Monitor, Moon, Sun } from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import type { Appearance } from '@/hooks/use-appearance';
import { useAppearance } from '@/hooks/use-appearance';
import { useTrans } from '@/lib/i18n';

const OPTIONS: { value: Appearance; icon: LucideIcon; label: string }[] = [
    { value: 'light', icon: Sun, label: 'appearance.light' },
    { value: 'dark', icon: Moon, label: 'appearance.dark' },
    { value: 'system', icon: Monitor, label: 'appearance.system' },
];

/**
 * Light or dark, next to the language.
 *
 * The setting also lives on the profile page, but a reader who finds a screen
 * too bright will not go looking for it in their settings, so it belongs
 * where the choice is made — in the header, beside the other thing about the
 * portal itself rather than about the figures.
 *
 * The button shows what is in effect, not what was chosen: under "system" it
 * shows the sun or the moon the system resolved to.
 */
export function AppearanceToggle({
    variant = 'ghost',
}: {
    variant?: 'ghost' | 'outline';
}) {
    const { appearance, resolvedAppearance, updateAppearance } =
        useAppearance();
    const { t } = useTrans();

    const Icon = resolvedAppearance === 'dark' ? Moon : Sun;

    return (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                <Button
                    variant={variant}
                    size="sm"
                    aria-label={t('appearance.label')}
                    title={t('appearance.label')}
                >
                    <Icon className="size-4" />
                </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="end">
                {OPTIONS.map(({ value, icon: OptionIcon, label }) => (
                    <DropdownMenuItem
                        key={value}
                        onSelect={() => updateAppearance(value)}
                        className={appearance === value ? 'font-semibold' : ''}
                    >
                        <OptionIcon className="mr-2 size-4" />
                        {t(label)}
                    </DropdownMenuItem>
                ))}
            </DropdownMenuContent>
        </DropdownMenu>
    );
}
