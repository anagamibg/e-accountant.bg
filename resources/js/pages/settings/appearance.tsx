import { Head } from '@inertiajs/react';
import AppearanceTabs from '@/components/appearance-tabs';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { useTrans } from '@/lib/i18n';

export default function Appearance() {
    const { t } = useTrans();

    return (
        <>
            <Head title={t('settings.appearance_title')} />

            <Card className="gap-5 py-5">
                <CardHeader className="px-5">
                    <CardTitle className="text-sm font-semibold">
                        {t('settings.appearance_title')}
                    </CardTitle>
                    <p className="text-muted-foreground text-sm">
                        {t('settings.appearance_subtitle')}
                    </p>
                </CardHeader>
                <CardContent className="px-5">
                    <AppearanceTabs />
                </CardContent>
            </Card>
        </>
    );
}
