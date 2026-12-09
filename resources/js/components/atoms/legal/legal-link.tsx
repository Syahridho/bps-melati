import { cn } from '@/lib/utils';
import { Link } from '@inertiajs/react';
import { type ReactNode } from 'react';

interface LegalLinkProps {
    href: string;
    children: ReactNode;
    external?: boolean;
    className?: string;
}

export function LegalLink({ href, children, external = false, className }: LegalLinkProps) {
    const baseClass = cn(
        'text-primary underline-offset-4 hover:underline focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none rounded-sm',
        className,
    );

    if (external || href.startsWith('mailto:') || href.startsWith('#')) {
        return (
            <a href={href} className={baseClass}>
                {children}
            </a>
        );
    }

    return (
        <Link href={href} className={baseClass}>
            {children}
        </Link>
    );
}
