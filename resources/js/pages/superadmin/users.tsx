import { Form, Head, Link, router } from '@inertiajs/react';
import {
    AlertCircle,
    CheckCircle2,
    Plus,
    Search,
    ShieldCheck,
} from 'lucide-react';
import { useState } from 'react';
import { PageHeader } from '@/components/dashboard/page-header';
import { DataPagination, type Paginated } from '@/components/data-pagination';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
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
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Spinner } from '@/components/ui/spinner';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from '@/components/ui/tooltip';
import { EntityPicker } from '@/components/entity-picker';
import PasswordInput from '@/components/password-input';
import { formatDateTime } from '@/lib/format';
import { useTrans } from '@/lib/i18n';
import { activate, show, store } from '@/routes/superadmin/users';

type UserRow = {
    id: number;
    name: string;
    email: string;
    role: string;
    role_label: string;
    locale: string;
    is_active: boolean;
    two_factor_enabled: boolean;
    companies_count: number;
    email_verified: boolean;
    is_pending: boolean;
    last_login_at: string | null;
};

type Props = {
    /** Which population this page administers. */
    variant: 'staff' | 'clients';
    users: Paginated<UserRow>;
    filters: { role?: string; status?: string; search?: string };
    roles: { value: string; label: string }[];
    companies: { id: number; name: string; eik: string }[];
    mailEnabled: boolean;
    pendingCount: number;
};

const ALL = '__all__';

/**
 * Account administration.
 *
 * Staff and customers are separate pages. They are separate jobs: for a
 * client what matters is which companies they can see, for an accountant it
 * is what they may do, and one mixed list answered neither question well.
 */
