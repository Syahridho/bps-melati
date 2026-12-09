import AppLogo from '@/components/atoms/app-logo';
import { LegalLink } from '@/components/atoms/legal/legal-link';
import { Head, Link } from '@inertiajs/react';
import { type ReactNode } from 'react';

interface PublicLegalLayoutProps {
    title: string;
    description: string;
    canonicalUrl: string;
    organization: string;
    children: ReactNode;
}

export function PublicLegalLayout({ title, description, canonicalUrl, organization, children }: PublicLegalLayoutProps) {
    const currentYear = new Date().getFullYear();

    return (
        <div className="bg-background text-foreground flex min-h-screen flex-col">
            <Head title={title}>
                <meta head-key="description" name="description" content={description} />
                <link head-key="canonical" rel="canonical" href={canonicalUrl} />
            </Head>

            <a
                href="#main-content"
                className="bg-primary text-primary-foreground sr-only focus:not-sr-only focus:fixed focus:top-4 focus:left-4 focus:z-50 focus:rounded-md focus:px-3 focus:py-2 focus:text-sm focus:font-medium"
            >
                Lompat ke konten utama
            </a>

            <header className="bg-background/95 supports-[backdrop-filter]:bg-background/80 sticky top-0 z-40 border-b backdrop-blur">
                <div className="mx-auto flex h-14 max-w-5xl items-center justify-between gap-4 px-4 sm:px-6">
                    <Link href={route('home')} className="flex items-center gap-2 focus-visible:ring-2 focus-visible:outline-none">
                        <AppLogo />
                    </Link>
                    <LegalLink href={route('home')} className="text-xs font-medium sm:text-sm">
                        Beranda
                    </LegalLink>
                </div>
            </header>

            <main id="main-content" className="mx-auto w-full max-w-5xl flex-1 px-4 py-8 sm:px-6 sm:py-10">
                {children}
            </main>

            <footer className="border-t">
                <div className="text-muted-foreground mx-auto flex max-w-5xl flex-col gap-3 px-4 py-6 text-xs sm:flex-row sm:items-center sm:justify-between sm:px-6">
                    <p>
                        &copy; {currentYear} {organization}.
                    </p>
                    <nav aria-label="Tautan dokumen legal" className="flex flex-wrap items-center gap-4">
                        <LegalLink href={route('legal.privacy')}>Kebijakan Privasi</LegalLink>
                        <LegalLink href={route('legal.terms')}>Syarat &amp; Ketentuan</LegalLink>
                        <LegalLink href={route('legal.data-deletion')}>Penghapusan Data</LegalLink>
                    </nav>
                </div>
            </footer>
        </div>
    );
}
