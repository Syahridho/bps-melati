import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { type SocialImportState, type SocialImportStatus, type SocialImportStatusMap, type SocialPlatform } from '@/types/settings';
import { LoaderCircle, Play } from 'lucide-react';
import { useCallback, useEffect, useRef, useState } from 'react';
import { toast } from 'sonner';

interface SocialImportCardProps {
    initialStatuses?: Partial<SocialImportStatusMap> | null;
}

function YoutubeLogo({ className }: { className?: string }) {
    return (
        <svg viewBox="0 0 24 24" className={className} aria-hidden="true">
            <rect x="1.5" y="4.5" width="21" height="15" rx="4.5" fill="#FF0000" />
            <path d="M10 8.9v6.2l5.3-3.1z" fill="#fff" />
        </svg>
    );
}

function FacebookLogo({ className }: { className?: string }) {
    return (
        <svg viewBox="0 0 24 24" className={className} aria-hidden="true">
            <circle cx="12" cy="12" r="10.5" fill="#1877F2" />
            <path
                d="M13.4 22.4v-7.9h2.6l.4-3.1h-3V9.5c0-.9.3-1.5 1.5-1.5h1.6V5.2c-.3 0-1.2-.1-2.3-.1-2.3 0-3.9 1.4-3.9 4v2.3H7.7v3.1h2.6v7.9z"
                fill="#fff"
            />
        </svg>
    );
}

function InstagramLogo({ className }: { className?: string }) {
    return (
        <svg viewBox="0 0 24 24" className={className} aria-hidden="true">
            <defs>
                <linearGradient id="ig-gradient" x1="0" y1="1" x2="1" y2="0">
                    <stop offset="0" stopColor="#FEDA75" />
                    <stop offset="0.35" stopColor="#FA7E1E" />
                    <stop offset="0.6" stopColor="#D62976" />
                    <stop offset="0.8" stopColor="#962FBF" />
                    <stop offset="1" stopColor="#4F5BD5" />
                </linearGradient>
            </defs>
            <rect x="1.5" y="1.5" width="21" height="21" rx="6" fill="url(#ig-gradient)" />
            <circle cx="12" cy="12" r="4.3" fill="none" stroke="#fff" strokeWidth="1.8" />
            <circle cx="17.3" cy="6.7" r="1.2" fill="#fff" />
        </svg>
    );
}

const PLATFORMS: {
    key: SocialPlatform;
    label: string;
    icon: typeof YoutubeLogo;
    iconBg: string;
}[] = [
    { key: 'youtube', label: 'YouTube', icon: YoutubeLogo, iconBg: 'bg-red-500/10' },
    { key: 'facebook', label: 'Facebook', icon: FacebookLogo, iconBg: 'bg-blue-500/10' },
    { key: 'instagram', label: 'Instagram', icon: InstagramLogo, iconBg: 'bg-pink-500/10' },
];

const PLATFORM_KEYS = PLATFORMS.map((platform) => platform.key);

const SKIP_REASON_LABELS: Record<string, string> = {
    duplicate: 'duplikat',
    own_account: 'akun sendiri',
    own_reply: 'balasan sendiri',
    too_short: 'terlalu pendek',
    too_few_words: 'kata terlalu sedikit',
    ignored_only: 'hanya kata diabaikan',
    unclassified: 'tidak terklasifikasi',
};

const STATUS_LABELS: Record<SocialImportState, string> = {
    idle: 'Belum pernah',
    running: 'Berjalan',
    success: 'Selesai',
    failed: 'Gagal',
};

const STATUS_BADGE_CLASSES: Record<SocialImportState, string> = {
    idle: 'border-muted-foreground/30 bg-muted text-muted-foreground',
    running: 'border-sky-500/30 bg-sky-500/10 text-sky-700 dark:text-sky-400',
    success: 'border-emerald-500/30 bg-emerald-500/10 text-emerald-700 dark:text-emerald-400',
    failed: 'border-destructive/30 bg-destructive/10 text-destructive',
};

const numberFormatter = new Intl.NumberFormat('id-ID');

function emptyStatus(platform: SocialPlatform): SocialImportStatus {
    return {
        platform,
        status: 'idle',
        started_at: null,
        finished_at: null,
        fetched: 0,
        created: 0,
        skipped: 0,
        skipped_reasons: {},
        error_message: null,
    };
}

function buildStatusMap(source?: Partial<SocialImportStatusMap> | null): SocialImportStatusMap {
    return PLATFORM_KEYS.reduce((acc, platform) => {
        acc[platform] = source?.[platform] ?? emptyStatus(platform);
        return acc;
    }, {} as SocialImportStatusMap);
}

function platformLabel(platform: SocialPlatform): string {
    return PLATFORMS.find((item) => item.key === platform)?.label ?? platform;
}

function formatDateTime(value: string | null): string {
    if (!value) {
        return '-';
    }

    const date = new Date(value);
    if (Number.isNaN(date.getTime())) {
        return '-';
    }

    return date.toLocaleString('id-ID', {
        day: 'numeric',
        month: 'short',
        year: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
        timeZone: 'Asia/Jakarta',
    });
}

