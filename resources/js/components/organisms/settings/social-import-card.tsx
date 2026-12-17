import {
    CLASSIFICATION_SEGMENTS,
    ClassificationDistributionBar,
    ClassificationDistributionSkeleton,
    formatPercent,
    SummaryPanelSkeleton,
} from '@/components/organisms/settings/classification-distribution-bar';
import {
    formatDateOnly,
    formatDateTime,
    PLATFORM_KEYS,
    PLATFORMS,
    platformLabel,
    SKIP_REASON_LABELS,
    STATUS_BADGE_CLASSES,
    STATUS_LABELS,
} from '@/components/organisms/settings/social-import-helpers';
import { SocialImportHistoryModal } from '@/components/organisms/settings/social-import-history-modal';
import {
    AlertDialog,
    AlertDialogAction,
    AlertDialogCancel,
    AlertDialogContent,
    AlertDialogDescription,
    AlertDialogFooter,
    AlertDialogHeader,
    AlertDialogTitle,
} from '@/components/ui/alert-dialog';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import {
    type SocialBackfillConfig,
    type SocialImportAggregateSummary,
    type SocialImportPreset,
    type SocialImportStatus,
    type SocialImportStatusMap,
    type SocialPlatform,
} from '@/types/settings';
import { BarChart3, CalendarRange, Clock, ExternalLink, History, LoaderCircle, Play, RefreshCw, RotateCcw, Square } from 'lucide-react';
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { toast } from 'sonner';

interface SocialImportCardProps {
    initialStatuses?: Partial<SocialImportStatusMap> | null;
    initialSummary?: SocialImportAggregateSummary | null;
    backfillConfig?: SocialBackfillConfig | null;
}

const PRESET_OPTIONS: { value: SocialImportPreset; label: string; days: number }[] = [
    { value: 'latest', label: 'Terbaru (default, perilaku sekarang)', days: 0 },
    { value: '7d', label: '7 hari terakhir', days: 7 },
    { value: '30d', label: '30 hari terakhir', days: 30 },
    { value: '90d', label: '90 hari terakhir', days: 90 },
    { value: '6m', label: '6 bulan terakhir', days: 183 },
    { value: '1y', label: '1 tahun terakhir', days: 365 },
    { value: 'custom', label: 'Kustom', days: 0 },
];

const numberFormatter = new Intl.NumberFormat('id-ID');

function todayDateInput(): string {
    return new Date().toLocaleDateString('en-CA', { timeZone: 'Asia/Jakarta' });
}

function emptyStatus(platform: SocialPlatform): SocialImportStatus {
    return {
        id: null,
        platform,
        status: 'idle',
        is_backfill: false,
        range_preset: 'latest',
        since: null,
        until: null,
        media_total: 0,
        media_processed: 0,
        started_at: null,
        finished_at: null,
        fetched: 0,
        created: 0,
        skipped: 0,
        skipped_reasons: {},
        error_message: null,
        can_cancel: false,
        can_resume: false,
    };
}

function buildStatusMap(source?: Partial<SocialImportStatusMap> | null): SocialImportStatusMap {
    return PLATFORM_KEYS.reduce((acc, platform) => {
        acc[platform] = source?.[platform] ?? emptyStatus(platform);
        return acc;
    }, {} as SocialImportStatusMap);
}

function isDmPlatform(platform: string): boolean {
    return platform === 'instagram_dm' || platform === 'facebook_dm';
}

function summaryText(status: SocialImportStatus): string {
    const parts = isDmPlatform(status.platform)
        ? [
              `${numberFormatter.format(status.fetched)} diambil`,
              `${numberFormatter.format(status.created)} laporan baru`,
              `${numberFormatter.format(status.appended ?? 0)} ditambahkan ke tiket lama`,
              `${numberFormatter.format(status.reopened ?? 0)} dibuka kembali`,
              `${numberFormatter.format(status.echo ?? 0)} balasan akun resmi`,
              `${numberFormatter.format(status.skipped)} dilewati`,
          ]
        : [
              `${numberFormatter.format(status.fetched)} diambil`,
              `${numberFormatter.format(status.created)} laporan baru`,
              `${numberFormatter.format(status.skipped)} dilewati`,
          ];

    const reasons = Object.entries(status.skipped_reasons ?? {})
        .filter(([, count]) => count > 0)
        .map(([reason, count]) => `${numberFormatter.format(count)} ${SKIP_REASON_LABELS[reason] ?? reason}`);

    const summary = parts.join(', ');

    return reasons.length > 0 ? `${summary} (${reasons.join(', ')})` : summary;
}

