import { type BreadcrumbItem, type SharedData } from '@/types';
import { Head, usePage } from '@inertiajs/react';

import { AppearanceCard } from '@/components/settings/profile/appearance-card';
import { AvatarCard } from '@/components/settings/profile/avatar-card';
import { PasswordCard } from '@/components/settings/profile/password-card';
import AppLayout from '@/layouts/app-layout';
import SettingsLayout from '@/layouts/settings/layout';

const breadcrumbs: BreadcrumbItem[] = [
    {
        title: 'Profil',
        href: '/settings/profile',
    },
];

export default function ProfileSettingsView() {
    const { auth } = usePage<SharedData>().props;
    const user = auth.user;

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Profil" />

            <SettingsLayout title="Profil" description="Kelola foto profil dan kata sandi Anda">
                <div className="space-y-6">
                    <AvatarCard name={user?.name ?? ''} avatarUrl={user?.avatar_url} />
                    <AppearanceCard />
                    <PasswordCard />
                </div>
            </SettingsLayout>
        </AppLayout>
    );
}
