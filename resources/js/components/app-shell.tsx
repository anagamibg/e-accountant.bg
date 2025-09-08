import { usePage } from '@inertiajs/react';
import type { CSSProperties, ReactNode } from 'react';
import { SidebarProvider } from '@/components/ui/sidebar';
import { useAreas } from '@/lib/navigation';
import type { AppVariant } from '@/types';

type Props = {
    children: ReactNode;
    variant?: AppVariant;
};

export function AppShell({ children, variant = 'sidebar' }: Props) {
    const isOpen = usePage().props.sidebarOpen;
    const { areas } = useAreas();

    if (variant === 'header') {
        return (
            <div className="flex min-h-screen w-full flex-col">{children}</div>
        );
    }

    // Room for the area rail, for the people who have one.
    const style = {
        '--sidebar-width': areas.length > 1 ? '19rem' : '16rem',
    } as CSSProperties;

    return (
        <SidebarProvider defaultOpen={isOpen} style={style}>
            {children}
        </SidebarProvider>
    );
}
