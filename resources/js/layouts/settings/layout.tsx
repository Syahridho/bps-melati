import Heading from '@/components/atoms/heading';
import { Button } from '@/components/ui/button';
import { Separator } from '@/components/ui/separator';
import { useAuthRole } from '@/hooks/use-auth-role';
import { cn } from '@/lib/utils';
import { type NavItem } from '@/types';
import { Link, usePage } from '@inertiajs/react';

export default function SettingsLayout({
    title = 'Pengaturan',
    description = 'Kelola profil dan pengaturan akun Anda',
    children,
}: {
    title?: string;
    description?: string;
    children: React.ReactNode;
}) {
    const { isAdmin, isOperatorTim } = useAuthRole();
    const pageUrl = usePage().url;
    const currentPath = pageUrl.split('?')[0].split('#')[0];

    const sidebarNavItems: NavItem[] = [
        ...(isAdmin
            ? [
                  {
                      title: 'Penugasan',
                      url: '/settings/assignment',
                      icon: null,
                  },
                  {
                      title: 'Batas Waktu Otomatis',
                      url: '/settings/auto-close',
                      icon: null,
                  },
                  {
                      title: 'Sumber Kanal',
                      url: '/settings/sumber-kanal',
                      icon: null,
                  },
                  {
                      title: 'Sensor Kata Kasar',
                      url: '/settings/sensors',
                      icon: null,
                  },
                  {
                      title: 'Klasifikasi Komentar',
                      url: '/settings/comment-classifier',
                      icon: null,
                  },
                  {
                      title: 'Laporan & Tanda Tangan',
                      url: '/settings/recap',
                      icon: null,
                  },
                  {
                      title: 'API Dokumentasi',
                      url: '/settings/api',
                      icon: null,
                  },
                  {
                      title: 'Android',
                      url: '/settings/android',
                      icon: null,
                  },
              ]
            : []),
        ...(!isOperatorTim
            ? [
                  {
                      title: 'Notifikasi',
                      url: '/settings/notification',
                      icon: null,
                  },
              ]
            : []),
        {
            title: 'Profil',
            url: '/settings/profile',
            icon: null,
        },
    ];

    return (
        <div className="px-4 py-6">
            <Heading title={title} description={description} />

            <div className="flex flex-col space-y-8 lg:flex-row lg:space-y-0 lg:space-x-12">
                <aside className="w-full max-w-xl lg:w-48">
                    <nav className="flex flex-col space-y-1 space-x-0">
                        {sidebarNavItems.map((item) => {
                            const isActive = currentPath === item.url;

                            return (
                                <Button
                                    key={item.url}
                                    size="sm"
                                    variant="ghost"
                                    asChild
                                    data-active={isActive}
                                    className={cn(
                                        'relative w-full justify-start transition-colors duration-150',
                                        isActive
                                            ? 'bg-[var(--nav-active-bg)] font-semibold text-[var(--nav-active-fg)] before:absolute before:top-1.5 before:bottom-1.5 before:left-0 before:w-[3px] before:rounded-full before:bg-[var(--nav-active-bar)] before:content-[""] hover:bg-[var(--nav-active-bg)] hover:text-[var(--nav-active-fg)]'
                                            : 'text-[var(--nav-fg-idle)] hover:bg-[var(--nav-hover-bg)] hover:text-[var(--nav-hover-fg)]',
                                    )}
                                >
                                    <Link href={item.url} aria-current={isActive ? 'page' : undefined}>
                                        {item.title}
                                    </Link>
                                </Button>
                            );
                        })}
                    </nav>
                </aside>

                <Separator className="my-6 md:hidden" />

                <div className="flex-1">
                    <section className="space-y-2">{children}</section>
                </div>
            </div>
        </div>
    );
}
