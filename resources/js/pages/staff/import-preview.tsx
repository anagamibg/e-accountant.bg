import { Head, Link, router } from '@inertiajs/react';
import {
    AlertTriangle,
    CheckCircle2,
    FileSpreadsheet,
    Trash2,
    XCircle,
} from 'lucide-react';
import { useEffect, useState } from 'react';
import { PageHeader } from '@/components/dashboard/page-header';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Spinner } from '@/components/ui/spinner';
import { formatFileSize, formatMoney, formatNumber } from '@/lib/format';
import { companyIdentity } from '@/lib/company';
import { useTrans } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import type { ImportCheck } from '@/types';

type PreviewImport = {
    id: number;
    report_type: string | null;
    report_label: string;
    source_system: string | null;
    source_label: string;
    status: string;
    status_label: string;
    period_year: number;
    period_month: number;
    period_label: string;
    period_from: string | null;
    period_to: string | null;
    detected_company_name: string | null;
    detected_eik: string | null;
    currency: string;
    original_filename: string;
    file_size: number;
    row_count: number;
    error_message: string | null;
    checks: ImportCheck[];
    blocking: boolean;
    totals: Record<string, number> | null;
    report_totals: Record<string, number> | null;
    is_confirmable: boolean;
    created_at: string;
    status_url: string;
    confirm_url: string;
    delete_url: string;
};

type Props = {
    company: { id: number; name: string; eik: string };
    /** Every file from the same upload, so a batch is reviewed together. */
    imports: PreviewImport[];
    notify: boolean;
    links: { company: string };
};

function CheckRow({ check }: { check: ImportCheck }) {
    const Icon =
        check.level === 'ok'
            ? CheckCircle2
            : check.level === 'warning'
              ? AlertTriangle
              : XCircle;

    return (
        <li className="flex items-start gap-2 text-sm">
            <Icon
                className={cn(
                    'mt-0.5 size-4 shrink-0',
                    check.level === 'ok' && 'text-positive',
                    check.level === 'warning' && 'text-amber-500',
                    check.level === 'blocking' && 'text-negative',
                )}
            />
            <span
                className={cn(
                    check.level === 'ok' && 'text-muted-foreground',
                    check.level === 'blocking' && 'font-medium',
                )}
            >
                {check.message}
            </span>
        </li>
    );
}

/**
 * Review step.
 *
 * Every figure the portal read is shown against the figures the report prints
 * itself, so publishing is a decision rather than a leap of faith.
 */
