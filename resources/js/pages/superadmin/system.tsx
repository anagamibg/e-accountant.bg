import { Head, router } from '@inertiajs/react';
import {
    AlertTriangle,
    Check,
    CheckCircle2,
    Copy,
    Database,
    FileDown,
    HardDrive,
    Layers,
    Mail,
    Package,
    RefreshCw,
    Server,
    Tag,
} from 'lucide-react';
import { useState, type ReactNode } from 'react';
import { PageHeader } from '@/components/dashboard/page-header';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { useClipboard } from '@/hooks/use-clipboard';
import { formatDateTime, formatFileSize } from '@/lib/format';
import { useTrans } from '@/lib/i18n';
import { updates } from '@/routes/superadmin/system';

type Package = {
    name: string;
    current: string;
    latest: string | null;
    outdated: boolean;
    major: boolean;
};

type Props = {
    system: {
        app: {
            name: string;
            commit: string | null;
            deployed_at: string | null;
            environment: string;
            debug: boolean;
            url: string;
            timezone: string;
            locale: string;
        };
        runtime: {
            php: string;
            laravel: string;
            database: string;
            driver: string;
            queue: string;
            cache: string;
            session: string;
            mail_transport: string;
            mail_enabled: boolean;
            mail_delivers: boolean;
            opcache: boolean;
            max_upload_mb: number;
            memory_limit: string;
        };
        storage: {
            database_bytes: number;
            files_bytes: number;
            log_bytes: number;
            disk_free_bytes: number;
            disk_total_bytes: number;
        };
        queue: {
            pending: number;
            failed: number;
            imports_waiting: number;
            imports_failed: number;
        };
    };
    dependencies: {
        checked_at: string;
        php: Package[];
        js: Package[];
    } | null;
    /** The upgrade brief, written out by the server; null before any check. */
    updatePrompt: string | null;
};

/**
 * What is installed and whether anything needs attention.
 *
 * Superadmin only, and read-only: it answers the questions that otherwise
 * need an SSH session — which build is live, is mail actually going out, how
 * much disk is left, and what is behind on updates.
 */