function summaryText(status: SocialImportStatus): string | null {
    const parts = [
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

    return `Impor ${label} selesai. ${numberFormatter.format(status.fetched)} komentar diambil, ${numberFormatter.format(status.created)} laporan baru, ${numberFormatter.format(status.skipped)} dilewati.`;
}

export function SocialImportCard({ initialStatuses }: SocialImportCardProps) {
    const [statuses, setStatuses] = useState<SocialImportStatusMap>(() => buildStatusMap(initialStatuses));
    const [pending, setPending] = useState<Partial<Record<SocialPlatform, boolean>>>({});
    const statusesRef = useRef<SocialImportStatusMap>(statuses);

    const isActive = (platform: SocialPlatform): boolean => statuses[platform]?.status === 'running' || pending[platform] === true;
    const anyActive = PLATFORM_KEYS.some(isActive);

    const applyStatuses = useCallback((next: SocialImportStatusMap, notify: boolean) => {
        const previous = statusesRef.current;

        if (notify) {
            for (const platform of PLATFORM_KEYS) {
                const before = previous[platform];
                const after = next[platform];

                if (!after || (after.status !== 'success' && after.status !== 'failed')) {
                    continue;
                }

                const isNewTerminalRun = before?.status === 'running' || before?.started_at !== after.started_at;
                if (!isNewTerminalRun) {
                    continue;
                }

                if (after.status === 'success') {
                    toast.success(successToastMessage(after));
                } else {
                    toast.error(`Impor ${platformLabel(platform)} gagal.`, {
                        description: after.error_message ?? 'Silakan coba lagi.',
                    });
                }
            }
        }

        statusesRef.current = next;
        setStatuses(next);
    }, []);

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

                const data = (await response.json()) as { statuses?: Partial<SocialImportStatusMap> };

                if (!cancelled) {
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
                body: JSON.stringify({ platform }),
            });

            const data = (await response.json().catch(() => ({}))) as {
                message?: string;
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
                toast.error('Permintaan impor tidak valid.');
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

    return (
        <Card>
            <CardHeader className="gap-3 sm:flex-row sm:items-start sm:justify-between sm:space-y-0">
                <div className="space-y-1.5">
                    <CardTitle className="text-lg font-semibold">Ambil Komentar Sekarang</CardTitle>
                    <CardDescription>
                        Ambil komentar terbaru dari media sosial sekarang tanpa menunggu jadwal otomatis (setiap 5 menit). Laporan baru akan muncul di
                        Laporan Masuk setelah impor selesai.
                    </CardDescription>
                </div>
                <Button type="button" onClick={() => void runImport('all')} disabled={anyActive} className="w-full gap-2 sm:w-auto">
                    {anyActive ? <LoaderCircle className="size-4 animate-spin" /> : <Play className="size-4" />}
                    Jalankan Semua
                </Button>
            </CardHeader>
            <CardContent className="space-y-3">
                <div className="divide-y rounded-lg border">
                    {PLATFORMS.map(({ key, label, icon: Icon, iconBg }) => {
                        const status = statuses[key];
                        const running = status.status === 'running';
                        const disabled = running || pending[key] === true;
                        const lastRun = status.finished_at ?? status.started_at;

                        return (
                            <div key={key} className="flex flex-col gap-3 p-3 sm:flex-row sm:items-center sm:gap-4">
                                <div className="flex min-w-0 flex-1 items-start gap-3">
                                    <div className={`${iconBg} flex size-9 shrink-0 items-center justify-center rounded-md`}>
                                        <Icon className="size-5" />
                                    </div>
                                    <div className="min-w-0 flex-1 space-y-1">
                                        <div className="flex flex-wrap items-center gap-2">
                                            <span className="text-sm font-medium">{label}</span>
                                            <Badge variant="outline" className={STATUS_BADGE_CLASSES[status.status]}>
                                                {status.status === 'running' && <LoaderCircle className="mr-1 size-3 animate-spin" />}
                                                {STATUS_LABELS[status.status]}
                                            </Badge>
                                        </div>
                                        <p className="text-muted-foreground text-xs">
                                            {lastRun ? `Terakhir: ${formatDateTime(lastRun)}` : 'Belum pernah dijalankan.'}
                                        </p>
                                        {status.status === 'success' && status.started_at && (
                                            <p className="text-muted-foreground text-xs">{summaryText(status)}</p>
                                        )}
                                        {status.status === 'running' && <p className="text-muted-foreground text-xs">Sedang mengambil komentar…</p>}
                                        {status.status === 'failed' && status.error_message && (
                                            <p className="text-destructive line-clamp-2 text-xs" title={status.error_message}>
                                                {status.error_message}
                                            </p>
                                        )}
                                    </div>
                                </div>
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    onClick={() => void runImport(key)}
                                    disabled={disabled}
                                    className="w-full shrink-0 gap-2 sm:w-auto"
                                >
                                    {disabled && <LoaderCircle className="size-4 animate-spin" />}
                                    Jalankan
                                </Button>
                            </div>
                        );
                    })}
                </div>

                <p className="text-muted-foreground text-sm">
                    Ingin melihat hasilnya?{' '}
                    <a href={route('dashboard.admin.incoming-reports.index')} className="text-primary font-medium underline-offset-4 hover:underline">
                        Lihat Laporan Masuk
                    </a>
                    .
                </p>
            </CardContent>
        </Card>
    );
}
