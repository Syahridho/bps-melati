import { Skeleton } from '@/components/ui/skeleton';
import { Tooltip, TooltipContent, TooltipProvider, TooltipTrigger } from '@/components/ui/tooltip';
import { type ClassificationDistributionSummary } from '@/types/settings';
import { Info } from 'lucide-react';

interface ClassificationDistributionBarProps {
    summary?: ClassificationDistributionSummary | null;
    compact?: boolean;
    showClassifiedShare?: boolean;
    emptyText?: string;
}

const numberFormatter = new Intl.NumberFormat('id-ID');
const percentFormatter = new Intl.NumberFormat('id-ID', {
    minimumFractionDigits: 1,
    maximumFractionDigits: 1,
});

export function formatPercent(value: number | null | undefined): string {
    if (value === null || value === undefined || Number.isNaN(value)) {
        return '-';
    }

    return `${percentFormatter.format(value)}%`;
}

interface SegmentConfig {
    key: keyof ClassificationDistributionSummary['counts'];
    label: string;
    barClass: string;
    tabParam?: string;
}

// Satu warna aksen (primary) dengan gradasi opasitas untuk membedakan segmen bar.
export const CLASSIFICATION_SEGMENTS: SegmentConfig[] = [
    {
        key: 'pengaduan',
        label: 'Pengaduan',
        barClass: 'bg-primary',
        tabParam: 'pengaduan',
    },
    {
        key: 'aspirasi',
        label: 'Aspirasi',
        barClass: 'bg-primary/70',
        tabParam: 'aspirasi',
    },
    {
        key: 'permintaan_informasi',
        label: 'Permintaan Info',
        barClass: 'bg-primary/45',
        tabParam: 'permintaan',
    },
    {
        key: 'thread_replies',
        label: 'Balasan Thread IG',
        barClass: 'bg-primary/25',
    },
    {
        key: 'skipped',
        label: 'Dilewati',
        barClass: 'bg-muted-foreground/25',
    },
];

export function ClassificationDistributionSkeleton({ compact = false }: { compact?: boolean }) {
    return (
        <div className="space-y-1.5" aria-busy="true">
            <span className="sr-only">Memuat sebaran klasifikasi...</span>
            <Skeleton className="h-2 w-full rounded-full" />
            <div className="flex flex-wrap items-center gap-1.5">
                <Skeleton className="h-5 w-24 rounded-md" />
                <Skeleton className="h-5 w-20 rounded-md" />
                <Skeleton className="h-5 w-28 rounded-md" />
                {!compact && <Skeleton className="h-5 w-20 rounded-md" />}
            </div>
        </div>
    );
}

export function SummaryPanelSkeleton() {
    return (
        <div className="space-y-3" aria-busy="true">
            <span className="sr-only">Memuat ringkasan sebaran klasifikasi...</span>
            <div className="grid grid-cols-2 gap-2 sm:grid-cols-4">
                {[0, 1, 2, 3].map((idx) => (
                    <div key={idx} className="bg-background space-y-1.5 rounded-md border px-3 py-2">
                        <Skeleton className="h-3 w-20" />
                        <Skeleton className="h-5 w-14" />
                    </div>
                ))}
            </div>
            <ClassificationDistributionSkeleton />
        </div>
    );
}

export function ClassificationDistributionBar({
    summary,
    compact = false,
    showClassifiedShare = false,
    emptyText = '-',
}: ClassificationDistributionBarProps) {
    if (!summary || !summary.has_data || summary.fetched <= 0) {
        return <span className="text-muted-foreground text-xs">{emptyText}</span>;
    }

    const visibleSegments = CLASSIFICATION_SEGMENTS.filter((seg) => {
        if (seg.key === 'thread_replies') {
            return summary.counts.thread_replies > 0;
        }

        return true;
    });

    const activeBarSegments = visibleSegments.filter((seg) => (summary.percentages_of_fetched[seg.key] ?? 0) > 0);

    return (
        <div className="space-y-1.5">
            {/* Bar bertumpuk satu aksen dengan pemisah tipis antar segmen */}
            <div className="bg-muted flex h-2 w-full gap-px overflow-hidden rounded-full" role="img" aria-label="Sebaran hasil klasifikasi">
                {activeBarSegments.map((seg) => {
                    const pct = summary.percentages_of_fetched[seg.key] ?? 0;

                    return (
                        <div
                            key={seg.key}
                            className={seg.barClass}
                            style={{ width: `${pct}%` }}
                            title={`${seg.label}: ${numberFormatter.format(summary.counts[seg.key])} (${formatPercent(pct)})`}
                        />
                    );
                })}
            </div>

            <div className="flex flex-wrap items-center gap-1.5">
                {visibleSegments.map((seg) => {
                    const count = summary.counts[seg.key];
                    const pct = summary.percentages_of_fetched[seg.key];
                    if (compact && count === 0 && seg.key === 'thread_replies') {
                        return null;
                    }

                    return (
                        <span
                            key={seg.key}
                            className="border-border bg-muted/50 text-foreground inline-flex items-center gap-1 rounded-md border px-1.5 py-0.5 text-[11px] font-medium"
                        >
                            <span className="text-muted-foreground">{seg.label}:</span>
                            <span className="tabular-nums">{numberFormatter.format(count)}</span>
                            <span className="text-muted-foreground tabular-nums">({formatPercent(pct)})</span>
                        </span>
                    );
                })}

                {!compact && (
                    <TooltipProvider>
                        <Tooltip>
                            <TooltipTrigger asChild>
                                <span className="text-muted-foreground inline-flex cursor-help items-center gap-1 text-[11px]">
                                    <Info className="size-3" />
                                    <span className="sr-only">Penjelasan persentase</span>
                                </span>
                            </TooltipTrigger>
                            <TooltipContent className="max-w-xs text-xs">
                                Persentase menunjukkan sebaran hasil klasifikasi dari komentar yang diambil, bukan tingkat akurasi.
                            </TooltipContent>
                        </Tooltip>
                    </TooltipProvider>
                )}
            </div>

            {showClassifiedShare && summary.classified_total > 0 && (
                <p className="text-muted-foreground text-[11px]">
                    Dari {numberFormatter.format(summary.classified_total)} laporan baru terklasifikasi:{' '}
                    <span>Pengaduan {formatPercent(summary.percentages_of_classified.pengaduan)}</span>
                    {' · '}
                    <span>Aspirasi {formatPercent(summary.percentages_of_classified.aspirasi)}</span>
                    {' · '}
                    <span>Permintaan Info {formatPercent(summary.percentages_of_classified.permintaan_informasi)}</span>
                </p>
            )}
        </div>
    );
}
