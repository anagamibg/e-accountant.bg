import { Form, Head, router, usePage } from '@inertiajs/react';
import { KeyRound, Lock, Mail, MailX, Trash2, UserCog, X } from 'lucide-react';
import { useState } from 'react';
import { PageHeader } from '@/components/dashboard/page-header';
import { EntityPicker } from '@/components/entity-picker';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import PasswordInput from '@/components/password-input';
import { Spinner } from '@/components/ui/spinner';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { formatDateTime } from '@/lib/format';
import { useTrans } from '@/lib/i18n';
import { attach, detach } from '@/routes/superadmin/companies/users';
import {
    destroy,
    impersonate,
    invite,
    resetTwoFactor,
    update,
    updatePassword,
} from '@/routes/superadmin/users';

type Assignment = {
    id: number;
    name: string;
    eik: string;
    role_in_company: string;
};

type Props = {
    user: {
        id: number;
        name: string;
        email: string;
        role: string;
        role_label: string;
        locale: string;
        is_active: boolean;
        two_factor_enabled: boolean;
        invited_at: string | null;
        last_login_at: string | null;
        created_at: string | null;
    };
    assignments: Assignment[];
    companies: { id: number; name: string; eik: string }[];
    roles: { value: string; label: string }[];
    locales: Record<string, string>;
    mailEnabled: boolean;
};

/**
 * One account: its details, its company assignments and the support actions
 * a superadmin needs (re-invite, reset two-factor, sign in as).
 */