export default function ImportPreview({
    company,
    imports,
    notify: notifyDefault,
    links,
}: Props) {
    const { t, locale } = useTrans();
    const [notify, setNotify] = useState(notifyDefault);
    const [items, setItems] = useState(imports);
    const [processing, setProcessing] = useState<number | null>(null);

    // Large files are parsed on the queue; poll until every one is ready.
    const pending = items.filter((item) =>
        ['queued', 'parsing'].includes(item.status),
    );

    useEffect(() => {
        if (pending.length === 0) {
            return;
        }

        const timer = setInterval(async () => {
            const updated = await Promise.all(
                items.map(async (item) => {
                    if (!['queued', 'parsing'].includes(item.status)) {
                        return item;
                    }

                    const response = await fetch(item.status_url, {
                        headers: { Accept: 'application/json' },
                    });

                    return response.ok
                        ? ((await response.json()) as PreviewImport)
                        : item;
                }),
            );

            setItems(updated);
        }, 2500);

        return () => clearInterval(timer);
    }, [items, pending.length]);

    const publishable = items.filter(
        (item) => item.is_confirmable && !item.blocking,
    );

    const publish = (item: PreviewImport) => {
        setProcessing(item.id);
        router.post(
            item.confirm_url,
            { notify },
            { onFinish: () => setProcessing(null) },
        );
    };

    const remove = (item: PreviewImport) => {
        if (!window.confirm(t('imports.delete_confirm'))) {
            return;
        }

        router.delete(item.delete_url);
    };

    return (
        <>
            <Head title={t('imports.preview_title')} />

            <div className="mx-auto max-w-4xl space-y-6 p-4 md:p-6">
                <PageHeader
                    title={t('imports.preview_title')}
                    subtitle={
                        <Link
                            href={links.company}
                            className="hover:text-foreground hover:underline"
                        >
                            {company.name} · {companyIdentity(company, t)}
                        </Link>
                    }
                />

                <div className="space-y-4">
                    {items.map((item) => (
                        <Card key={item.id} className="gap-4 p-5">
                            <div className="flex flex-wrap items-start justify-between gap-3">
                                <div className="flex min-w-0 items-start gap-3">
                                    <FileSpreadsheet className="text-muted-foreground mt-0.5 size-5 shrink-0" />
                                    <div className="min-w-0">
                                        <p className="font-medium">
                                            {item.report_label}
                                        </p>
                                        <p className="text-muted-foreground truncate text-xs">
                                            {item.source_label} ·{' '}
                                            {item.original_filename} ·{' '}
                                            {formatFileSize(
                                                item.file_size,
                                                locale,
                                            )}
                                        </p>
                                    </div>
                                </div>

                                <Badge
                                    variant={
                                        item.status === 'imported'
                                            ? 'default'
                                            : item.status === 'failed'
                                              ? 'destructive'
                                              : 'secondary'
                                    }
                                >
                                    {item.status_label}
                                </Badge>
                            </div>

                            {['queued', 'parsing'].includes(item.status) ? (
                                <p className="text-muted-foreground flex items-center gap-2 text-sm">
                                    <Spinner />
                                    {t('imports.parsing')}
                                </p>
                            ) : item.status === 'failed' ? (
                                <p className="text-negative text-sm">
                                    {item.error_message}
                                </p>
                            ) : (
                                <>
                                    <dl className="grid grid-cols-2 gap-x-6 gap-y-2 text-sm sm:grid-cols-4">
                                        <div>
                                            <dt className="text-muted-foreground text-xs">
                                                {t('imports.detected_company')}
                                            </dt>
                                            <dd className="truncate">
                                                {item.detected_company_name ??
                                                    '—'}
                                            </dd>
                                        </div>
                                        <div>
                                            <dt className="text-muted-foreground text-xs">
                                                {t('common.company')}
                                            </dt>
                                            <dd className="tabular">
                                                {item.detected_eik ?? '—'}
                                            </dd>
                                        </div>
                                        <div>
                                            <dt className="text-muted-foreground text-xs">
                                                {t('imports.detected_period')}
                                            </dt>
                                            <dd>{item.period_label}</dd>
                                        </div>
                                        <div>
                                            <dt className="text-muted-foreground text-xs">
                                                {t('imports.row_count')}
                                            </dt>
                                            <dd className="tabular">
                                                {formatNumber(
                                                    item.row_count,
                                                    locale,
                                                    0,
                                                )}
                                            </dd>
                                        </div>
                                    </dl>

                                    {item.totals && (
                                        <div className="bg-muted/40 grid grid-cols-2 gap-x-6 gap-y-1 rounded-md p-3 text-sm sm:grid-cols-3">
                                            <div className="flex justify-between gap-2">
                                                <span className="text-muted-foreground text-xs">
                                                    {t('accounting.turnover')}{' '}
                                                    {t('common.debit')}
                                                </span>
                                                <span className="tabular font-medium">
                                                    {formatMoney(
                                                        item.totals
                                                            .turnover_debit,
                                                        locale,
                                                        item.currency,
                                                    )}
                                                </span>
                                            </div>
                                            <div className="flex justify-between gap-2">
                                                <span className="text-muted-foreground text-xs">
                                                    {t('accounting.turnover')}{' '}
                                                    {t('common.credit')}
                                                </span>
                                                <span className="tabular font-medium">
                                                    {formatMoney(
                                                        item.totals
                                                            .turnover_credit,
                                                        locale,
                                                        item.currency,
                                                    )}
                                                </span>
                                            </div>
                                        </div>
                                    )}

                                    {item.checks.length > 0 && (
                                        <ul className="space-y-1.5">
                                            {item.checks.map((check) => (
                                                <CheckRow
                                                    key={check.key}
                                                    check={check}
                                                />
                                            ))}
                                        </ul>
                                    )}
                                </>
                            )}

                            <div className="flex flex-wrap items-center justify-end gap-2 border-t pt-3">
                                <Button
                                    variant="ghost"
                                    size="sm"
                                    onClick={() => remove(item)}
                                >
                                    <Trash2 className="size-4" />
                                    {t('common.delete')}
                                </Button>

                                {item.is_confirmable && (
                                    <Button
                                        size="sm"
                                        disabled={
                                            item.blocking ||
                                            processing === item.id
                                        }
                                        onClick={() => publish(item)}
                                    >
                                        {processing === item.id && <Spinner />}
                                        {t('imports.publish')}
                                    </Button>
                                )}
                            </div>
                        </Card>
                    ))}
                </div>

                {publishable.length > 0 && (
                    <Card className="flex-row items-center gap-3 p-4">
                        <Checkbox
                            id="notify"
                            checked={notify}
                            onCheckedChange={(checked) =>
                                setNotify(checked === true)
                            }
                        />
                        <label htmlFor="notify" className="text-sm">
                            {t('imports.notify_client')}
                        </label>
                    </Card>
                )}
            </div>
        </>
    );
}
