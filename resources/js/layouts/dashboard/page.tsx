import Heading from '@/components/atoms/heading';
import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem } from '@/types';
import { Head } from '@inertiajs/react';
import { type ReactNode } from 'react';

interface AdminPageProps {
    title?: string;
    description?: string;
    breadcrumbs: BreadcrumbItem[];
    children?: ReactNode;
}

export default function AdminPage({ title, description, breadcrumbs, children }: AdminPageProps) {
    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={title} />
            <div className="min-w-0 p-3 sm:p-4 lg:p-6">
                {title && <Heading title={title} description={description} />}

                {children ?? <p className="text-muted-foreground text-sm">Halaman {title?.toLowerCase() ?? 'ini'} — konten menyusul.</p>}
            </div>
        </AppLayout>
    );
}
