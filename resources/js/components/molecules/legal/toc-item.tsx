import { LegalLink } from '@/components/atoms/legal/legal-link';

interface TocItemProps {
    id: string;
    label: string;
}

export function TocItem({ id, label }: TocItemProps) {
    return (
        <li>
            <LegalLink href={`#${id}`} className="text-muted-foreground hover:text-foreground block py-1 text-xs sm:text-sm">
                {label}
            </LegalLink>
        </li>
    );
}
