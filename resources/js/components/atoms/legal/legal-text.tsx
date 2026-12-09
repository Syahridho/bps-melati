import { cn } from '@/lib/utils';
import { type ReactNode } from 'react';

interface LegalTextProps {
    children: ReactNode;
    className?: string;
}

export function LegalText({ children, className }: LegalTextProps) {
    return <p className={cn('text-muted-foreground text-sm leading-relaxed sm:text-base', className)}>{children}</p>;
}
