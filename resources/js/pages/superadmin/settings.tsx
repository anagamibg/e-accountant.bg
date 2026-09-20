import { Form, Head, usePage } from '@inertiajs/react';
import {
    AlertTriangle,
    Calculator,
    Clock,
    Globe,
    Mail,
    ShieldCheck,
} from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import type { ReactNode } from 'react';
import { PageHeader } from '@/components/dashboard/page-header';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useTrans } from '@/lib/i18n';
import { update } from '@/routes/superadmin/settings';

type Props = {
    settings: {
        default_locale: string;
        email_enabled: boolean;
        require_email_verification: boolean;
        require_two_factor_for_admins: boolean;
        stale_after_days: number;
        closing_account_prefixes: string[];
    };
    locales: Record<string, string>;
    mail: {
        transport: string;
        from: string;
        delivers: boolean;
    };
};

/**
 * Platform settings, grouped by the question each one answers.
 *
 * Every switch here changes how the portal behaves for everybody, so each
 * carries the consequence next to it rather than only its name.
 */
export default function SuperadminSettings({ settings, locales, mail }: Props) {
    const { t } = useTrans();

    // Whether the reader has a second factor of their own; the switch below
    // holds them at their security screen from the moment they save.
    const enrolled = usePage().props.auth?.user?.two_factor_enabled === true;

    return (
        <>
            <Head title={t('nav.settings')} />

            <div className="mx-auto max-w-2xl space-y-6 p-4 md:p-6">
                <PageHeader
                    title={t('nav.settings')}
                    subtitle={t('superadmin.settings_subtitle')}
                />

                <Form {...update.form()} className="space-y-4">
                    {({ processing, errors }) => (
                        <>
                            <Section
                                icon={Mail}
                                title={t('superadmin.settings_mail_title')}
                                description={t(
                                    'superadmin.settings_mail_subtitle',
                                )}
                            >
                                {!settings.email_enabled && (
                                    <Notice>
                                        {t('superadmin.email_disabled_warning')}
                                    </Notice>
                                )}

                                <Toggle
                                    name="email_enabled"
                                    checked={settings.email_enabled}
                                    label={t('superadmin.email_enabled')}
                                    hint={t('superadmin.email_enabled_hint')}
                                />

                                <Toggle
                                    name="require_email_verification"
                                    checked={
                                        settings.require_email_verification
                                    }
                                    label={t(
                                        'superadmin.require_email_verification',
                                    )}
                                    hint={t(
                                        'superadmin.require_email_verification_hint',
                                    )}
                                />

                                <dl className="grid gap-2 border-t pt-4 text-sm sm:grid-cols-[10rem_1fr]">
                                    <dt className="text-muted-foreground">
                                        {t('superadmin.mail_transport')}
                                    </dt>
                                    <dd className="flex items-center gap-2">
                                        <Badge
                                            variant={
                                                mail.delivers
                                                    ? 'outline'
                                                    : 'destructive'
                                            }
                                        >
                                            {mail.transport}
                                        </Badge>
                                    </dd>

                                    <dt className="text-muted-foreground">
                                        {t('superadmin.mail_from')}
                                    </dt>
                                    <dd className="tabular">{mail.from}</dd>
                                </dl>

                                {mail.delivers ? (
                                    <p className="text-muted-foreground text-xs">
                                        {t('superadmin.mail_transport_hint')}
                                    </p>
                                ) : (
                                    <Notice>
                                        {t('superadmin.mail_transport_log', {
                                            transport: mail.transport,
                                        })}
                                    </Notice>
                                )}
                            </Section>

                            <Section
                                icon={ShieldCheck}
                                title={t('superadmin.settings_security_title')}
                                description={t(
                                    'superadmin.settings_security_subtitle',
                                )}
                            >
                                {/* The switch applies to whoever turns it
                                    on, and it is the kind of thing somebody
                                    discovers by being sent to their own
                                    security screen a second later. */}
                                {!settings.require_two_factor_for_admins &&
                                    !enrolled && (
                                        <Notice>
                                            {t(
                                                'superadmin.require_two_factor_locks_you_out',
                                            )}
                                        </Notice>
                                    )}

                                <Toggle
                                    name="require_two_factor_for_admins"
                                    checked={
                                        settings.require_two_factor_for_admins
                                    }
                                    label={t(
                                        'superadmin.require_two_factor_admins',
                                    )}
                                    hint={t(
                                        'superadmin.require_two_factor_admins_hint',
                                    )}
                                />
                            </Section>

                            <Section
                                icon={Globe}
                                title={t('superadmin.settings_language_title')}
                                description={t(
                                    'superadmin.settings_language_subtitle',
                                )}
                            >
                                <div className="grid gap-2">
                                    <Label htmlFor="default_locale">
                                        {t('superadmin.default_locale')}
                                    </Label>
                                    <select
                                        id="default_locale"
                                        name="default_locale"
                                        defaultValue={settings.default_locale}
                                        className="border-input bg-background h-9 max-w-48 rounded-md border px-3 text-sm"
                                    >
                                        {Object.entries(locales).map(
                                            ([code, label]) => (
                                                <option key={code} value={code}>
                                                    {label}
                                                </option>
                                            ),
                                        )}
                                    </select>
                                    <InputError
                                        message={errors.default_locale}
                                    />
                                </div>
                            </Section>

                            <Section
                                icon={Calculator}
                                title={t(
                                    'superadmin.settings_accounting_title',
                                )}
                                description={t(
                                    'superadmin.settings_accounting_subtitle',
                                )}
                            >
                                <div className="grid gap-2">
                                    <Label htmlFor="closing_account_prefixes">
                                        {t('superadmin.closing_accounts')}
                                    </Label>
                                    <Input
                                        id="closing_account_prefixes"
                                        name="closing_account_prefixes[]"
                                        defaultValue={settings.closing_account_prefixes.join(
                                            ', ',
                                        )}
                                        className="tabular max-w-48"
                                    />
                                    <p className="text-muted-foreground text-xs">
                                        {t('superadmin.closing_accounts_hint')}{' '}
                                        {t(
                                            'superadmin.closing_accounts_example',
                                        )}
                                    </p>
                                    <InputError
                                        message={
                                            errors.closing_account_prefixes
                                        }
                                    />
                                </div>
                            </Section>

                            <Section
                                icon={Clock}
                                title={t(
                                    'superadmin.settings_monitoring_title',
                                )}
                                description={t(
                                    'superadmin.settings_monitoring_subtitle',
                                )}
                            >
                                <div className="grid gap-2">
                                    <Label htmlFor="stale_after_days">
                                        {t('superadmin.stale_after_days')}
                                    </Label>
                                    <div className="flex items-center gap-2">
                                        <Input
                                            id="stale_after_days"
                                            name="stale_after_days"
                                            type="number"
                                            min={7}
                                            max={365}
                                            defaultValue={
                                                settings.stale_after_days
                                            }
                                            className="tabular max-w-24"
                                        />
                                        <span className="text-muted-foreground text-sm">
                                            {t('superadmin.days')}
                                        </span>
                                    </div>
                                    <p className="text-muted-foreground text-xs">
                                        {t('superadmin.stale_after_days_hint')}
                                    </p>
                                    <InputError
                                        message={errors.stale_after_days}
                                    />
                                </div>
                            </Section>

                            <div className="flex justify-end">
                                <Button disabled={processing}>
                                    {processing && <Spinner />}
                                    {t('common.save')}
                                </Button>
                            </div>
                        </>
                    )}
                </Form>
            </div>
        </>
    );
}

