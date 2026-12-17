import { Badge } from '@/components/ui/badge';
import { Clock, Hourglass } from 'lucide-react';

export interface TicketSlaBadgeProps {
    isExpired?: boolean | null;
    hasEverExpired?: boolean | null;
    slaWaitingFor?: 'reporter' | 'operator' | string | null;
    slaWaitingLabel?: string | null;
    slaRemainingLabel?: string | null;
    slaDeadlineAt?: string | null;
    status?: string | null;
    className?: string;
}

export function TicketSlaBadge({
    isExpired,
    hasEverExpired,
    slaWaitingFor,
    slaWaitingLabel,
    slaRemainingLabel,
    slaDeadlineAt,
    status,
    className,
}: TicketSlaBadgeProps) {
    if (isExpired) {
        return (
            <Badge
                variant="outline"
                className={`gap-1 border-rose-500/40 bg-rose-500/10 text-rose-700 dark:text-rose-300 ${className ?? ''}`}
                title="Batas waktu tanggapan operator terlewati. Tiket masih aktif dan tetap bisa dibalas."
            >
                <Hourglass className="size-3 shrink-0" />
                <span>Kedaluwarsa</span>
            </Badge>
        );
    }

    if (status === 'selesai' && hasEverExpired) {
        return (
            <Badge
                variant="outline"
                className={`gap-1 border-rose-500/40 bg-rose-500/10 text-rose-700 dark:text-rose-300 ${className ?? ''}`}
                title="Laporan ini pernah melewati batas waktu tanggapan operator sebelum diselesaikan."
            >
                <Hourglass className="size-3 shrink-0" />
                <span>Pernah Kedaluwarsa</span>
            </Badge>
        );
    }

    if (status !== 'selesai' && slaRemainingLabel) {
        const waitingText =
            slaWaitingLabel ??
            (slaWaitingFor === 'operator' ? 'Menunggu operator' : slaWaitingFor === 'reporter' ? 'Menunggu pelapor' : null);
        const isWaitingOperator = slaWaitingFor === 'operator';
        const colorCls = isWaitingOperator
            ? 'border-orange-500/40 bg-orange-500/10 text-orange-700 dark:text-orange-300'
            : 'border-amber-500/40 bg-amber-500/10 text-amber-700 dark:text-amber-300';

        return (
            <Badge
                variant="outline"
                className={`gap-1 ${colorCls} ${className ?? ''}`}
                title={slaDeadlineAt ? `Batas waktu: ${slaDeadlineAt}` : 'Sisa waktu batas SLA'}
            >
                <Clock className="size-3 shrink-0" />
                <span>{waitingText ? `${waitingText} · Sisa ${slaRemainingLabel}` : `Sisa ${slaRemainingLabel}`}</span>
            </Badge>
        );
    }

    return null;
}
