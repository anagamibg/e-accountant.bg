import AppLogoIcon from '@/components/app-logo-icon';

export default function AppLogo() {
    return (
        <>
            <AppLogoIcon className="size-8 shrink-0" />
            <div className="ml-1 grid flex-1 text-left">
                <span className="truncate text-sm leading-tight font-semibold">
                    e-accountant
                </span>
                <span className="text-muted-foreground truncate text-[11px] leading-tight">
                    by Anagami
                </span>
            </div>
        </>
    );
}
