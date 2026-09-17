import { AlertTriangle } from 'lucide-react';
import { useState, type ReactNode } from 'react';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useTrans } from '@/lib/i18n';

type Props = {
    trigger: ReactNode;
    title: string;
    description: string;
    /** What will be destroyed, one line each. */
    consequences?: string[];
    /**
     * Typed back before the button unlocks. Use it when the deletion cannot
     * be undone; leave it out for anything recoverable.
     */
    requireText?: string;
    confirmLabel?: string;
    onConfirm: (typed: string) => void;
};

/**
 * Asks before something goes away, and says what "something" covers.
 *
 * A confirmation that only asks "are you sure?" teaches people to click yes.
 * This one lists what is about to be destroyed, and for anything permanent it
 * asks for the name to be typed, which is the one friction that reliably
 * stops the wrong row being deleted.
 */
export function ConfirmDeleteDialog({
    trigger,
    title,
    description,
    consequences = [],
    requireText,
    confirmLabel,
    onConfirm,
}: Props) {
    const { t } = useTrans();
    const [open, setOpen] = useState(false);
    const [typed, setTyped] = useState('');

    const unlocked = requireText === undefined || typed.trim() === requireText;

    return (
        <Dialog
            open={open}
            onOpenChange={(next) => {
                setOpen(next);
                setTyped('');
            }}
        >
            <DialogTrigger asChild>{trigger}</DialogTrigger>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle className="flex items-center gap-2">
                        <AlertTriangle className="text-destructive size-4" />
                        {title}
                    </DialogTitle>
                    <DialogDescription>{description}</DialogDescription>
                </DialogHeader>

                {consequences.length > 0 && (
                    <ul className="border-destructive/30 bg-destructive/5 text-destructive space-y-1 rounded-md border px-3 py-2 text-xs">
                        {consequences.map((line) => (
                            <li key={line}>· {line}</li>
                        ))}
                    </ul>
                )}

                {requireText !== undefined && (
                    <div className="grid gap-2">
                        <Label htmlFor="confirm-text">
                            {t('common.type_to_confirm', {
                                text: requireText,
                            })}
                        </Label>
                        <Input
                            id="confirm-text"
                            value={typed}
                            onChange={(event) => setTyped(event.target.value)}
                            autoComplete="off"
                        />
                    </div>
                )}

                <DialogFooter>
                    <Button variant="outline" onClick={() => setOpen(false)}>
                        {t('common.cancel')}
                    </Button>
                    <Button
                        variant="destructive"
                        disabled={!unlocked}
                        onClick={() => {
                            setOpen(false);
                            onConfirm(typed.trim());
                        }}
                    >
                        {confirmLabel ?? t('common.delete')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
