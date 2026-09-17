import { Form, Head, Link, router } from '@inertiajs/react';
import {
    Eye,
    FileSpreadsheet,
    FolderOpen,
    Trash2,
    Upload,
    UserPlus,
    X,
} from 'lucide-react';
import { useState } from 'react';
import { CompanyFields } from '@/components/company-fields';
import { ConfirmDeleteDialog } from '@/components/confirm-delete-dialog';
import { CoverageGrid } from '@/components/dashboard/coverage-grid';
import { PageHeader } from '@/components/dashboard/page-header';
import { EntityPicker } from '@/components/entity-picker';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Spinner } from '@/components/ui/spinner';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { companyIdentity } from '@/lib/company';
import { formatDateTime, formatFileSize, formatNumber } from '@/lib/format';
import { useTrans } from '@/lib/i18n';
import { IMPORT_STATUS_TONE, REPORT_TONE, toneOf } from '@/lib/tone';
import { cn } from '@/lib/utils';
import type { Coverage, ImportStatus, ReportType } from '@/types';

type Candidate = { id: number; name: string; email: string; role: string };

type Member = {
    id: number;
    name: string;
    email: string;
    role: string;
    role_in_company: string;
    url: string | null;
    detach_url: string | null;
};

type ImportRow = {
    id: number;
    report_type: ReportType | null;
    report_label: string;
    status: ImportStatus;
    status_label: string;
    period_label: string;
    original_filename: string;
    file_size: number;
    row_count: number;
    uploader: string | null;
    imported_at: string | null;
    created_at: string | null;
    url: string;
    delete_url: string | null;
};

type Props = {
    company: {
        id: number;
        name: string;
        eik: string;
        vat_number: string | null;
        city: string | null;
        address: string | null;
        mol: string | null;
        notes: string | null;
        is_active: boolean;
    };
    can: {
        upload: boolean;
        update: boolean;
        manage_access: boolean;
        delete: boolean;
    };
    links: {
        update: string;
        upload: string;
        client_view: string;
        documents: string;
        lookup: string;
        attach: string | null;
        destroy: string | null;
    };
    coverage: Coverage;
    documentCount: number;
    members: Member[];
    candidates: { clients: Candidate[]; accountants: Candidate[] } | null;
    erase: {
        imports: number;
        documents: number;
        postings: number;
        files: number;
        people: number;
    } | null;
    imports: ImportRow[];
};

/**
 * Everything about one company on a single page.
 *
 * There used to be two of these — an accountant's and a superadmin's — and
 * telling them apart meant reading the URL. Now the cards a reader is allowed
 * to act on are the ones they are shown, and the page is the same page
 * whichever area it was opened from.
 */
