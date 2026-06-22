import { formatMoney } from '@/lib/format';
import { useTrans } from '@/lib/i18n';

type Payload = {
    name?: string;
    dataKey?: string | number;
    value?: number;
    color?: string;
};

/**
 * Tooltip used by every chart: same typography, same number formatting, and
 * amounts that stay readable against both themes.
 */
export function MoneyTooltip({
    active,
    payload,
    label,
    currency,
    labelFormatter,
}: {
    active?: boolean;
    payload?: Payload[];
    label?: string;
    currency: string;
    labelFormatter?: (label: string) => string;
}) {
    const { locale } = useTrans();

    if (!active || !payload || payload.length === 0) {
        return null;
    }

    return (
        <div className="bg-popover text-popover-foreground rounded-md border px-3 py-2 text-xs shadow-md">
            {label !== undefined && (
                <p className="mb-1.5 font-medium">
                    {labelFormatter ? labelFormatter(label) : label}
                </p>
            )}
            <div className="space-y-1">
                {payload.map((item, index) => (
                    <div
                        key={`${item.dataKey}-${index}`}
                        className="flex items-center gap-2"
                    >
                        <span
                            className="size-2 shrink-0 rounded-[2px]"
                            style={{ backgroundColor: item.color }}
                        />
                        <span className="text-muted-foreground">
                            {item.name}
                        </span>
                        <span className="tabular ml-auto font-medium">
                            {formatMoney(item.value ?? 0, locale, currency)}
                        </span>
                    </div>
                ))}
            </div>
        </div>
    );
}
