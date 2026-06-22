import { LayoutGrid, Plus } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { DASHBOARD_MODULES, type LayoutEntry } from '@/lib/dashboard-modules';
import { useTrans } from '@/lib/i18n';

const GROUPS = ['figures', 'charts', 'data'] as const;

/**
 * The blocks that are not on the screen right now.
 *
 * Removing a block hides it rather than losing it, so this is where it comes
 * back from — and where blocks added in a later release show up.
 */
export function ModuleLibrary({
    modules,
    onAdd,
}: {
    modules: LayoutEntry[];
    onAdd: (key: string) => void;
}) {
    const { t } = useTrans();
    const [open, setOpen] = useState(false);

    const hidden = modules.filter((entry) => !entry.visible);

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <DialogTrigger asChild>
                <Button variant="outline" size="sm">
                    <Plus className="size-4" />
                    {t('dashboard.add_module')}
                    {hidden.length > 0 && (
                        <span className="text-muted-foreground">
                            ({hidden.length})
                        </span>
                    )}
                </Button>
            </DialogTrigger>

            <DialogContent className="sm:max-w-lg">
                <DialogHeader>
                    <DialogTitle>{t('dashboard.add_module')}</DialogTitle>
                    <DialogDescription>
                        {t('dashboard.add_module_hint')}
                    </DialogDescription>
                </DialogHeader>

                {hidden.length === 0 ? (
                    <p className="text-muted-foreground py-6 text-center text-sm">
                        {t('dashboard.library_empty')}
                    </p>
                ) : (
                    <div className="max-h-[60vh] space-y-4 overflow-y-auto">
                        {GROUPS.map((group) => {
                            const rows = hidden.filter(
                                (entry) =>
                                    DASHBOARD_MODULES[entry.key]?.group ===
                                    group,
                            );

                            if (rows.length === 0) {
                                return null;
                            }

                            return (
                                <div key={group} className="space-y-1">
                                    <p className="text-muted-foreground text-xs font-medium">
                                        {t(`dashboard.group_${group}`)}
                                    </p>
                                    {rows.map((entry) => (
                                        <button
                                            key={entry.key}
                                            type="button"
                                            onClick={() => {
                                                onAdd(entry.key);
                                                setOpen(false);
                                            }}
                                            className="hover:bg-accent flex w-full items-center gap-2 rounded-sm border px-3 py-2 text-left text-sm"
                                        >
                                            <LayoutGrid className="text-muted-foreground size-4 shrink-0" />
                                            {t(
                                                DASHBOARD_MODULES[entry.key]
                                                    .title,
                                            )}
                                            <Plus className="text-muted-foreground ml-auto size-4" />
                                        </button>
                                    ))}
                                </div>
                            );
                        })}
                    </div>
                )}
            </DialogContent>
        </Dialog>
    );
}