function Section({
    icon: Icon,
    title,
    description,
    children,
}: {
    icon: LucideIcon;
    title: string;
    description: string;
    children: ReactNode;
}) {
    return (
        <Card className="gap-0 py-0">
            <CardHeader className="border-b px-5 py-4">
                <div className="flex items-start gap-3">
                    <span className="bg-muted text-muted-foreground mt-0.5 flex size-8 shrink-0 items-center justify-center rounded-md">
                        <Icon className="size-4" />
                    </span>
                    <div className="space-y-1">
                        <h2 className="text-sm font-semibold">{title}</h2>
                        <p className="text-muted-foreground text-xs">
                            {description}
                        </p>
                    </div>
                </div>
            </CardHeader>
            <CardContent className="space-y-4 px-5 py-5">
                {children}
            </CardContent>
        </Card>
    );
}

function Toggle({
    name,
    checked,
    label,
    hint,
}: {
    name: string;
    checked: boolean;
    label: string;
    hint: string;
}) {
    return (
        <div className="grid gap-1">
            <label className="flex items-center gap-2 text-sm font-medium">
                <Checkbox name={name} value="1" defaultChecked={checked} />
                {label}
            </label>
            <p className="text-muted-foreground pl-6 text-xs">{hint}</p>
        </div>
    );
}

function Notice({ children }: { children: ReactNode }) {
    return (
        <p className="border-destructive/30 bg-destructive/5 text-destructive flex items-start gap-2 rounded-md border px-3 py-2 text-xs">
            <AlertTriangle className="mt-0.5 size-3.5 shrink-0" />
            <span>{children}</span>
        </p>
    );
}