export default function SystemPage({
    system,
    dependencies,
    updatePrompt,
}: Props) {
    const { t, locale } = useTrans();
    const [copied, copy] = useClipboard();
    const [checking, setChecking] = useState(false);
    const { app, runtime, storage, queue } = system;

    const check = () => {
        setChecking(true);
        router.post(
            updates().url,
            {},
            {
                preserveScroll: true,
                onFinish: () => setChecking(false),
            },
        );
    };

    /**
     * The brief as a file. Copying it is the common case; a download is for
     * the times the upgrade is done on another machine.
     */
    const download = () => {
        if (!updatePrompt) {
            return;
        }

        const url = URL.createObjectURL(
            new Blob([updatePrompt], { type: 'text/markdown' }),
        );
        const link = document.createElement('a');

        link.href = url;
        link.download = 'update-packages.md';
        link.click();
        URL.revokeObjectURL(url);
    };

    const usedShare =
        storage.disk_total_bytes > 0
            ? 1 - storage.disk_free_bytes / storage.disk_total_bytes
            : 0;

    const outdated = [
        ...(dependencies?.php ?? []),
        ...(dependencies?.js ?? []),
    ].filter((item) => item.outdated).length;

    return (
        <>
            <Head title={t('system.title')} />

            <div className="space-y-6 p-4 md:p-6">
                <PageHeader
                    title={t('system.title')}
                    subtitle={t('system.subtitle')}
                />

                <div className="grid gap-4 lg:grid-cols-2">
                    <Section icon={Tag} title={t('system.build')}>
                        <Fact label={t('system.version')}>
                            <span className="font-medium">{app.name}</span>
                            {app.commit && (
                                <code className="text-muted-foreground ml-2 text-xs">
                                    {app.commit}
                                </code>
                            )}
                        </Fact>
                        <Fact label={t('system.deployed_at')}>
                            {app.deployed_at
                                ? formatDateTime(app.deployed_at, locale)
                                : '—'}
                        </Fact>
                        <Fact label={t('system.environment')}>
                            <Badge
                                variant={
                                    app.environment === 'production'
                                        ? 'default'
                                        : 'secondary'
                                }
                            >
                                {app.environment}
                            </Badge>
                            {app.debug && (
                                <Badge variant="destructive" className="ml-2">
                                    {t('system.debug_on')}
                                </Badge>
                            )}
                        </Fact>
                        <Fact label={t('system.url')}>{app.url}</Fact>
                        <Fact label={t('system.timezone')}>
                            {app.timezone} · {app.locale}
                        </Fact>
                    </Section>

                    <Section icon={Server} title={t('system.runtime')}>
                        <Fact label="PHP">{runtime.php}</Fact>
                        <Fact label="Laravel">{runtime.laravel}</Fact>
                        <Fact label={t('system.database')}>
                            {runtime.driver}
                            {runtime.database && ` · ${runtime.database}`}
                        </Fact>
                        <Fact label={t('system.drivers')}>
                            {t('system.queue')}: {runtime.queue} ·{' '}
                            {t('system.cache')}: {runtime.cache} ·{' '}
                            {t('system.session')}: {runtime.session}
                        </Fact>
                        <Fact label={t('system.limits')}>
                            {t('system.upload_limit', {
                                mb: Math.round(runtime.max_upload_mb),
                            })}{' '}
                            · {runtime.memory_limit}
                            {runtime.opcache && ` · OPcache`}
                        </Fact>
                    </Section>

                    <Section icon={Mail} title={t('system.mail')}>
                        <Fact label={t('system.transport')}>
                            <code className="text-xs">
                                {runtime.mail_transport}
                            </code>
                        </Fact>
                        {runtime.mail_delivers ? (
                            <Notice
                                tone="ok"
                                text={t('system.mail_delivers')}
                            />
                        ) : (
                            <Notice
                                tone="warning"
                                text={t('system.mail_log_warning')}
                            />
                        )}
                        {!runtime.mail_enabled && (
                            <Notice
                                tone="warning"
                                text={t('system.mail_disabled')}
                            />
                        )}
                    </Section>

                    <Section icon={Layers} title={t('system.work_queue')}>
                        <Fact label={t('system.jobs_pending')}>
                            {queue.pending}
                        </Fact>
                        <Fact label={t('system.jobs_failed')}>
                            {queue.failed > 0 ? (
                                <span className="text-destructive font-medium">
                                    {queue.failed}
                                </span>
                            ) : (
                                0
                            )}
                        </Fact>
                        <Fact label={t('system.imports_waiting')}>
                            {queue.imports_waiting}
                        </Fact>
                        <Fact label={t('system.imports_failed')}>
                            {queue.imports_failed > 0 ? (
                                <span className="text-destructive font-medium">
                                    {queue.imports_failed}
                                </span>
                            ) : (
                                0
                            )}
                        </Fact>
                    </Section>

                    <Section
                        icon={HardDrive}
                        title={t('system.storage')}
                        className="lg:col-span-2"
                    >
                        <div className="grid gap-4 sm:grid-cols-3">
                            <Tile
                                icon={Database}
                                label={t('system.database_size')}
                                value={formatFileSize(
                                    storage.database_bytes,
                                    locale,
                                )}
                            />
                            <Tile
                                icon={HardDrive}
                                label={t('system.files_size')}
                                value={formatFileSize(
                                    storage.files_bytes,
                                    locale,
                                )}
                            />
                            <Tile
                                icon={Server}
                                label={t('system.disk_free')}
                                value={formatFileSize(
                                    storage.disk_free_bytes,
                                    locale,
                                )}
                            />
                        </div>

                        {storage.disk_total_bytes > 0 && (
                            <div className="mt-4 space-y-1">
                                <div className="bg-muted h-2 w-full overflow-hidden rounded-full">
                                    <div
                                        className={
                                            usedShare > 0.9
                                                ? 'bg-destructive h-full'
                                                : 'bg-primary h-full'
                                        }
                                        style={{
                                            width: `${Math.min(100, usedShare * 100)}%`,
                                        }}
                                    />
                                </div>
                                <p className="text-muted-foreground text-xs">
                                    {t('system.disk_used', {
                                        percent: Math.round(usedShare * 100),
                                        total: formatFileSize(
                                            storage.disk_total_bytes,
                                            locale,
                                        ),
                                    })}
                                </p>
                            </div>
                        )}
                    </Section>
                </div>

                <Card className="gap-0 overflow-hidden py-0">
                    <CardHeader className="flex-row items-center justify-between gap-3 border-b px-4 py-3">
                        <div>
                            <CardTitle className="flex items-center gap-2 text-sm font-semibold">
                                <Package className="size-4" />
                                {t('system.packages')}
                            </CardTitle>
                            <p className="text-muted-foreground text-xs">
                                {dependencies
                                    ? t('system.checked_at', {
                                          when: formatDateTime(
                                              dependencies.checked_at,
                                              locale,
                                          ),
                                      })
                                    : t('system.packages_hint')}
                            </p>
                        </div>
                        <div className="flex items-center gap-2">
                            {dependencies && (
                                <Badge
                                    variant={
                                        outdated > 0 ? 'secondary' : 'outline'
                                    }
                                >
                                    {outdated > 0
                                        ? t('system.outdated_count', {
                                              count: outdated,
                                          })
                                        : t('system.all_current')}
                                </Badge>
                            )}
                            <Button
                                size="sm"
                                variant="outline"
                                onClick={check}
                                disabled={checking}
                            >
                                <RefreshCw
                                    className={
                                        checking
                                            ? 'size-4 animate-spin'
                                            : 'size-4'
                                    }
                                />
                                {t('system.check_updates')}
                            </Button>
                        </div>
                    </CardHeader>

                    {updatePrompt && (
                        <div className="bg-muted/40 flex flex-wrap items-center gap-2 border-b px-4 py-3">
                            <p className="text-muted-foreground min-w-0 flex-1 text-xs">
                                {t('system.prompt_hint')}
                            </p>
                            <Button
                                size="sm"
                                variant="outline"
                                onClick={() => void copy(updatePrompt)}
                            >
                                {copied === updatePrompt ? (
                                    <Check className="size-4" />
                                ) : (
                                    <Copy className="size-4" />
                                )}
                                {copied === updatePrompt
                                    ? t('common.copied')
                                    : t('system.copy_prompt')}
                            </Button>
                            <Button
                                size="sm"
                                variant="outline"
                                onClick={download}
                            >
                                <FileDown className="size-4" />
                                {t('system.download_prompt')}
                            </Button>
                        </div>
                    )}
                    <CardContent className="p-0">
                        {dependencies === null ? (
                            <p className="text-muted-foreground p-6 text-center text-sm">
                                {t('system.never_checked')}
                            </p>
                        ) : (
                            <div className="grid lg:grid-cols-2">
                                <PackageTable
                                    title="PHP · Composer"
                                    packages={dependencies.php}
                                />
                                <PackageTable
                                    title="JavaScript · npm"
                                    packages={dependencies.js}
                                    className="border-t lg:border-t-0 lg:border-l"
                                />
                            </div>
                        )}
                    </CardContent>
                </Card>
            </div>
        </>
    );
}