export default function SuperadminUsers({
    variant,
    users,
    filters,
    roles,
    companies,
    mailEnabled,
    pendingCount,
}: Props) {
    const { t, locale } = useTrans();
    const [search, setSearch] = useState(filters.search ?? '');
    const [open, setOpen] = useState(false);
    const [assigned, setAssigned] = useState<number[]>([]);
    const [withPassword, setWithPassword] = useState(false);

    const isClients = variant === 'clients';
    const title = isClients ? t('superadmin.clients') : t('superadmin.users');
    const subtitle = isClients
        ? t('superadmin.clients_subtitle')
        : t('superadmin.staff_subtitle');

    const apply = (next: Record<string, string | undefined>) => {
        const params = new URLSearchParams(window.location.search);

        for (const [key, value] of Object.entries(next)) {
            if (!value || value === ALL) {
                params.delete(key);
            } else {
                params.set(key, value);
            }
        }

        params.delete('page');
        router.get(`${window.location.pathname}?${params}`, undefined, {
            preserveState: true,
            replace: true,
        });
    };

    return (
        <>
            <Head title={title} />

            <div className="space-y-6 p-4 md:p-6">
                <PageHeader
                    title={title}
                    subtitle={subtitle}
                    actions={
                        <Dialog open={open} onOpenChange={setOpen}>
                            <DialogTrigger asChild>
                                <Button size="sm">
                                    <Plus className="size-4" />
                                    {isClients
                                        ? t('superadmin.new_client')
                                        : t('superadmin.new_user')}
                                </Button>
                            </DialogTrigger>
                            <DialogContent className="max-h-[85vh] overflow-y-auto">
                                <DialogHeader>
                                    <DialogTitle>
                                        {isClients
                                            ? t('superadmin.new_client')
                                            : t('superadmin.new_user')}
                                    </DialogTitle>
                                    <DialogDescription>
                                        {isClients
                                            ? t('superadmin.new_client_hint')
                                            : t('superadmin.new_user_hint')}
                                    </DialogDescription>
                                </DialogHeader>

                                <Form
                                    {...store.form()}
                                    onSuccess={() => {
                                        setOpen(false);
                                        setAssigned([]);
                                        setWithPassword(false);
                                    }}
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
                                                    required
                                                />
                                                <InputError
                                                    message={errors.email}
                                                />
                                            </div>

                                            {isClients ? (
                                                <input
                                                    type="hidden"
                                                    name="role"
                                                    value="client"
                                                />
                                            ) : (
                                                <div className="grid gap-2">
                                                    <Label htmlFor="role">
                                                        {t('common.role')}
                                                    </Label>
                                                    <select
                                                        id="role"
                                                        name="role"
                                                        defaultValue="accountant"
                                                        className="border-input bg-background h-9 rounded-md border px-3 text-sm"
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
                                                    <InputError
                                                        message={errors.role}
                                                    />
                                                </div>
                                            )}

                                            <div className="grid gap-2 border-t pt-4">
                                                <Label>
                                                    {t(
                                                        isClients
                                                            ? 'superadmin.companies_for_client'
                                                            : 'superadmin.companies_for_staff',
                                                    )}
                                                    <span className="text-muted-foreground ml-1 text-xs font-normal">
                                                        ({t('common.optional')})
                                                    </span>
                                                </Label>
                                                <EntityPicker
                                                    multiple
                                                    name="company_ids[]"
                                                    entities={companies.map(
                                                        (item) => ({
                                                            id: item.id,
                                                            title: item.name,
                                                            subtitle: item.eik,
                                                        }),
                                                    )}
                                                    selected={assigned}
                                                    onChange={setAssigned}
                                                    emptyText={t(
                                                        'superadmin.no_companies_yet',
                                                    )}
                                                    rows={4}
                                                />
                                                <p className="text-muted-foreground text-xs">
                                                    {t(
                                                        isClients
                                                            ? 'superadmin.companies_for_client_hint'
                                                            : 'superadmin.companies_for_staff_hint',
                                                    )}
                                                </p>
                                            </div>

                                            <div className="grid gap-2 border-t pt-4">
                                                <label className="flex items-center gap-2 text-sm font-medium">
                                                    <Checkbox
                                                        checked={withPassword}
                                                        onCheckedChange={(
                                                            checked,
                                                        ) =>
                                                            setWithPassword(
                                                                checked ===
                                                                    true,
                                                            )
                                                        }
                                                    />
                                                    {t(
                                                        'superadmin.set_password_now',
                                                    )}
                                                </label>
                                                <p className="text-muted-foreground pl-6 text-xs">
                                                    {t(
                                                        mailEnabled
                                                            ? 'superadmin.set_password_now_hint'
                                                            : 'superadmin.set_password_now_required',
                                                    )}
                                                </p>

                                                {withPassword && (
                                                    <div className="grid gap-2 pl-6">
                                                        <PasswordInput
                                                            name="password"
                                                            autoComplete="new-password"
                                                            placeholder={t(
                                                                'auth.new_password',
                                                            )}
                                                            required
                                                        />
                                                        <PasswordInput
                                                            name="password_confirmation"
                                                            autoComplete="new-password"
                                                            placeholder={t(
                                                                'auth.confirm_password_label',
                                                            )}
                                                            required
                                                        />
                                                        <InputError
                                                            message={
                                                                errors.password
                                                            }
                                                        />
                                                    </div>
                                                )}
                                            </div>

                                            <DialogFooter>
                                                <Button disabled={processing}>
                                                    {processing && <Spinner />}
                                                    {t('common.create')}
                                                </Button>
                                            </DialogFooter>
                                        </>
                                    )}
                                </Form>
                            </DialogContent>
                        </Dialog>
                    }
                />

                <Card className="gap-0 overflow-hidden py-0">
                    <div className="flex flex-wrap items-center gap-2 border-b p-3">
                        <div className="relative min-w-0 flex-1 sm:max-w-sm">
                            <Search className="text-muted-foreground absolute top-1/2 left-3 size-4 -translate-y-1/2" />
                            <Input
                                value={search}
                                onChange={(event) =>
                                    setSearch(event.target.value)
                                }
                                onKeyDown={(event) =>
                                    event.key === 'Enter' && apply({ search })
                                }
                                placeholder={t('common.search')}
                                className="pl-9"
                            />
                        </div>

                        {!isClients && (
                            <Select
                                value={filters.role || ALL}
                                onValueChange={(value) =>
                                    apply({ role: value })
                                }
                            >
                                <SelectTrigger className="w-[180px]">
                                    <SelectValue
                                        placeholder={t('common.role')}
                                    />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value={ALL}>
                                        {t('common.all')}
                                    </SelectItem>
                                    {roles.map((role) => (
                                        <SelectItem
                                            key={role.value}
                                            value={role.value}
                                        >
                                            {role.label}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        )}

                        <Select
                            value={filters.status || ALL}
                            onValueChange={(value) => apply({ status: value })}
                        >
                            <SelectTrigger className="w-[200px]">
                                <SelectValue
                                    placeholder={t('superadmin.filter_status')}
                                />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value={ALL}>
                                    {t('common.all')}
                                </SelectItem>
                                <SelectItem value="pending">
                                    {t('superadmin.status_pending')}
                                </SelectItem>
                                <SelectItem value="unverified">
                                    {t('superadmin.status_unverified')}
                                </SelectItem>
                                <SelectItem value="inactive">
                                    {t('superadmin.status_inactive')}
                                </SelectItem>
                            </SelectContent>
                        </Select>

                        {pendingCount > 0 && (
                            <Badge
                                variant="outline"
                                className="ml-auto border-amber-500/40 text-amber-700 dark:text-amber-300"
                            >
                                <AlertCircle className="size-3" />
                                {t('superadmin.pending_count', {
                                    count: pendingCount,
                                })}
                            </Badge>
                        )}
                    </div>

                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead className="min-w-52">
                                    {t('common.name')}
                                </TableHead>
                                {!isClients && (
                                    <TableHead>{t('common.role')}</TableHead>
                                )}
                                <TableHead className="text-right">
                                    {t('common.companies')}
                                </TableHead>
                                <TableHead>{t('common.status')}</TableHead>
                                <TableHead>2FA</TableHead>
                                <TableHead>
                                    {t('superadmin.stats.logins')}
                                </TableHead>
                                <TableHead className="text-right">
                                    {t('common.actions')}
                                </TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {users.data.map((user) => {
                                const needsHelp =
                                    !user.is_active ||
                                    !user.email_verified ||
                                    user.is_pending;

                                return (
                                    <TableRow key={user.id}>
                                        <TableCell>
                                            <Link
                                                href={show(user.id)}
                                                className="font-medium hover:underline"
                                            >
                                                {user.name}
                                            </Link>
                                            <p className="text-muted-foreground truncate text-xs">
                                                {user.email}
                                            </p>
                                        </TableCell>

                                        {!isClients && (
                                            <TableCell>
                                                <Badge variant="secondary">
                                                    {user.role_label}
                                                </Badge>
                                            </TableCell>
                                        )}

                                        <TableCell className="tabular text-right">
                                            {user.companies_count}
                                        </TableCell>

                                        <TableCell>
                                            <div className="flex flex-wrap gap-1">
                                                {!user.is_active && (
                                                    <Badge variant="destructive">
                                                        {t('common.inactive')}
                                                    </Badge>
                                                )}
                                                {user.is_active &&
                                                    !user.email_verified && (
                                                        <Badge
                                                            variant="outline"
                                                            className="border-amber-500/40 text-amber-700 dark:text-amber-300"
                                                        >
                                                            {t(
                                                                'superadmin.unverified',
                                                            )}
                                                        </Badge>
                                                    )}
                                                {user.is_active &&
                                                    user.email_verified &&
                                                    user.is_pending && (
                                                        <Badge variant="outline">
                                                            {t(
                                                                'superadmin.pending',
                                                            )}
                                                        </Badge>
                                                    )}
                                                {user.is_active &&
                                                    user.email_verified &&
                                                    !user.is_pending && (
                                                        <Badge variant="outline">
                                                            {t('common.active')}
                                                        </Badge>
                                                    )}
                                            </div>
                                        </TableCell>

                                        <TableCell>
                                            {user.two_factor_enabled && (
                                                <ShieldCheck className="text-positive size-4" />
                                            )}
                                        </TableCell>

                                        <TableCell className="text-muted-foreground text-xs whitespace-nowrap">
                                            {user.last_login_at
                                                ? formatDateTime(
                                                      user.last_login_at,
                                                      locale,
                                                  )
                                                : t(
                                                      'superadmin.never_signed_in',
                                                  )}
                                        </TableCell>

                                        <TableCell className="text-right">
                                            {needsHelp && (
                                                <Tooltip>
                                                    <TooltipTrigger asChild>
                                                        <Button
                                                            variant="outline"
                                                            size="sm"
                                                            onClick={() =>
                                                                router.post(
                                                                    activate(
                                                                        user.id,
                                                                    ).url,
                                                                    {
                                                                        invite: true,
                                                                    },
                                                                    {
                                                                        preserveScroll: true,
                                                                    },
                                                                )
                                                            }
                                                        >
                                                            <CheckCircle2 className="size-4" />
                                                            <span className="hidden lg:inline">
                                                                {t(
                                                                    'superadmin.activate',
                                                                )}
                                                            </span>
                                                        </Button>
                                                    </TooltipTrigger>
                                                    <TooltipContent>
                                                        {t(
                                                            'superadmin.activate_hint',
                                                        )}
                                                    </TooltipContent>
                                                </Tooltip>
                                            )}
                                        </TableCell>
                                    </TableRow>
                                );
                            })}
                        </TableBody>
                    </Table>

                    <DataPagination
                        from={users.from}
                        to={users.to}
                        total={users.total}
                        links={users.links}
                    />
                </Card>
            </div>
        </>
    );
}
