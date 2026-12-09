import { cn } from '@/lib/utils';
import { type ReactNode } from 'react';

interface LegalHeadingProps {
    as?: 'h1' | 'h2';
    id?: string;
    children: ReactNode;
    className?: string;
}

export function LegalHeading({ as = 'h2', id, children, className }: LegalHeadingProps) {
    if (as === 'h1') {
        return (
            <h1 id={id} className={cn('text-foreground scroll-mt-24 text-2xl font-bold tracking-tight sm:text-3xl', className)}>
                {children}
            </h1>
        );
    }

    return (
        <h2 id={id} className={cn('text-foreground scroll-mt-24 text-lg font-semibold tracking-tight sm:text-xl', className)}>
            {children}
        </h2>
    );
}