function successToastMessage(status: SocialImportStatus): string {
    const label = platformLabel(status.platform);
    const unit = isDmPlatform(status.platform) ? 'pesan' : 'komentar';

    return `Impor ${label} selesai. ${numberFormatter.format(status.fetched)} ${unit} diambil, ${numberFormatter.format(status.created)} laporan baru, ${numberFormatter.format(status.skipped)} dilewati.`;
}

export function SocialImportCard({ initialStatuses, initialSummary, backfillConfig }: SocialImportCardProps) {
    const todayStr = useMemo(() => todayDateInput(), []);
    const maxRangeDays = backfillConfig?.max_range_days ?? 730;
    const defaultMaxComments = backfillConfig?.default_max_comments ?? 5000;
    const maxCommentsLimit = backfillConfig?.max_comments_limit ?? 20000;

    const [statuses, setStatuses] = useState<SocialImportStatusMap>(() => buildStatusMap(initialStatuses));
    const [summary, setSummary] = useState<SocialImportAggregateSummary | null>(() => initialSummary ?? null);
    const [summaryPeriod, setSummaryPeriod] = useState<string>(initialSummary?.period ?? '7d');
    const [summaryPlatform, setSummaryPlatform] = useState<string>(initialSummary?.platform ?? 'all');
    const [summarySource, setSummarySource] = useState<string>(initialSummary?.source ?? 'all');
    const [summaryLoading, setSummaryLoading] = useState<boolean>(false);
    const [summaryError, setSummaryError] = useState<string | null>(null);
    const [historyModalOpen, setHistoryModalOpen] = useState<boolean>(false);
    const [historyRefreshKey, setHistoryRefreshKey] = useState<number>(0);
    const [pending, setPending] = useState<Partial<Record<SocialPlatform, boolean>>>({});
    const [preset, setPreset] = useState<SocialImportPreset>('latest');
    const [customSince, setCustomSince] = useState<string>(todayStr);
    const [customUntil, setCustomUntil] = useState<string>(todayStr);
    const [skipExisting, setSkipExisting] = useState<boolean>(true);
    const [maxComments, setMaxComments] = useState<number>(defaultMaxComments);
    const [confirmTarget, setConfirmTarget] = useState<SocialPlatform | 'all' | null>(null);

    const statusesRef = useRef<SocialImportStatusMap>(statuses);

    const fetchAggregateSummary = useCallback(async (period: string, platform: string, source: string) => {
        setSummaryLoading(true);
        setSummaryError(null);
        try {
            const url = route('settings.comment-classifier.import-summary', { period, platform, source });
            const response = await fetch(url, {
                headers: { Accept: 'application/json' },
            });
            if (!response.ok) {
                throw new Error(`Gagal memuat ringkasan (${response.status}).`);
            }
            const data = (await response.json()) as { summary?: SocialImportAggregateSummary };
            if (data.summary) {
                setSummary(data.summary);
            }
        } catch (err) {
            setSummaryError(err instanceof Error ? err.message : 'Gagal memuat ringkasan.');
        } finally {
            setSummaryLoading(false);
        }
    }, []);

    const anyActive = useMemo(
        () =>
            PLATFORM_KEYS.some((platform) => {
                const state = statuses[platform].status;
                return state === 'running' || state === 'queued' || pending[platform] === true;
            }),
        [statuses, pending],
    );

    const latestRunSummary = useMemo(() => {
        const candidates = PLATFORM_KEYS.map((key) => statuses[key]).filter((item) => item.started_at !== null);
        if (candidates.length === 0) {
            return null;
        }
        candidates.sort((a, b) => Date.parse(b.started_at ?? '') - Date.parse(a.started_at ?? ''));
        const latest = candidates[0];

        return `Terakhir: ${platformLabel(latest.platform)} (${STATUS_LABELS[latest.status]}) · ${formatDateTime(latest.finished_at ?? latest.started_at)}`;
    }, [statuses]);

    const customValidationError = useMemo(() => {
        if (preset !== 'custom') {
            return null;
        }
        if (!customSince || !customUntil) {
            return 'Tanggal mulai dan tanggal akhir wajib diisi.';
        }
        if (customSince > customUntil) {
            return 'Tanggal mulai tidak boleh melebihi tanggal akhir.';
        }
        if (customUntil > todayStr) {
            return 'Tanggal akhir tidak boleh di masa depan.';
        }
        const diffDays = Math.ceil((Date.parse(`${customUntil}T23:59:59Z`) - Date.parse(`${customSince}T00:00:00Z`)) / 86400000);
        if (diffDays > maxRangeDays) {
            return `Maksimal rentang waktu ${maxRangeDays} hari (2 tahun).`;
        }

        return null;
    }, [preset, customSince, customUntil, todayStr, maxRangeDays]);

    const rangeDays = useMemo(() => {
        if (preset === 'latest') {
            return 0;
        }
        if (preset === 'custom') {
            if (!customSince || !customUntil || customSince > customUntil) {
                return 0;
            }

            return Math.max(1, Math.ceil((Date.parse(`${customUntil}T23:59:59Z`) - Date.parse(`${customSince}T00:00:00Z`)) / 86400000));
        }

        return PRESET_OPTIONS.find((item) => item.value === preset)?.days ?? 0;
    }, [preset, customSince, customUntil]);

    const rangeSummaryLabel = useMemo(() => {
        if (preset === 'latest') {
            return null;
        }
        if (preset === 'custom') {
            return `${formatDateOnly(customSince)} sampai ${formatDateOnly(customUntil)}`;
        }
        const now = new Date();
        const start = new Date(now);
        if (preset === '6m') {
            start.setMonth(start.getMonth() - 6);
        } else if (preset === '1y') {
            start.setFullYear(start.getFullYear() - 1);
        } else {
            const days = PRESET_OPTIONS.find((p) => p.value === preset)?.days ?? 7;
            start.setDate(start.getDate() - days);
        }

        return `${formatDateOnly(start.toISOString())} sampai ${formatDateOnly(now.toISOString())}`;
    }, [preset, customSince, customUntil]);

    const applyStatuses = useCallback(
        (next: SocialImportStatusMap, notify = true) => {
            const previous = statusesRef.current;
            let anyJustFinished = false;

            for (const platform of PLATFORM_KEYS) {
                const before = previous[platform];
                const after = next[platform];

                if (!after || (after.status !== 'success' && after.status !== 'failed' && after.status !== 'cancelled')) {
                    continue;
                }

                const wasRunning = before?.status === 'running' || before?.status === 'queued';
                const isNewTerminalRun = wasRunning || before?.started_at !== after.started_at;
                if (!isNewTerminalRun || (!wasRunning && before?.status === after.status)) {
                    continue;
                }

                anyJustFinished = true;

                if (notify) {
                    if (after.status === 'success') {
                        toast.success(successToastMessage(after));
                    } else if (after.status === 'cancelled') {
                        toast.info(`Impor ${platformLabel(platform)} dibatalkan.`);
                    } else {
                        toast.error(`Impor ${platformLabel(platform)} gagal.`, {
                            description: after.error_message ?? 'Silakan coba lagi.',
                        });
                    }
                }
            }

            statusesRef.current = next;
            setStatuses(next);
            if (anyJustFinished) {
                setHistoryRefreshKey((k) => k + 1);
                void fetchAggregateSummary(summaryPeriod, summaryPlatform, summarySource);
            }
        },
        [fetchAggregateSummary, summaryPeriod, summaryPlatform, summarySource],
    );

    useEffect(() => {
        if (!anyActive) {
            return;
        }

        let cancelled = false;

        const poll = async () => {
            try {
                const response = await fetch(route('settings.comment-classifier.import-status'), {
                    headers: { Accept: 'application/json' },
                });

                if (!response.ok) {
                    return;
                }

                const data = (await response.json()) as {
                    statuses?: Partial<SocialImportStatusMap>;
                };

                if (!cancelled && data.statuses) {
                    applyStatuses(buildStatusMap(data.statuses), true);
                }
            } catch {
                // Jaringan lambat/terputus: polling berikutnya akan mencoba lagi.
            }
        };

        void poll();
        const timer = window.setInterval(() => {
            void poll();
        }, 2500);

        return () => {
            cancelled = true;
            window.clearInterval(timer);
        };
    }, [anyActive, applyStatuses]);

    const requestImport = (platform: SocialPlatform | 'all') => {
        if (customValidationError) {
            toast.error(customValidationError);

            return;
        }
        if (rangeDays > 30) {
            setConfirmTarget(platform);

            return;
        }
        void runImport(platform);
    };

    const runImport = async (platform: SocialPlatform | 'all') => {
        const targets = platform === 'all' ? PLATFORM_KEYS : [platform];

        setPending((current) => {
            const next = { ...current };
            targets.forEach((target) => {
                next[target] = true;
            });
            return next;
        });

        try {
            const csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '';

            const response = await fetch(route('settings.comment-classifier.import'), {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': csrf,
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: JSON.stringify({
                    platform,
                    preset,
                    since: preset === 'custom' ? customSince : null,
                    until: preset === 'custom' ? customUntil : null,
                    skip_existing: skipExisting,
                    max_comments: maxComments,
                }),
            });

            const data = (await response.json().catch(() => ({}))) as {
                message?: string;
                errors?: Record<string, string[] | string>;
                statuses?: Partial<SocialImportStatusMap>;
                locked?: SocialPlatform[];
            };

            if (response.status === 409) {
                toast.info(data.message ?? 'Impor sedang berjalan.');
                if (data.statuses) {
                    applyStatuses(buildStatusMap(data.statuses), false);
                }
                return;
            }

            if (response.status === 422) {
                const firstErr = data.errors ? Object.values(data.errors).flat()[0] : null;
                toast.error(typeof firstErr === 'string' ? firstErr : (data.message ?? 'Permintaan impor tidak valid.'));
                return;
            }

            if (response.status === 419) {
                toast.error('Sesi habis, muat ulang halaman lalu coba lagi.');
                return;
            }

            if (!response.ok) {
                toast.error(data.message ?? `Gagal menjalankan impor (${response.status}).`);
                return;
            }

            if (data.statuses) {
                applyStatuses(buildStatusMap(data.statuses), true);
            }

            for (const locked of data.locked ?? []) {
                toast.info(`Impor ${platformLabel(locked)} sedang berjalan.`);
            }
        } catch {
            toast.error('Gagal menghubungi server. Periksa koneksi jaringan Anda dan coba lagi.');
        } finally {
            setPending((current) => {
                const next = { ...current };
                targets.forEach((target) => {
                    delete next[target];
                });
                return next;
            });
        }
    };

    const handleCancelRun = async (runId: number) => {
        try {
            const csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '';
            const res = await fetch(route('settings.comment-classifier.import-cancel', { run: runId }), {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': csrf,
                    'X-Requested-With': 'XMLHttpRequest',
                },
            });
            const data = (await res.json().catch(() => ({}))) as {
                message?: string;
                statuses?: Partial<SocialImportStatusMap>;
            };
            if (!res.ok) {
                toast.error(data.message ?? 'Gagal membatalkan impor.');
                return;
            }
            if (data.statuses) {
                applyStatuses(buildStatusMap(data.statuses), false);
            }
            toast.info(data.message ?? 'Pembatalan impor dicatat.');
        } catch {
            toast.error('Gagal menghubungi server.');
        }
    };

    const handleResumeRun = async (runId: number) => {
        try {
            const csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '';
            const res = await fetch(route('settings.comment-classifier.import-resume', { run: runId }), {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': csrf,
                    'X-Requested-With': 'XMLHttpRequest',
                },
            });
            const data = (await res.json().catch(() => ({}))) as {
                message?: string;
                statuses?: Partial<SocialImportStatusMap>;
            };
            if (!res.ok) {
                toast.error(data.message ?? 'Gagal melanjutkan impor.');
                return;
            }
            if (data.statuses) {
                applyStatuses(buildStatusMap(data.statuses), false);
            }
            toast.success(data.message ?? 'Impor historis dilanjutkan.');
        } catch {
            toast.error('Gagal menghubungi server.');
        }
    };

    return (
        <>
            <Card>
                <CardHeader className="gap-3 sm:flex-row sm:items-start sm:justify-between sm:space-y-0">
                    <div className="space-y-1.5">
                        <CardTitle className="text-lg font-semibold">Ambil Komentar Sekarang</CardTitle>
                        <CardDescription>
                            Ambil komentar terbaru atau komentar historis berdasarkan rentang waktu tertentu. Laporan historis tidak memicu notifikasi
                            massal dan diproses di background.
                        </CardDescription>
                    </div>
                    <Button
                        type="button"
                        onClick={() => requestImport('all')}
                        disabled={anyActive || Boolean(customValidationError)}
                        className="w-full gap-2 sm:w-auto"
                    >
                        {anyActive ? <LoaderCircle className="size-4 animate-spin" /> : <Play className="size-4" />}
                        Jalankan Semua
                    </Button>
                </CardHeader>

                <CardContent className="space-y-4">
                    {/* Kontrol Rentang Waktu & Opsi Backfill */}
                    <div className="bg-muted/30 space-y-3 rounded-lg border p-3.5">
                        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3">
                            <div className="space-y-1.5">
                                <Label htmlFor="social-import-preset" className="flex items-center gap-1.5 text-xs font-medium">
                                    <CalendarRange className="size-3.5" />
                                    Rentang waktu
                                </Label>
                                <Select value={preset} onValueChange={(v) => setPreset(v as SocialImportPreset)}>
                                    <SelectTrigger id="social-import-preset" className="bg-background h-9 text-xs">
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {PRESET_OPTIONS.map((opt) => (
                                            <SelectItem key={opt.value} value={opt.value} className="text-xs">
                                                {opt.label}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            </div>

                            {preset !== 'latest' && (
                                <div className="space-y-1.5">
                                    <Label htmlFor="social-import-max-comments" className="text-xs font-medium">
                                        Batas komentar per proses
                                    </Label>
                                    <Input
                                        id="social-import-max-comments"
                                        type="number"
                                        min={1}
                                        max={maxCommentsLimit}
                                        value={maxComments}
                                        onChange={(e) => setMaxComments(Math.max(1, Math.min(maxCommentsLimit, Number(e.target.value) || 1)))}
                                        className="bg-background h-9 text-xs"
                                    />
                                </div>
                            )}

                            {preset !== 'latest' && (
                                <div className="flex items-end pb-1.5">
                                    <label className="flex cursor-pointer items-center gap-2 text-xs">
                                        <Checkbox checked={skipExisting} onCheckedChange={(c) => setSkipExisting(Boolean(c))} />
                                        <span>Lewati komentar yang sudah pernah diimpor</span>
                                    </label>
                                </div>
                            )}
                        </div>

                        {preset === 'custom' && (
                            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                                <div className="space-y-1.5">
                                    <Label htmlFor="social-import-since" className="text-xs">
                                        Tanggal mulai
                                    </Label>
                                    <Input
                                        id="social-import-since"
                                        type="date"
                                        max={todayStr}
                                        value={customSince}
                                        onChange={(e) => setCustomSince(e.target.value)}
                                        className="bg-background h-9 text-xs"
                                    />
                                </div>
                                <div className="space-y-1.5">
                                    <Label htmlFor="social-import-until" className="text-xs">
                                        Tanggal akhir
                                    </Label>
                                    <Input
                                        id="social-import-until"
                                        type="date"
                                        max={todayStr}
                                        value={customUntil}
                                        onChange={(e) => setCustomUntil(e.target.value)}
                                        className="bg-background h-9 text-xs"
                                    />
                                </div>
                            </div>
                        )}

                        {customValidationError ? (
                            <p role="alert" className="text-destructive text-xs">
                                {customValidationError}
                            </p>
                        ) : rangeSummaryLabel ? (
                            <p className="text-muted-foreground text-xs">
                                Akan mengambil komentar dari <span className="text-foreground font-medium">{rangeSummaryLabel}</span> (maks.{' '}
                                {numberFormatter.format(maxComments)} komentar per platform).
                            </p>
                        ) : null}
                    </div>

                    {/* Daftar Platform */}
                    <div className="divide-y rounded-lg border">
                        {PLATFORMS.map(({ key, label, icon: Icon }) => {
                            const status = statuses[key];
                            const running = status.status === 'running' || status.status === 'queued';
                            const isPending = pending[key] === true;
                            const disabled = running || isPending || Boolean(customValidationError);
                            const lastRun = status.finished_at ?? status.started_at;

                            return (
                                <div key={key} className="flex flex-col gap-3 p-3 sm:flex-row sm:items-center sm:gap-4">
                                    <div className="flex min-w-0 flex-1 items-start gap-3">
                                        <div className="bg-muted flex size-9 shrink-0 items-center justify-center rounded-md">
                                            <Icon className="size-5" />
                                        </div>
                                        <div className="min-w-0 flex-1 space-y-1">
                                            <div className="flex flex-wrap items-center gap-2">
                                                <span className="text-sm font-medium">{label}</span>
                                                <Badge variant="outline" className={STATUS_BADGE_CLASSES[status.status]}>
                                                    {status.status === 'running' && <LoaderCircle className="mr-1 size-3 animate-spin" />}
                                                    {status.status === 'queued' && <Clock className="mr-1 size-3" />}
                                                    {STATUS_LABELS[status.status] ?? status.status}
                                                </Badge>
                                                {status.is_backfill && status.since && status.until ? (
                                                    <span className="text-muted-foreground text-[11px]">
                                                        ({formatDateOnly(status.since)} – {formatDateOnly(status.until)})
                                                    </span>
                                                ) : null}
                                            </div>
                                            <p className="text-muted-foreground text-xs">
                                                {lastRun ? `Terakhir: ${formatDateTime(lastRun)}` : 'Belum pernah dijalankan.'}
                                            </p>
                                            {(running || isPending) && (
                                                <div className="space-y-1.5">
                                                    <p className="text-muted-foreground text-xs">
                                                        {status.is_backfill && (status.media_total ?? 0) > 0
                                                            ? `Media diproses ${numberFormatter.format(status.media_processed ?? 0)} dari ${numberFormatter.format(status.media_total ?? 0)} · ${numberFormatter.format(status.fetched)} komentar diambil (${numberFormatter.format(status.created)} baru)`
                                                            : status.status === 'queued'
                                                              ? 'Menunggu antrean worker…'
                                                              : 'Sedang mengambil komentar…'}
                                                    </p>
                                                    {status.fetched > 0 && status.classification_summary?.has_data ? (
                                                        <ClassificationDistributionBar summary={status.classification_summary} compact />
                                                    ) : (
                                                        <ClassificationDistributionSkeleton compact />
                                                    )}
                                                </div>
                                            )}
                                            {!running && !isPending && (status.status === 'success' || status.status === 'completed' || status.status === 'cancelled') && status.started_at && (
                                                <div className="space-y-1.5">
                                                    <p className="text-muted-foreground text-xs">{summaryText(status)}</p>
                                                    {isDmPlatform(key) && status.fetched > 0 && status.created === 0 ? (
                                                        <p className="text-muted-foreground text-[11px]">
                                                            {(status.appended ?? 0) + (status.reopened ?? 0) > 0
                                                                ? 'Semua DM ditambahkan ke tiket yang sudah ada.'
                                                                : 'Semua DM sudah pernah diambil atau dilewati.'}
                                                        </p>
                                                    ) : null}
                                                    <ClassificationDistributionBar
                                                        summary={status.classification_summary}
                                                        compact
                                                        emptyText={
                                                            status.fetched === 0
                                                                ? key === 'instagram_dm'
                                                                    ? 'Meta mengembalikan 0 percakapan. Periksa izin pesan, token, dan role Instagram Tester (mode Development).'
                                                                    : key === 'facebook_dm'
                                                                      ? 'Tidak ada DM baru.'
                                                                      : 'Tidak ada komentar baru.'
                                                                : 'Sebaran klasifikasi belum tersedia.'
                                                        }
                                                    />
                                                </div>
                                            )}
                                            {status.status === 'failed' && status.error_message && (
                                                <p className="text-destructive line-clamp-2 text-xs" title={status.error_message}>
                                                    {status.error_message}
                                                </p>
                                            )}
                                        </div>
                                    </div>
                                    <div className="flex w-full shrink-0 flex-wrap items-center gap-2 sm:w-auto">
                                        {status.can_cancel && status.id ? (
                                            <Button
                                                type="button"
                                                variant="outline"
                                                size="sm"
                                                onClick={() => void handleCancelRun(status.id as number)}
                                                className="w-full gap-1.5 sm:w-auto"
                                            >
                                                <Square className="size-3.5" />
                                                Batalkan
                                            </Button>
                                        ) : null}
                                        {status.can_resume && status.id ? (
                                            <Button
                                                type="button"
                                                variant="secondary"
                                                size="sm"
                                                onClick={() => void handleResumeRun(status.id as number)}
                                                className="w-full gap-1.5 sm:w-auto"
                                            >
                                                <RotateCcw className="size-3.5" />
                                                Lanjutkan
                                            </Button>
                                        ) : null}
                                        <Button
                                            type="button"
                                            variant="outline"
                                            size="sm"
                                            onClick={() => requestImport(key)}
                                            disabled={disabled}
                                            className="w-full gap-2 sm:w-auto"
                                        >
                                            {(running || isPending) && <LoaderCircle className="size-4 animate-spin" />}
                                            Jalankan
                                        </Button>
                                    </div>
                                </div>
                            );
                        })}
                    </div>

                    {/* Ringkasan Gabungan */}
                    <div className="bg-muted/20 space-y-3 rounded-lg border p-3 sm:p-4">
                        <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                            <div>
                                <p className="flex items-center gap-1.5 text-sm font-medium">
                                    <BarChart3 className="size-4" />
                                    Ringkasan Sebaran Klasifikasi
                                </p>
                                <p className="text-muted-foreground text-xs">
                                    Persentase menunjukkan sebaran hasil klasifikasi dari total komentar yang diambil, bukan tingkat akurasi.
                                </p>
                            </div>
                            <div className="flex flex-wrap items-center gap-2">
                                <Select
                                    value={summaryPeriod}
                                    onValueChange={(value) => {
                                        setSummaryPeriod(value);
                                        void fetchAggregateSummary(value, summaryPlatform, summarySource);
                                    }}
                                >
                                    <SelectTrigger aria-label="Filter periode ringkasan" className="bg-background h-8 w-36 text-xs">
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value="today" className="text-xs">
                                            Hari ini
                                        </SelectItem>
                                        <SelectItem value="7d" className="text-xs">
                                            7 hari terakhir
                                        </SelectItem>
                                        <SelectItem value="30d" className="text-xs">
                                            30 hari terakhir
                                        </SelectItem>
                                        <SelectItem value="all" className="text-xs">
                                            Semua waktu
                                        </SelectItem>
                                    </SelectContent>
                                </Select>

                                <Select
                                    value={summaryPlatform}
                                    onValueChange={(value) => {
                                        setSummaryPlatform(value);
                                        void fetchAggregateSummary(summaryPeriod, value, summarySource);
                                    }}
                                >
                                    <SelectTrigger aria-label="Filter platform ringkasan" className="bg-background h-8 w-32 text-xs">
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value="all" className="text-xs">
                                            Semua platform
                                        </SelectItem>
                                        {PLATFORMS.map((platform) => (
                                            <SelectItem key={platform.key} value={platform.key} className="text-xs">
                                                {platform.label}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>

                                <Select
                                    value={summarySource}
                                    onValueChange={(value) => {
                                        setSummarySource(value);
                                        void fetchAggregateSummary(summaryPeriod, summaryPlatform, value);
                                    }}
                                >
                                    <SelectTrigger aria-label="Filter sumber ringkasan" className="bg-background h-8 w-36 text-xs">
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
                            </div>
                        </div>

                        {summaryLoading ? (
                            <SummaryPanelSkeleton />
                        ) : summaryError ? (
                            <div className="bg-background flex flex-wrap items-center justify-between gap-2 rounded-md border px-3 py-2.5 text-xs">
                                <span className="text-destructive">{summaryError}</span>
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    className="h-7 gap-1.5 text-xs"
                                    onClick={() => void fetchAggregateSummary(summaryPeriod, summaryPlatform, summarySource)}
                                >
                                    <RefreshCw className="size-3" />
                                    Coba lagi
                                </Button>
                            </div>
                        ) : (
                            <>
                                <div className="grid grid-cols-2 gap-2 sm:grid-cols-4">
                                    <div className="bg-background rounded-md border px-3 py-2">
                                        <p className="text-muted-foreground text-[11px]">Proses Impor</p>
                                        <p className="text-sm font-semibold tabular-nums">{numberFormatter.format(summary?.runs_count ?? 0)}</p>
                                    </div>
                                    <div className="bg-background rounded-md border px-3 py-2">
                                        <p className="text-muted-foreground text-[11px]">Komentar Diambil</p>
                                        <p className="text-sm font-semibold tabular-nums">{numberFormatter.format(summary?.fetched ?? 0)}</p>
                                    </div>
                                    <div className="bg-background rounded-md border px-3 py-2">
                                        <p className="text-muted-foreground text-[11px]">Laporan Baru</p>
                                        <p className="text-sm font-semibold tabular-nums">{numberFormatter.format(summary?.created ?? 0)}</p>
                                    </div>
                                    <div className="bg-background rounded-md border px-3 py-2">
                                        <p className="text-muted-foreground text-[11px]">Dilewati</p>
                                        <p className="text-sm font-semibold tabular-nums">
                                            {numberFormatter.format(summary?.skipped ?? 0)}{' '}
                                            {summary?.summary?.has_data ? (
                                                <span className="text-muted-foreground text-xs font-normal">
                                                    ({formatPercent(summary.summary.percentages_of_fetched.skipped)})
                                                </span>
                                            ) : null}
                                        </p>
                                    </div>
                                </div>

                                <ClassificationDistributionBar
                                    summary={summary?.summary}
                                    showClassifiedShare
                                    emptyText="Belum ada komentar yang diambil pada filter ini."
                                />

                                {summary?.summary?.has_data && (
                                    <div className="flex flex-wrap items-center gap-3 pt-0.5 text-xs">
                                        <span className="text-muted-foreground">Buka di Laporan Masuk:</span>
                                        {CLASSIFICATION_SEGMENTS.filter((seg) => seg.tabParam && summary.summary.counts[seg.key] > 0).map((seg) => (
                                            <a
                                                key={seg.key}
                                                href={route('dashboard.admin.incoming-reports.index', { tab: seg.tabParam })}
                                                className="text-primary inline-flex items-center gap-1 font-medium underline-offset-4 hover:underline"
                                            >
                                                {seg.label}
                                                <ExternalLink className="size-3" />
                                            </a>
                                        ))}
                                    </div>
                                )}
                            </>
                        )}
                    </div>

                    {/* Tombol Pembuka Modal Riwayat Impor */}
                    <div className="flex flex-col gap-2 border-t pt-3 sm:flex-row sm:items-center sm:justify-between">
                        <div className="flex flex-wrap items-center gap-3">
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                className="gap-1.5"
                                onClick={() => setHistoryModalOpen(true)}
                            >
                                <History className="size-4" />
                                Lihat Riwayat Impor
                            </Button>
                            {latestRunSummary && <span className="text-muted-foreground text-xs">{latestRunSummary}</span>}
                        </div>

                        <p className="text-muted-foreground text-sm">
                            Ingin melihat hasilnya?{' '}
                            <a href={route('dashboard.admin.incoming-reports.index')} className="text-primary font-medium underline-offset-4 hover:underline">
                                Lihat Laporan Masuk
                            </a>
                            .
                        </p>
                    </div>
                </CardContent>
            </Card>

            <SocialImportHistoryModal
                open={historyModalOpen}
                onOpenChange={setHistoryModalOpen}
                refreshSignal={historyRefreshKey}
            />

            <AlertDialog open={confirmTarget !== null} onOpenChange={(open) => !open && setConfirmTarget(null)}>
                <AlertDialogContent>
                    <AlertDialogHeader>
                        <AlertDialogTitle>Jalankan impor historis?</AlertDialogTitle>
                        <AlertDialogDescription>
                            Akan mengambil komentar dari <span className="text-foreground font-medium">{rangeSummaryLabel}</span> untuk{' '}
                            <span className="text-foreground font-medium">
                                {confirmTarget === 'all' ? 'semua platform (YouTube, Facebook, Instagram)' : platformLabel(confirmTarget ?? 'youtube')}
                            </span>
                            . Proses berjalan di background dan memakan kuota API sesuai jumlah postingan/video.
                        </AlertDialogDescription>
                    </AlertDialogHeader>
                    <AlertDialogFooter>
                        <AlertDialogCancel>Batal</AlertDialogCancel>
                        <AlertDialogAction
                            onClick={() => {
                                const target = confirmTarget;
                                setConfirmTarget(null);
                                if (target) {
                                    void runImport(target);
                                }
                            }}
                        >
                            Ya, jalankan
                        </AlertDialogAction>
                    </AlertDialogFooter>
                </AlertDialogContent>
            </AlertDialog>
        </>
    );
}
