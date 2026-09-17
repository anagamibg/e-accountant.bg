import { useState } from 'react';
import { EntityPicker } from '@/components/entity-picker';
import { Label } from '@/components/ui/label';
import { useTrans } from '@/lib/i18n';

export type ClientOption = {
    id: number;
    name: string;
    email: string;
};

/**
 * Picks the customer a company is being created for.
 *
 * Optional: a company often exists in the books before anyone on the
 * customer's side has an account, and assigning it later from the company
 * screen works just as well.
 */
export function ClientSelect({
    clients,
    defaultValue,
    name = 'client_id',
}: {
    clients: ClientOption[];
    defaultValue?: number;
    name?: string;
}) {
    const { t } = useTrans();
    const [selected, setSelected] = useState<number[]>(
        defaultValue === undefined ? [] : [defaultValue],
    );

    return (
        <div className="grid gap-2">
            <Label>
                {t('superadmin.assign_to_client')}
                <span className="text-muted-foreground ml-1 text-xs font-normal">
                    ({t('common.optional')})
                </span>
            </Label>

            <EntityPicker
                name={name}
                entities={clients.map((client) => ({
                    id: client.id,
                    title: client.name,
                    subtitle: client.email,
                }))}
                selected={selected}
                onChange={setSelected}
                emptyText={t('superadmin.no_clients_available')}
                rows={3}
            />

            <p className="text-muted-foreground text-xs">
                {t('superadmin.assign_to_client_hint')}
            </p>
        </div>
    );
}