export default function SuperadminUser({
    user,
    assignments,
    companies,
    roles,
    locales,
    mailEnabled,
}: Props) {
    const { t, locale } = useTrans();
    const isSelf = usePage().props.auth?.user?.id === user.id;
    const [picked, setPicked] = useState<number[]>([]);

    // What the person would be doing at a company follows from what they are:
    // a client reads, everyone else uploads.
    const companyRole = user.role === 'client' ? 'client' : 'accountant';

    const assign = () => {
        if (picked.length === 0) {
            return;
        }

        router.post(attach(picked[0]).url, {
            user_id: user.id,
            role_in_company: companyRole,
        });

        setPicked([]);
    };

    const unassign = (id: number) => {
        router.delete(detach({ company: id, user: user.id }).url);
    };

    return (
        <>
            <Head title={user.name} />

            <div className="space-y-6 p-4 md:p-6">
                <PageHeader
                    title={user.name}
                    subtitle={user.email}
                    actions={
                        <>
                            {user.is_active && (
                                <Button
                                    variant="outline"
                                    size="sm"
                                    onClick={() =>
                                        router.post(invite(user.id).url)
                                    }
                                    disabled={!mailEnabled}
                                    title={
                                        mailEnabled
                                            ? undefined
                                            : t('superadmin.mail_disabled')
                                    }
                                >
                                    {mailEnabled ? (
                                        <Mail className="size-4" />
                                    ) : (
                                        <MailX className="size-4" />
                                    )}
                                    {t('superadmin.invite')}
                                </Button>
                            )}

                            {user.two_factor_enabled && (
                                <Button
                                    variant="outline"
                                    size="sm"
                                    onClick={() =>
                                        router.delete(
                                            resetTwoFactor(user.id).url,
                                        )
                                    }
                                >
                                    <KeyRound className="size-4" />
                                    {t('superadmin.reset_two_factor')}
                                </Button>
                            )}

                            {user.role !== 'superadmin' && user.is_active && (
                                <Button
                                    variant="outline"
                                    size="sm"
                                    onClick={() => {
                                        router.flushAll();
                                        router.clearHistory();
                                        router.post(impersonate(user.id).url);
                                    }}
                                >
                                    <UserCog className="size-4" />
                                    {t('superadmin.impersonate')}
                                </Button>
                            )}

                            {!isSelf && (
                                <Button
                                    variant="ghost"
                                    size="sm"
                                    aria-label={t('common.delete')}
                                    title={t('common.delete')}
                                    onClick={() => {
                                        if (
                                            window.confirm(t('common.delete'))
                                        ) {
                                            router.delete(destroy(user.id).url);
                                        }
                                    }}
                                >
                                    <Trash2 className="size-4" />
                                </Button>
                            )}
                        </>
                    }
                />

                <div className="grid items-start gap-4 xl:grid-cols-2">
                    <div className="space-y-4">
                        <Card className="gap-4 py-5">
                            <CardHeader className="px-5">
                                <CardTitle className="text-sm font-semibold">
                                    {t('nav.profile')}
                                </CardTitle>
                            </CardHeader>
                            <CardContent className="px-5">
                                <Form
                                    key={user.id}
                                    {...update.form(user.id)}
                                    className="space-y-4"
                                >
                                    {({ processing, errors }) => (
                                        <>
                                            <div className="grid gap-2">
                                                <Label htmlFor="name">
                                                    {t('common.name')}
                                                </Label>
                                                <Input
                                                    id="name"
                                                    name="name"
                                                    defaultValue={user.name}
                                                    required
                                                />
                                                <InputError
                                                    message={errors.name}
                                                />
                                            </div>

                                            <div className="grid gap-2">
                                                <Label htmlFor="email">
                                                    {t('auth.email')}
                                                </Label>
                                                <Input
                                                    id="email"
                                                    name="email"
                                                    type="email"
                                                    defaultValue={user.email}
                                                    required
                                                />
                                                <InputError
                                                    message={errors.email}
                                                />
                                            </div>

                                            <div className="grid gap-2 sm:grid-cols-2">
                                                <div className="grid gap-2">
                                                    <Label htmlFor="role">
                                                        {t('common.role')}
                                                    </Label>
                                                    <select
                                                        id="role"
                                                        name={
                                                            isSelf
                                                                ? undefined
                                                                : 'role'
                                                        }
                                                        defaultValue={user.role}
                                                        disabled={isSelf}
                                                        className="border-input bg-card dark:bg-input/30 h-9 rounded-md border px-3 text-sm disabled:opacity-60"
                                                    >
                                                        {roles.map((role) => (
                                                            <option
                                                                key={role.value}
                                                                value={
                                                                    role.value
                                                                }
                                                            >
                                                                {role.label}
                                                            </option>
                                                        ))}
                                                    </select>
                                                    {isSelf && (
                                                        <input
                                                            type="hidden"
                                                            name="role"
                                                            value={user.role}
                                                        />
                                                    )}
                                                    <InputError
                                                        message={errors.role}
                                                    />
                                                </div>

                                                <div className="grid gap-2">
                                                    <Label htmlFor="locale">
                                                        {t('common.language')}
                                                    </Label>
                                                    <select
                                                        id="locale"
                                                        name="locale"
                                                        defaultValue={
                                                            user.locale
                                                        }
                                                        className="border-input bg-card dark:bg-input/30 h-9 rounded-md border px-3 text-sm"
                                                    >
                                                        {Object.entries(
                                                            locales,
                                                        ).map(
                                                            ([code, label]) => (
                                                                <option
                                                                    key={code}
                                                                    value={code}
                                                                >
                                                                    {label}
                                                                </option>
                                                            ),
                                                        )}
                                                    </select>
                                                </div>
                                            </div>

                                            <label className="flex items-center gap-2 text-sm">
                                                <Checkbox
                                                    name={
                                                        isSelf
                                                            ? undefined
                                                            : 'is_active'
                                                    }
                                                    value="1"
                                                    defaultChecked={
                                                        user.is_active
                                                    }
                                                    disabled={isSelf}
                                                />
                                                {isSelf && (
                                                    <input
                                                        type="hidden"
                                                        name="is_active"
                                                        value="1"
                                                    />
                                                )}
                                                {t('common.active')}
                                            </label>

                                            <div className="text-muted-foreground space-y-1 border-t pt-3 text-xs">
                                                <p>
                                                    {t(
                                                        'superadmin.stats.logins',
                                                    )}
                                                    :{' '}
                                                    {user.last_login_at
                                                        ? formatDateTime(
                                                              user.last_login_at,
                                                              locale,
                                                          )
                                                        : t('common.never')}
                                                </p>
                                                <p>
                                                    2FA:{' '}
                                                    {user.two_factor_enabled
                                                        ? t('common.yes')
                                                        : t('common.no')}
                                                </p>
                                            </div>

                                            <div className="flex justify-end">
                                                <Button disabled={processing}>
                                                    {processing && <Spinner />}
                                                    {t('common.save')}
                                                </Button>
                                            </div>
                                        </>
                                    )}
                                </Form>
                            </CardContent>
                        </Card>

                        {!isSelf && (
                            <Card className="gap-4 py-5">
                                <CardHeader className="px-5">
                                    <CardTitle className="flex items-center gap-2 text-sm font-semibold">
                                        <Lock className="size-4" />
                                        {t('superadmin.set_password')}
                                    </CardTitle>
                                    <CardDescription className="text-xs">
                                        {t('superadmin.set_password_hint')}
                                    </CardDescription>
                                </CardHeader>
                                <CardContent className="px-5">
                                    <Form
                                        {...updatePassword.form(user.id)}
                                        resetOnSuccess
                                        className="space-y-4"
                                    >
                                        {({ processing, errors }) => (
                                            <>
                                                <div className="grid gap-2">
                                                    <Label htmlFor="password">
                                                        {t('auth.new_password')}
                                                    </Label>
                                                    <PasswordInput
                                                        id="password"
                                                        name="password"
                                                        autoComplete="new-password"
                                                        required
                                                    />
                                                    <InputError
                                                        message={
                                                            errors.password
                                                        }
                                                    />
                                                </div>

                                                <div className="grid gap-2">
                                                    <Label htmlFor="password_confirmation">
                                                        {t(
                                                            'auth.confirm_password_label',
                                                        )}
                                                    </Label>
                                                    <PasswordInput
                                                        id="password_confirmation"
                                                        name="password_confirmation"
                                                        autoComplete="new-password"
                                                        required
                                                    />
                                                </div>

                                                <p className="text-muted-foreground text-xs">
                                                    {t(
                                                        'superadmin.set_password_sessions',
                                                    )}
                                                </p>

                                                <div className="flex justify-end">
                                                    <Button
                                                        variant="outline"
                                                        disabled={processing}
                                                    >
                                                        {processing && (
                                                            <Spinner />
                                                        )}
                                                        {t(
                                                            'superadmin.set_password',
                                                        )}
                                                    </Button>
                                                </div>
                                            </>
                                        )}
                                    </Form>
                                </CardContent>
                            </Card>
                        )}
                    </div>

                    <Card className="gap-0 overflow-hidden py-0">
                        <CardHeader className="border-b px-4 py-3">
                            <CardTitle className="text-sm font-semibold">
                                {t('superadmin.assign_company')}
                            </CardTitle>
                        </CardHeader>
                        <CardContent className="p-0">
                            <div className="space-y-2 border-b p-3">
                                <p className="text-muted-foreground text-xs">
                                    {t(
                                        user.role === 'client'
                                            ? 'superadmin.companies_for_client_hint'
                                            : 'superadmin.companies_for_staff_hint',
                                    )}
                                </p>

                                <EntityPicker
                                    entities={companies.map((company) => ({
                                        id: company.id,
                                        title: company.name,
                                        subtitle: company.eik,
                                    }))}
                                    selected={picked}
                                    onChange={setPicked}
                                    emptyText={t('superadmin.no_companies_yet')}
                                    rows={4}
                                />

                                <Button
                                    size="sm"
                                    variant="outline"
                                    className="w-full"
                                    onClick={assign}
                                    disabled={picked.length === 0}
                                >
                                    {t('superadmin.assign')}
                                    <Badge variant="secondary">
                                        {t(`roles.company_${companyRole}`)}
                                    </Badge>
                                </Button>
                            </div>

                            {assignments.length === 0 ? (
                                <p className="text-muted-foreground p-6 text-center text-sm">
                                    {t('common.no_results')}
                                </p>
                            ) : (
                                <Table>
                                    <TableHeader>
                                        <TableRow>
                                            <TableHead>
                                                {t('common.company')}
                                            </TableHead>
                                            <TableHead>
                                                {t('common.role')}
                                            </TableHead>
                                            <TableHead className="w-12" />
                                        </TableRow>
                                    </TableHeader>
                                    <TableBody>
                                        {assignments.map((assignment) => (
                                            <TableRow key={assignment.id}>
                                                <TableCell>
                                                    {assignment.name}
                                                    <span className="text-muted-foreground ml-2 text-xs">
                                                        {assignment.eik}
                                                    </span>
                                                </TableCell>
                                                <TableCell>
                                                    <Badge variant="secondary">
                                                        {t(
                                                            `roles.company_${assignment.role_in_company}`,
                                                        )}
                                                    </Badge>
                                                </TableCell>
                                                <TableCell>
                                                    <Button
                                                        variant="ghost"
                                                        size="icon"
                                                        className="size-8"
                                                        aria-label={t(
                                                            'superadmin.unassign',
                                                        )}
                                                        title={t(
                                                            'superadmin.unassign',
                                                        )}
                                                        onClick={() =>
                                                            unassign(
                                                                assignment.id,
                                                            )
                                                        }
                                                    >
                                                        <X className="size-4" />
                                                    </Button>
                                                </TableCell>
                                            </TableRow>
                                        ))}
                                    </TableBody>
                                </Table>
                            )}
                        </CardContent>
                    </Card>
                </div>
            </div>
        </>
    );
}