export default function StaffCompany({
    company,
    can,
    links,
    coverage,
    documentCount,
    members,
    candidates,
    erase,
    imports,
}: Props) {
    const { t, locale } = useTrans();

    const assign = (userId: number, roleInCompany: string) => {
        if (links.attach === null) {
            return;
        }

        router.post(links.attach, {
            user_id: userId,
            role_in_company: roleInCompany,
        });
    };

    return (
        <>
            <Head title={company.name} />

            <div className="space-y-6 p-4 md:p-6">
                <PageHeader
                    title={company.name}
                    subtitle={`${companyIdentity(company, t)}${company.city ? ` · ${company.city}` : ''}`}
                    actions={
                        <>
                            <Button asChild variant="outline" size="sm">
                                <Link href={links.documents}>
                                    <FolderOpen className="size-4" />
                                    {t('companies.client_documents')}
                                    {documentCount > 0 && (
                                        <Badge
                                            variant="secondary"
                                            className="ml-1"
                                        >
                                            {documentCount}
                                        </Badge>
                                    )}
                                </Link>
                            </Button>
                            <Button asChild variant="outline" size="sm">
                                <Link href={links.client_view}>
                                    <Eye className="size-4" />
                                    {t('companies.view_as_client')}
                                </Link>
                            </Button>
                            {can.upload && (
                                <Button asChild size="sm">
                                    <Link href={links.upload}>
                                        <Upload className="size-4" />
                                        {t('nav.upload')}
                                    </Link>
                                </Button>
                            )}
                        </>
                    }
                />

                <div className="grid gap-4 xl:grid-cols-2">
                    <Card className="gap-4 py-5">
                        <CardHeader className="px-5">
                            <CardTitle className="text-sm font-semibold">
                                {t('companies.company_details')}
                            </CardTitle>
                        </CardHeader>
                        <CardContent className="px-5">
                            <Form
                                action={links.update}
                                method="patch"
                                className="space-y-5"
                                disableWhileProcessing
                            >
                                {({ processing, errors }) => (
                                    <>
                                        <CompanyFields
                                            lookupUrl={links.lookup}
                                            defaults={{
                                                eik: company.eik,
                                                name: company.name,
                                                vat_number:
                                                    company.vat_number ?? '',
                                                city: company.city ?? '',
                                                address: company.address ?? '',
                                                mol: company.mol ?? '',
                                            }}
                                            errors={errors}
                                            readOnly={!can.update}
                                            // The record was checked once
                                            // already; looking it up again on
                                            // every edit would be noise.
                                            autoLookup={false}
                                        />

                                        {can.update && (
                                            <>
                                                <label className="flex items-center gap-2 text-sm">
                                                    <Checkbox
                                                        name="is_active"
                                                        value="1"
                                                        defaultChecked={
                                                            company.is_active
                                                        }
                                                    />
                                                    {t('common.active')}
                                                </label>

                                                <div className="flex justify-end">
                                                    <Button
                                                        disabled={processing}
                                                    >
                                                        {processing && (
                                                            <Spinner />
                                                        )}
                                                        {t('common.save')}
                                                    </Button>
                                                </div>
                                            </>
                                        )}
                                    </>
                                )}
                            </Form>
                        </CardContent>
                    </Card>

                    <div className="space-y-4">
                        <Card className="gap-0 overflow-hidden py-0">
                            <CardHeader className="border-b px-4 py-3">
                                <CardTitle className="text-sm font-semibold">
                                    {t('superadmin.who_sees_this')}
                                </CardTitle>
                                <p className="text-muted-foreground text-xs">
                                    {t('superadmin.who_sees_this_hint')}
                                </p>
                            </CardHeader>
                            <CardContent className="p-0">
                                {members.length === 0 ? (
                                    <p className="text-muted-foreground p-6 text-center text-sm">
                                        {t('superadmin.nobody_assigned')}
                                    </p>
                                ) : (
                                    <Table>
                                        <TableBody>
                                            {members.map((member) => (
                                                <TableRow key={member.id}>
                                                    <TableCell>
                                                        {member.url ? (
                                                            <Link
                                                                href={
                                                                    member.url
                                                                }
                                                                className="font-medium hover:underline"
                                                            >
                                                                {member.name}
                                                            </Link>
                                                        ) : (
                                                            <span className="font-medium">
                                                                {member.name}
                                                            </span>
                                                        )}
                                                        <p className="text-muted-foreground truncate text-xs">
                                                            {member.email}
                                                        </p>
                                                    </TableCell>
                                                    <TableCell>
                                                        <Badge
                                                            variant={
                                                                member.role_in_company ===
                                                                'client'
                                                                    ? 'secondary'
                                                                    : 'outline'
                                                            }
                                                        >
                                                            {t(
                                                                `roles.company_${member.role_in_company}`,
                                                            )}
                                                        </Badge>
                                                    </TableCell>
                                                    <TableCell className="w-12">
                                                        {member.detach_url && (
                                                            <Button
                                                                variant="ghost"
                                                                size="icon"
                                                                className="size-8"
                                                                aria-label={t(
                                                                    'superadmin.unassign',
                                                                )}
                                                                onClick={() =>
                                                                    router.delete(
                                                                        member.detach_url as string,
                                                                    )
                                                                }
                                                            >
                                                                <X className="size-4" />
                                                            </Button>
                                                        )}
                                                    </TableCell>
                                                </TableRow>
                                            ))}
                                        </TableBody>
                                    </Table>
                                )}

                                {candidates && (
                                    <div className="grid gap-4 border-t p-4 sm:grid-cols-2">
                                        <AssignBlock
                                            title={t(
                                                'superadmin.assign_client',
                                            )}
                                            hint={t(
                                                'superadmin.assign_client_hint',
                                            )}
                                            emptyText={t(
                                                'superadmin.no_clients_available',
                                            )}
                                            candidates={candidates.clients}
                                            onAssign={(id) =>
                                                assign(id, 'client')
                                            }
                                        />
                                        <AssignBlock
                                            title={t(
                                                'superadmin.assign_accountant',
                                            )}
                                            hint={t(
                                                'superadmin.assign_accountant_hint',
                                            )}
                                            emptyText={t(
                                                'superadmin.no_accountants_available',
                                            )}
                                            candidates={candidates.accountants}
                                            onAssign={(id) =>
                                                assign(id, 'accountant')
                                            }
                                        />
                                    </div>
                                )}
                            </CardContent>
                        </Card>

                        <Card className="gap-4 py-5">
                            <CardHeader className="px-5">
                                <CardTitle className="text-sm font-semibold">
                                    {t('companies.coverage')}
                                </CardTitle>
                            </CardHeader>
                            <CardContent className="px-5">
                                <CoverageGrid coverage={coverage} />
                            </CardContent>
                        </Card>
                    </div>
                </div>

                <Card className="gap-0 overflow-hidden py-0">
                    <CardHeader className="border-b px-4 py-3">
                        <CardTitle className="text-sm font-semibold">
                            {t('imports.history')}
                        </CardTitle>
                    </CardHeader>
                    <CardContent className="p-0">
                        {imports.length === 0 ? (
                            <p className="text-muted-foreground p-6 text-center text-sm">
                                {t('imports.no_history')}
                            </p>
                        ) : (
                            <Table>
                                <TableHeader>
                                    <TableRow>
                                        <TableHead className="min-w-48">
                                            {t('common.name')}
                                        </TableHead>
                                        <TableHead>
                                            {t('common.period')}
                                        </TableHead>
                                        <TableHead>
                                            {t('common.status')}
                                        </TableHead>
                                        <TableHead className="hidden text-right lg:table-cell">
                                            {t('imports.row_count')}
                                        </TableHead>
                                        <TableHead>
                                            {t('documents.uploaded_at')}
                                        </TableHead>
                                        <TableHead className="w-12" />
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {imports.map((item) => (
                                        <TableRow key={item.id}>
                                            <TableCell>
                                                <Link
                                                    href={item.url}
                                                    className="flex items-center gap-2 font-medium hover:underline"
                                                >
                                                    {/* Colour says which
                                                        report this is, the
                                                        same colour it has on
                                                        the customer's own
                                                        screen. */}
                                                    <FileSpreadsheet
                                                        className={cn(
                                                            'size-4 shrink-0',
                                                            toneOf(
                                                                item.report_type
                                                                    ? REPORT_TONE[
                                                                          item
                                                                              .report_type
                                                                      ]
                                                                    : undefined,
                                                            ).icon,
                                                        )}
                                                    />
                                                    {item.report_label}
                                                </Link>
                                                <p className="text-muted-foreground truncate text-xs">
                                                    {item.original_filename} ·{' '}
                                                    {formatFileSize(
                                                        item.file_size,
                                                        locale,
                                                    )}
                                                </p>
                                            </TableCell>
                                            <TableCell className="text-xs whitespace-nowrap">
                                                {item.period_label}
                                            </TableCell>
                                            <TableCell>
                                                <Badge
                                                    variant="outline"
                                                    className={
                                                        toneOf(
                                                            IMPORT_STATUS_TONE[
                                                                item.status
                                                            ],
                                                        ).badge
                                                    }
                                                >
                                                    {item.status_label}
                                                </Badge>
                                            </TableCell>
                                            <TableCell className="tabular hidden text-right text-xs lg:table-cell">
                                                {formatNumber(
                                                    item.row_count,
                                                    locale,
                                                    0,
                                                )}
                                            </TableCell>
                                            <TableCell className="text-muted-foreground text-xs whitespace-nowrap">
                                                {formatDateTime(
                                                    item.imported_at ??
                                                        item.created_at,
                                                    locale,
                                                )}
                                                {item.uploader && (
                                                    <span className="block">
                                                        {item.uploader}
                                                    </span>
                                                )}
                                            </TableCell>
                                            <TableCell>
                                                {item.delete_url && (
                                                    <ConfirmDeleteDialog
                                                        trigger={
                                                            <Button
                                                                variant="ghost"
                                                                size="icon"
                                                                className="size-8"
                                                                aria-label={t(
                                                                    'common.delete',
                                                                )}
                                                            >
                                                                <Trash2 className="size-4" />
                                                            </Button>
                                                        }
                                                        title={t(
                                                            'imports.delete_title',
                                                        )}
                                                        description={t(
                                                            'imports.delete_hint',
                                                        )}
                                                        consequences={[
                                                            `${item.report_label} · ${item.period_label}`,
                                                            item.original_filename,
                                                        ]}
                                                        onConfirm={() =>
                                                            router.delete(
                                                                item.delete_url as string,
                                                            )
                                                        }
                                                    />
                                                )}
                                            </TableCell>
                                        </TableRow>
                                    ))}
                                </TableBody>
                            </Table>
                        )}
                    </CardContent>
                </Card>

                {can.delete && erase && links.destroy && (
                    <Card className="border-destructive/40 gap-3 py-5">
                        <CardHeader className="px-5">
                            <CardTitle className="text-destructive text-sm font-semibold">
                                {t('superadmin.danger_zone')}
                            </CardTitle>
                            <p className="text-muted-foreground text-xs">
                                {t('superadmin.delete_company_hint')}
                            </p>
                        </CardHeader>
                        <CardContent className="px-5">
                            <ConfirmDeleteDialog
                                trigger={
                                    <Button variant="destructive" size="sm">
                                        <Trash2 className="size-4" />
                                        {t('superadmin.delete_company')}
                                    </Button>
                                }
                                title={t('superadmin.delete_company')}
                                description={t(
                                    'superadmin.delete_company_warning',
                                    { name: company.name },
                                )}
                                consequences={[
                                    t('superadmin.erase_imports', {
                                        count: erase.imports,
                                    }),
                                    t('superadmin.erase_documents', {
                                        count: erase.documents,
                                    }),
                                    t('superadmin.erase_postings', {
                                        count: erase.postings,
                                    }),
                                    t('superadmin.erase_people', {
                                        count: erase.people,
                                    }),
                                ]}
                                requireText={company.name}
                                confirmLabel={t('superadmin.delete_company')}
                                onConfirm={(typed) =>
                                    router.delete(links.destroy as string, {
                                        data: { confirm: typed },
                                    })
                                }
                            />
                        </CardContent>
                    </Card>
                )}
            </div>
        </>
    );
}

