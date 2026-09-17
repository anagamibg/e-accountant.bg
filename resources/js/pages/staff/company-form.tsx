import { Form, Head, usePage } from '@inertiajs/react';
import { ClientSelect, type ClientOption } from '@/components/client-select';
import { CompanyFields } from '@/components/company-fields';
import { PageHeader } from '@/components/dashboard/page-header';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useTrans } from '@/lib/i18n';

/**
 * A new company record.
 *
 * Editing one happens on the company's own page, next to its data; this
 * screen exists for the one moment when there is nothing to show yet.
 */
export default function CompanyFormPage({
    clients = [],
    links,
}: {
    clients?: ClientOption[];
    links: { store: string; lookup: string };
}) {
    const { t } = useTrans();
    const isSuperadmin = usePage().props.auth?.user?.role === 'superadmin';

    return (
        <>
            <Head title={t('companies.new_company')} />

            <div className="mx-auto max-w-2xl space-y-6 p-4 md:p-6">
                <PageHeader title={t('companies.new_company')} />

                <Card className="p-5">
                    <Form
                        action={links.store}
                        method="post"
                        className="space-y-5"
                    >
                        {({ processing, errors }) => (
                            <>
                                <CompanyFields
                                    lookupUrl={links.lookup}
                                    errors={errors}
                                />

                                {(isSuperadmin || clients.length > 0) && (
                                    <ClientSelect clients={clients} />
                                )}

                                {isSuperadmin ? (
                                    <div className="grid gap-1">
                                        <Label className="flex items-center gap-2 text-sm font-medium">
                                            <Checkbox
                                                name="assign_me"
                                                value="1"
                                            />
                                            {t('companies.assign_me')}
                                        </Label>
                                        <p className="text-muted-foreground pl-6 text-xs">
                                            {t('companies.assign_me_hint')}
                                        </p>
                                    </div>
                                ) : (
                                    <p className="text-muted-foreground text-xs">
                                        {t('companies.assign_me_note')}
                                    </p>
                                )}

                                <div className="flex justify-end">
                                    <Button disabled={processing}>
                                        {processing && <Spinner />}
                                        {t('common.save')}
                                    </Button>
                                </div>
                            </>
                        )}
                    </Form>
                </Card>
            </div>
        </>
    );
}