function Section({
    icon: Icon,
    title,
    children,
    className,
}: {
    icon: typeof Server;
    title: string;
    children: ReactNode;
    className?: string;
}) {
    return (
        <Card className={`gap-3 py-5 ${className ?? ''}`}>
            <CardHeader className="px-5">
                <CardTitle className="flex items-center gap-2 text-sm font-semibold">
                    <Icon className="size-4" />
                    {title}
                </CardTitle>
            </CardHeader>
            <CardContent className="space-y-2 px-5">{children}</CardContent>
        </Card>
    );
}

function Fact({ label, children }: { label: string; children: ReactNode }) {
    return (
        <div className="flex flex-wrap items-baseline justify-between gap-2 border-b py-1.5 text-sm last:border-b-0">
            <span className="text-muted-foreground">{label}</span>
            <span className="text-right">{children}</span>
        </div>
    );
}

function Tile({
    icon: Icon,
    label,
    value,
}: {
    icon: typeof Server;
    label: string;
    value: string;
}) {
    return (
        <div className="bg-muted/50 rounded-lg p-3">
            <p className="text-muted-foreground flex items-center gap-1.5 text-xs">
                <Icon className="size-3.5" />
                {label}
            </p>
            <p className="mt-1 text-lg font-semibold">{value}</p>
        </div>
    );
}

function Notice({ tone, text }: { tone: 'ok' | 'warning'; text: string }) {
    const Icon = tone === 'ok' ? CheckCircle2 : AlertTriangle;

    return (
        <p
            className={
                tone === 'ok'
                    ? 'flex items-start gap-1.5 text-xs text-emerald-600 dark:text-emerald-400'
                    : 'text-destructive flex items-start gap-1.5 text-xs'
            }
        >
            <Icon className="mt-0.5 size-3.5 shrink-0" />
            {text}
        </p>
    );
}

function PackageTable({
    title,
    packages,
    className,
}: {
    title: string;
    packages: Package[];
    className?: string;
}) {
    const { t } = useTrans();

    return (
        <div className={className}>
            <p className="text-muted-foreground border-b px-4 py-2 text-xs font-medium">
                {title}
            </p>
            <Table>
                <TableHeader>
                    <TableRow>
                        <TableHead>{t('common.name')}</TableHead>
                        <TableHead className="text-right">
                            {t('system.installed')}
                        </TableHead>
                        <TableHead className="text-right">
                            {t('system.latest')}
                        </TableHead>
                    </TableRow>
                </TableHeader>
                <TableBody>
                    {packages.map((item) => (
                        <TableRow key={item.name}>
                            <TableCell className="text-xs">
                                {item.name}
                            </TableCell>
                            <TableCell className="tabular text-right text-xs">
                                {item.current}
                            </TableCell>
                            <TableCell className="tabular text-right text-xs">
                                {item.latest === null ? (
                                    <span className="text-muted-foreground">
                                        —
                                    </span>
                                ) : item.outdated ? (
                                    <Badge
                                        variant={
                                            item.major
                                                ? 'destructive'
                                                : 'secondary'
                                        }
                                    >
                                        {item.latest}
                                    </Badge>
                                ) : (
                                    <span className="text-muted-foreground">
                                        {item.latest}
                                    </span>
                                )}
                            </TableCell>
                        </TableRow>
                    ))}
                </TableBody>
            </Table>
        </div>
    );
}