/**
 * One role's worth of assignment: search, pick, add.
 *
 * Two of these replace a single "assign a user" control with a role select
 * next to it. The old one asked the reader to already know what the two roles
 * mean; this one says it above each list.
 */
function AssignBlock({
    title,
    hint,
    emptyText,
    candidates,
    onAssign,
}: {
    title: string;
    hint: string;
    emptyText: string;
    candidates: Candidate[];
    onAssign: (userId: number) => void;
}) {
    const { t } = useTrans();
    const [selected, setSelected] = useState<number[]>([]);

    return (
        <div className="space-y-2">
            <div>
                <p className="text-sm font-medium">{title}</p>
                <p className="text-muted-foreground text-xs">{hint}</p>
            </div>

            <EntityPicker
                entities={candidates.map((candidate) => ({
                    id: candidate.id,
                    title: candidate.name,
                    subtitle: candidate.email,
                }))}
                selected={selected}
                onChange={setSelected}
                emptyText={emptyText}
                rows={4}
            />

            {candidates.length > 0 && (
                <Button
                    size="sm"
                    variant="outline"
                    className="w-full"
                    disabled={selected.length === 0}
                    onClick={() => {
                        onAssign(selected[0]);
                        setSelected([]);
                    }}
                >
                    <UserPlus className="size-4" />
                    {t('superadmin.assign')}
                </Button>
            )}
        </div>
    );
}
