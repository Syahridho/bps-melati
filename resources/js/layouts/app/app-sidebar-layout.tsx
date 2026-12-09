import { AppContent } from '@/components/templates/layout/app-content';
import { AppShell } from '@/components/templates/layout/app-shell';
import { AppSidebar } from '@/components/organisms/navigation/app-sidebar';
import { MetaTokenBanner } from '@/components/molecules/meta-token-banner';
import { AppSidebarHeader } from '@/components/organisms/navigation/app-sidebar-header';
import { Toaster } from '@/components/ui/toaster';
import { useOnlinePresence } from '@/hooks/use-online-presence';
import { useRatingSettingToast } from '@/hooks/use-rating-setting-toast';
import { useReporterReplyToast } from '@/hooks/use-reporter-reply-toast';
import { type BreadcrumbItem, type SharedData } from '@/types';
import { usePage } from '@inertiajs/react';

export default function AppSidebarLayout({ children, breadcrumbs = [] }: { children: React.ReactNode; breadcrumbs?: BreadcrumbItem[] }) {
    const { auth, meta_token_issue } = usePage<SharedData>().props;

    useOnlinePresence();

    useRatingSettingToast();

    // Dipasang sekali di layout agar toast "Balasan baru dari pelapor" muncul
    // di seluruh halaman dashboard tanpa perlu listener per halaman.
    useReporterReplyToast(auth?.user?.id ?? null);

    return (
        <AppShell variant="sidebar">
            <AppSidebar />
            <AppContent variant="sidebar">
                <AppSidebarHeader breadcrumbs={breadcrumbs} />
                <MetaTokenBanner issue={meta_token_issue} />
                {children}
            </AppContent>
            <Toaster position="bottom-right" closeButton richColors />
        </AppShell>
    );
}
