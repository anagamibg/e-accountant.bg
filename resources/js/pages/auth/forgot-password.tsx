import { Form, Head } from '@inertiajs/react';
import InputError from '@/components/input-error';
import TextLink from '@/components/text-link';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useTrans } from '@/lib/i18n';
import { login } from '@/routes';
import { email } from '@/routes/password';

export default function ForgotPassword({ status }: { status?: string }) {
    const { t } = useTrans();

    return (
        <>
            <Head title={t('auth.forgot_title')} />

            {status && (
                <div className="border-primary/30 bg-primary/5 text-primary rounded-md border p-3 text-center text-sm font-medium">
                    {status}
                </div>
            )}

            <div className="space-y-6">
                <Form {...email.form()}>
                    {({ processing, errors }) => (
                        <>
                            <div className="grid gap-2">
                                <Label htmlFor="email">{t('auth.email')}</Label>
                                <Input
                                    id="email"
                                    type="email"
                                    name="email"
                                    autoComplete="off"
                                    autoFocus
                                    placeholder="name@company.bg"
                                />
                                <InputError message={errors.email} />
                            </div>

                            <Button
                                className="mt-6 w-full"
                                disabled={processing}
                                data-test="email-password-reset-link-button"
                            >
                                {processing && <Spinner />}
                                {t('auth.send_reset_link')}
                            </Button>
                        </>
                    )}
                </Form>

                <div className="text-muted-foreground space-x-1 text-center text-sm">
                    <span>{t('auth.return_to')}</span>
                    <TextLink href={login()}>{t('auth.sign_in')}</TextLink>
                </div>
            </div>
        </>
    );
}

ForgotPassword.layout = {
    titleKey: 'auth.forgot_title',
    descriptionKey: 'auth.forgot_subtitle',
};
