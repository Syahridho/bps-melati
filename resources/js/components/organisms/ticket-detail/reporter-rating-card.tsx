import { StarRatingDisplay } from '@/components/molecules/star-rating';
import { Badge } from '@/components/ui/badge';
import { formatFullDate } from '@/lib/incoming-reports-utils';

interface ReporterRatingCardProps {
    rating?: number | null;
    ratedAt?: string | null;
    comment?: string | null;
    source?: 'reporter' | 'auto' | null;
    showSource?: boolean;
}

export function ReporterRatingCard({ rating, ratedAt, comment, source, showSource = false }: ReporterRatingCardProps) {
    const text = comment?.trim();
    if (rating == null && !text) return null;

    return (
        <div className="mx-4 mb-4 rounded-md border border-amber-500/30 bg-amber-500/5 p-4 sm:mx-6">
            <div className="mb-2 flex items-center gap-2">
                <h3 className="text-sm font-semibold text-amber-800 dark:text-amber-300">Penilaian Pelapor</h3>
                {showSource && source === 'auto' && (
                    <Badge variant="outline" className="border-amber-500/40 text-[10px] text-amber-700 dark:text-amber-300">
                        Otomatis
                    </Badge>
                )}
            </div>
            {rating != null && <StarRatingDisplay value={rating} />}
            {ratedAt && <p className="text-muted-foreground mt-1 mb-2 text-xs">{formatFullDate(ratedAt)}</p>}
            {text && <p className="text-foreground text-sm whitespace-pre-wrap">{comment}</p>}
        </div>
    );
}
