import { cn } from '@/lib/utils';

interface LegalListProps {
    items: string[];
    ordered?: boolean;
    className?: string;
}

export function LegalList({ items, ordered = false, className }: LegalListProps) {
    const Tag = ordered ? 'ol' : 'ul';

    return (
        <Tag
            className={cn(
                'text-muted-foreground space-y-2 pl-5 text-sm leading-relaxed sm:text-base',
                ordered ? 'list-decimal' : 'list-disc',
                className,
            )}
        >
            {items.map((item, idx) => (
                <li key={idx}>{item}</li>
            ))}
        </Tag>
    );
}
