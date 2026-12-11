import {
    CLASSIFICATION_SEGMENTS,
    formatPercent,
} from '@/components/organisms/settings/classification-distribution-bar';
import {
    formatDateOnly,
    formatDateTime,
    PlatformIcon,
    platformLabel,
    SKIP_REASON_LABELS,
    STATUS_BADGE_CLASSES,
    STATUS_LABELS,
} from '@/components/organisms/settings/social-import-helpers';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Skeleton } from '@/components/ui/skeleton';
import { type PaginatedSocialImportHistory, type SocialImportHistoryItem, type SocialImportState } from '@/types/settings';
import { AlertCircle, CheckCircle2, ChevronLeft, ChevronRight, Clock, LoaderCircle, RefreshCw, XCircle } from 'lucide-react';
import { useCallback, useEffect, useState } from 'react';

interface SocialImportHistoryModalProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    refreshSignal?: number;
}

const numberFormatter = new Intl.NumberFormat('id-ID');

function StatusIcon({ status }: { status: SocialImportState }) {
    switch (status) {
        case 'running':
            return <LoaderCircle className="mr-1 size-3 animate-spin" />;
        case 'queued':
            return <Clock className="mr-1 size-3" />;
        case 'success':
            return <CheckCircle2 className="mr-1 size-3" />;
        case 'failed':
            return <AlertCircle className="mr-1 size-3" />;
        case 'cancelled':
            return <XCircle className="mr-1 size-3" />;
        default:
            return null;
    }
}

function HistoryRowsSkeleton() {
    return (
        <div className="divide-y rounded-lg border" aria-busy="true">
            <span className="sr-only">Memuat riwayat impor...</span>
            {[0, 1, 2, 3, 4, 5].map((idx) => (
                <div key={idx} className="space-y-2 p-3">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <div className="flex flex-wrap items-center gap-2">
                            <Skeleton className="size-4 rounded" />
                            <Skeleton className="h-4 w-20" />
                            <Skeleton className="h-5 w-16 rounded-md" />
                            <Skeleton className="h-4 w-28" />
                            <Skeleton className="h-4 w-16" />
                        </div>
                        <Skeleton className="h-4 w-36" />
                    </div>
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <Skeleton className="h-3.5 w-48" />
                        <Skeleton className="h-2 w-44 rounded-full" />
                    </div>
                </div>
            ))}
        </div>
    );
}

function DistributionInline({ item }: { item: SocialImportHistoryItem }) {
    const summary = item.classification_summary;

    if (item.status === 'running' || item.status === 'queued') {
        return (
            <span className="text-muted-foreground text-xs">
                {item.fetched > 0
                    ? `Sementara: ${numberFormatter.format(item.fetched)} diambil, ${numberFormatter.format(item.created)} baru`
                    : 'Sedang memproses komentar…'}
            </span>
        );
    }

    if (item.fetched === 0) {
        return (
            <span className="text-muted-foreground text-xs">
                {item.platform === 'instagram_dm' ? 'Tidak ada DM baru' : 'Tidak ada komentar baru'}
            </span>
        );
    }

    if (!summary || !summary.has_data) {
        return <span className="text-muted-foreground text-xs">-</span>;
    }

    const barSegments = CLASSIFICATION_SEGMENTS.filter(
        (seg) => (seg.key !== 'thread_replies' || summary.counts.thread_replies > 0) && (summary.percentages_of_fetched[seg.key] ?? 0) > 0,
    );

    const textParts = CLASSIFICATION_SEGMENTS.filter((seg) => seg.key !== 'skipped' && (seg.key !== 'thread_replies' || summary.counts.thread_replies > 0));

    return (
        <div className="space-y-1">
            <div className="bg-muted flex h-1.5 w-full max-w-sm gap-px overflow-hidden rounded-full" role="img" aria-label="Sebaran hasil klasifikasi">
                {barSegments.map((seg) => (
                    <div
                        key={seg.key}
                        className={seg.barClass}
                        style={{ width: `${summary.percentages_of_fetched[seg.key] ?? 0}%` }}
                        title={`${seg.label}: ${numberFormatter.format(summary.counts[seg.key])} (${formatPercent(summary.percentages_of_fetched[seg.key])})`}
                    />
                ))}
            </div>
            <div className="text-muted-foreground flex flex-wrap items-center gap-x-3 gap-y-0.5 text-[11px] tabular-nums">
                {textParts.map((seg) => (
                    <span key={seg.key}>
                        {seg.label}: <strong className="text-foreground font-medium">{numberFormatter.format(summary.counts[seg.key])}</strong> (
                        {formatPercent(summary.percentages_of_fetched[seg.key])})
                    </span>
                ))}
            </div>
        </div>
    );
}

