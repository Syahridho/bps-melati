import { Badge } from '@/components/ui/badge';

interface UpdatedAtBadgeProps {
    date: string;
}

function formatLegalDate(value: string): string {
    const parsed = new Date(value.length === 10 ? `${value}T00:00:00+07:00` : value);
    if (Number.isNaN(parsed.getTime())) {
        return value;
    }

    return parsed.toLocaleDateString('id-ID', {
        day: 'numeric',
        month: 'long',
        year: 'numeric',
        timeZone: 'Asia/Jakarta',
    });
}

export function UpdatedAtBadge({ date }: UpdatedAtBadgeProps) {
    return (
        <Badge variant="secondary" className="font-normal">
            Diperbarui {formatLegalDate(date)}
        </Badge>
    );
}