export function SocialImportHistoryModal({ open, onOpenChange, refreshSignal = 0 }: SocialImportHistoryModalProps) {
    const [platform, setPlatform] = useState<string>('all');
    const [source, setSource] = useState<string>('all');
    const [status, setStatus] = useState<string>('all');
    const [page, setPage] = useState<number>(1);
    const [loading, setLoading] = useState<boolean>(false);
    const [error, setError] = useState<string | null>(null);
    const [history, setHistory] = useState<PaginatedSocialImportHistory | null>(null);

    const fetchHistory = useCallback(async (targetPage: number, nextPlatform: string, nextSource: string, nextStatus: string) => {
        setLoading(true);
        setError(null);
        try {
            const url = route('settings.comment-classifier.import-history', {
                page: targetPage,
                platform: nextPlatform,
                source: nextSource,
                status: nextStatus,
                per_page: 10,
            });
            const response = await fetch(url, {
                headers: { Accept: 'application/json' },
            });
            if (!response.ok) {
                throw new Error(`Gagal memuat riwayat impor (${response.status}).`);
            }
            const data = (await response.json()) as { history?: PaginatedSocialImportHistory };
            if (data.history) {
                setHistory(data.history);
            }
        } catch (err) {
            setError(err instanceof Error ? err.message : 'Gagal memuat riwayat impor.');
        } finally {
            setLoading(false);
        }
    }, []);

    useEffect(() => {
        if (!open) {
            return;
        }
        void fetchHistory(page, platform, source, status);
    }, [open, page, platform, source, status, refreshSignal, fetchHistory]);

    const items = history?.data ?? [];
    const hasFilter = platform !== 'all' || source !== 'all' || status !== 'all';

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="flex max-h-[85vh] w-[calc(100vw-2rem)] max-w-4xl flex-col gap-0 overflow-hidden p-0">
                <DialogHeader className="border-b px-6 py-4">
                    <DialogTitle>Riwayat Impor</DialogTitle>
                    <DialogDescription>
                        Daftar proses impor komentar manual dan otomatis (jadwal), termasuk sebaran hasil klasifikasi dan alasan dilewati.
                    </DialogDescription>
                    <div className="flex flex-wrap items-center gap-2 pt-2">
                        <Select
                            value={platform}
                            onValueChange={(value) => {
                                setPlatform(value);
                                setPage(1);
                            }}
                        >
                            <SelectTrigger aria-label="Filter platform riwayat" className="bg-background h-8 w-36 text-xs">
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value="all" className="text-xs">
                                    Semua platform
                                </SelectItem>
                                <SelectItem value="youtube" className="text-xs">
                                    YouTube
                                </SelectItem>
                                <SelectItem value="facebook" className="text-xs">
                                    Facebook
                                </SelectItem>
                                <SelectItem value="instagram" className="text-xs">
                                    Instagram
                                </SelectItem>
                                <SelectItem value="instagram_dm" className="text-xs">
                                    Instagram DM
                                </SelectItem>
                            </SelectContent>
                        </Select>

                        <Select
                            value={source}
                            onValueChange={(value) => {
                                setSource(value);
                                setPage(1);
                            }}
                        >
                            <SelectTrigger aria-label="Filter sumber riwayat" className="bg-background h-8 w-36 text-xs">
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value="all" className="text-xs">
                                    Semua sumber
                                </SelectItem>
                                <SelectItem value="manual" className="text-xs">
                                    Manual
                                </SelectItem>
                                <SelectItem value="schedule" className="text-xs">
                                    Otomatis (jadwal)
                                </SelectItem>
                            </SelectContent>
                        </Select>

                        <Select
                            value={status}
                            onValueChange={(value) => {
                                setStatus(value);
                                setPage(1);
                            }}
                        >
                            <SelectTrigger aria-label="Filter status riwayat" className="bg-background h-8 w-32 text-xs">
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value="all" className="text-xs">
                                    Semua status
                                </SelectItem>
                                <SelectItem value="success" className="text-xs">
                                    Selesai
                                </SelectItem>
                                <SelectItem value="running" className="text-xs">
                                    Berjalan
                                </SelectItem>
                                <SelectItem value="failed" className="text-xs">
                                    Gagal
                                </SelectItem>
                            </SelectContent>
                        </Select>
                    </div>
                </DialogHeader>

                <div className="flex-1 overflow-y-auto px-6 py-4">
                    {loading ? (
                        <HistoryRowsSkeleton />
                    ) : error ? (
                        <div className="flex flex-col items-center justify-center gap-3 rounded-lg border px-4 py-8 text-center">
                            <p className="text-destructive text-sm">{error}</p>
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                className="gap-1.5"
                                onClick={() => void fetchHistory(page, platform, source, status)}
                            >
                                <RefreshCw className="size-3.5" />
                                Coba lagi
                            </Button>
                        </div>
                    ) : items.length === 0 ? (
                        <div className="text-muted-foreground rounded-lg border px-4 py-8 text-center text-sm">
                            {hasFilter ? 'Tidak ada hasil untuk filter ini.' : 'Belum ada riwayat impor.'}
                        </div>
                    ) : (
                        <div className="divide-y rounded-lg border">
                            {items.map((item) => {
                                const isSchedule = item.trigger_source === 'schedule';
                                const skipReasons = Object.entries(item.skipped_reasons ?? {})
                                    .filter(([, count]) => count > 0)
                                    .map(([reason, count]) => `${numberFormatter.format(count)} ${SKIP_REASON_LABELS[reason] ?? reason}`);

                                return (
                                    <div key={item.id} className="space-y-2 p-3 text-xs">
                                        <div className="flex flex-col gap-1.5 sm:flex-row sm:items-center sm:justify-between">
                                            <div className="flex flex-wrap items-center gap-2">
                                                <span className="inline-flex items-center gap-1.5 font-medium">
                                                    <PlatformIcon platform={item.platform} className="size-4 shrink-0" />
                                                    {platformLabel(item.platform)}
                                                </span>
                                                <Badge variant="outline" className={STATUS_BADGE_CLASSES[item.status]}>
                                                    <StatusIcon status={item.status} />
                                                    {STATUS_LABELS[item.status]}
                                                </Badge>
                                                <span className="text-muted-foreground">
                                                    {isSchedule ? 'Otomatis (jadwal)' : `Manual · ${item.triggered_by_name}`}
                                                </span>
                                                <span className="text-muted-foreground">
                                                    ·{' '}
                                                    {item.is_backfill && item.since && item.until
                                                        ? `${formatDateOnly(item.since)} – ${formatDateOnly(item.until)}`
                                                        : 'Terbaru'}
                                                </span>
                                            </div>
                                            <span className="text-muted-foreground shrink-0 tabular-nums">{formatDateTime(item.started_at)}</span>
                                        </div>

                                        <div className="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
                                            <div className="text-muted-foreground flex flex-wrap items-center gap-x-3 gap-y-1 tabular-nums">
                                                <span>
                                                    Diambil: <strong className="text-foreground font-medium">{numberFormatter.format(item.fetched)}</strong>
                                                </span>
                                                <span>
                                                    Baru: <strong className="text-foreground font-medium">{numberFormatter.format(item.created)}</strong>
                                                </span>
                                                <span>
                                                    Dilewati:{' '}
                                                    <strong className="text-foreground font-medium">{numberFormatter.format(item.skipped)}</strong>
                                                </span>
                                            </div>
                                            <div className="sm:text-right">
                                                <DistributionInline item={item} />
                                            </div>
                                        </div>

                                        {skipReasons.length > 0 && (
                                            <p className="text-muted-foreground text-[11px]">Dilewati: {skipReasons.join(', ')}</p>
                                        )}

                                        {item.status === 'failed' && item.error_message && (
                                            <p className="text-destructive line-clamp-2 text-[11px]">{item.error_message}</p>
                                        )}
                                    </div>
                                );
                            })}
                        </div>
                    )}
                </div>

                <DialogFooter className="flex-row items-center justify-between border-t px-6 py-3 sm:justify-between">
                    <span className="text-muted-foreground text-xs tabular-nums">
                        {history && history.total > 0
                            ? `Menampilkan ${history.from ?? 0}–${history.to ?? 0} dari ${numberFormatter.format(history.total)} proses`
                            : '0 proses'}
                    </span>
                    <div className="flex items-center gap-2">
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            disabled={loading || !history || history.current_page <= 1}
                            onClick={() => setPage((p) => Math.max(1, p - 1))}
                            className="h-8 gap-1 px-2.5 text-xs"
                        >
                            <ChevronLeft className="size-3.5" />
                            Sebelumnya
                        </Button>
                        <span className="text-muted-foreground text-xs tabular-nums">
                            {history ? `${history.current_page} / ${history.last_page}` : '1 / 1'}
                        </span>
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            disabled={loading || !history || history.current_page >= history.last_page}
                            onClick={() => setPage((p) => p + 1)}
                            className="h-8 gap-1 px-2.5 text-xs"
                        >
                            Berikutnya
                            <ChevronRight className="size-3.5" />
                        </Button>
                    </div>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
