import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import LeaveRequestDetailDialog, {
    leaveStatusBadgeClass,
} from '@/components/view/dashboard/duty-schedule/leave-request-detail';
import { useDutyRealtimeSubscriber } from '@/hooks/use-duty-realtime';
import { formatDate } from '@/lib/duty-date';
import { type LeaveHistoryMeta, type LeaveHistoryPage, type LeaveRequestItem } from '@/types/duty-schedule';
import { Loader2, Paperclip, RefreshCw } from 'lucide-react';
import { useCallback, useEffect, useRef, useState } from 'react';
import { toast } from 'sonner';

interface LeaveHistoryPanelProps {
    initial: LeaveHistoryPage;
    endpoint: string;
    leaveTypes: Record<string, string>;
    leaveStatuses: Record<string, string>;
}

const ALL = 'all';

function formatDateTime(value: string | null | undefined): string | null {
    if (!value) {
        return null;
    }

    const date = new Date(value);

    return Number.isNaN(date.getTime())
        ? null
        : date.toLocaleString('id-ID', { day: '2-digit', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' });
}

export default function LeaveHistoryPanel({ initial, endpoint, leaveTypes, leaveStatuses }: LeaveHistoryPanelProps) {
    const [items, setItems] = useState<LeaveRequestItem[]>(initial.data);
    const [meta, setMeta] = useState<LeaveHistoryMeta>(initial.meta);
    const [status, setStatus] = useState<string>(ALL);
    const [type, setType] = useState<string>(ALL);
    const [loading, setLoading] = useState(false);
    const [loadingMore, setLoadingMore] = useState(false);
    const [error, setError] = useState(false);
    const [detail, setDetail] = useState<LeaveRequestItem | null>(null);

    const requestId = useRef(0);
    const skipFilterReload = useRef(false);

    // Setelah pengajuan baru atau pembatalan lewat Inertia, props awal berubah:
    // tampilkan lagi halaman pertama agar entri terbaru langsung terlihat.
    useEffect(() => {
        skipFilterReload.current = true;
        setItems(initial.data);
        setMeta(initial.meta);
        setStatus(ALL);
        setType(ALL);
    }, [initial]);

    const load = useCallback(
        async (page: number, mode: 'replace' | 'append') => {
            const current = ++requestId.current;
            const params = new URLSearchParams();

            if (status !== ALL) {
                params.set('status', status);
            }
            if (type !== ALL) {
                params.set('type', type);
            }
            params.set('page', String(page));

            if (mode === 'append') {
                setLoadingMore(true);
            } else {
                setLoading(true);
            }

            setError(false);

            try {
                const response = await fetch(`${endpoint}?${params.toString()}`, {
                    headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                    credentials: 'same-origin',
                });

                if (!response.ok) {
                    throw new Error('request failed');
                }

                const payload = (await response.json()) as LeaveHistoryPage;

                if (current !== requestId.current) {
                    return;
                }

                setItems((previous) => (mode === 'append' ? [...previous, ...payload.data] : payload.data));
                setMeta(payload.meta);
            } catch {
                if (current === requestId.current) {
                    setError(true);
                    toast.error('Gagal memuat riwayat pengajuan.');
                }
            } finally {
                if (current === requestId.current) {
                    setLoading(false);
                    setLoadingMore(false);
                }
            }
        },
        [endpoint, status, type],
    );

    useEffect(() => {
        if (skipFilterReload.current) {
            skipFilterReload.current = false;

            return;
        }

        void load(1, 'replace');
    }, [load]);

    useDutyRealtimeSubscriber(
        useCallback(() => {
            void load(1, 'replace');
        }, [load]),
    );

    const hasMore = meta.current_page < meta.last_page;

    return (
        <Card id="riwayat-pengajuan" className="scroll-mt-20">
            <CardHeader className="pb-3">
                <div className="flex flex-wrap items-start justify-between gap-2">
                    <div>
                        <CardTitle className="text-base">Riwayat Pengajuan</CardTitle>
                        <p className="text-muted-foreground mt-1 text-sm">
                            Semua cuti, sakit, izin, dan dinas luar Anda. Pengajuan berstatus menunggu dapat dibatalkan.
                        </p>
                    </div>
                    <Button variant="ghost" size="sm" onClick={() => void load(1, 'replace')} disabled={loading}>
                        <RefreshCw className={loading ? 'mr-1 size-4 animate-spin' : 'mr-1 size-4'} /> Muat ulang
                    </Button>
                </div>
            </CardHeader>

            <CardContent className="space-y-3">
                <div className="flex flex-wrap items-center gap-2">
                    <Select
                        value={status}
                        onValueChange={(value) => {
                            setStatus(value);
                        }}
                    >
                        <SelectTrigger className="w-full sm:w-44" aria-label="Filter status">
                            <SelectValue placeholder="Status" />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value={ALL}>Semua status</SelectItem>
                            {Object.entries(leaveStatuses).map(([value, label]) => (
                                <SelectItem key={value} value={value}>
                                    {label}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>

                    <Select
                        value={type}
                        onValueChange={(value) => {
                            setType(value);
                        }}
                    >
                        <SelectTrigger className="w-full sm:w-44" aria-label="Filter jenis">
                            <SelectValue placeholder="Jenis" />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value={ALL}>Semua jenis</SelectItem>
                            {Object.entries(leaveTypes).map(([value, label]) => (
                                <SelectItem key={value} value={value}>
                                    {label}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>

                    {status !== ALL || type !== ALL ? (
                        <Button
                            variant="ghost"
                            size="sm"
                            onClick={() => {
                                setStatus(ALL);
                                setType(ALL);
                            }}
                        >
                            Reset filter
                        </Button>
                    ) : null}
                </div>

                {error ? (
                    <div className="border-destructive/40 bg-destructive/5 rounded-lg border p-3 text-sm">
                        <p className="text-destructive">Riwayat pengajuan gagal dimuat.</p>
                        <Button variant="outline" size="sm" className="mt-2" onClick={() => void load(1, 'replace')}>
                            Coba lagi
                        </Button>
                    </div>
                ) : null}

                {loading && items.length === 0 ? (
                    <div className="text-muted-foreground flex items-center gap-2 py-6 text-sm">
                        <Loader2 className="size-4 animate-spin" /> Memuat riwayat…
                    </div>
                ) : null}

                {!loading && !error && items.length === 0 ? (
                    <p className="text-muted-foreground py-6 text-sm">
                        Belum ada pengajuan. Gunakan tombol Ajukan Cuti atau klik kanan pada tanggal di kalender.
                    </p>
                ) : null}

                <div className="space-y-2">
                    {items.map((leave) => {
                        const submittedAt = formatDateTime(leave.created_at);
                        const reviewedAt = formatDateTime(leave.reviewed_at);

                        return (
                            <div
                                key={leave.id}
                                role="button"
                                tabIndex={0}
                                onClick={() => setDetail(leave)}
                                onKeyDown={(event) => {
                                    if (event.key === 'Enter' || event.key === ' ') {
                                        event.preventDefault();
                                        setDetail(leave);
                                    }
                                }}
                                className="hover:bg-accent/40 focus-visible:ring-ring cursor-pointer space-y-2 rounded-lg border p-3 transition-colors focus-visible:ring-2 focus-visible:outline-none"
                            >
                                <div className="flex flex-wrap items-center gap-2">
                                    <Badge variant="secondary">{leave.type_label}</Badge>
                                    <Badge className={leaveStatusBadgeClass(leave.status)}>{leave.status_label}</Badge>
                                    <span className="text-muted-foreground text-xs">
                                        {formatDate(leave.start_date)} – {formatDate(leave.end_date)} ({leave.work_days ?? leave.days} hari kerja)
                                    </span>
                                </div>

                                <p className="line-clamp-2 text-sm">{leave.reason}</p>

                                {leave.review_note ? (
                                    <p className="text-muted-foreground text-xs">Catatan admin: {leave.review_note}</p>
                                ) : null}

                                <div className="text-muted-foreground flex flex-wrap items-center gap-3 text-xs">
                                    {submittedAt ? <span>Diajukan {submittedAt}</span> : null}
                                    {reviewedAt ? (
                                        <span>
                                            Diputuskan {reviewedAt}
                                            {leave.reviewer_name ? ` oleh ${leave.reviewer_name}` : ''}
                                        </span>
                                    ) : null}
                                    {leave.attachment_url ? (
                                        <a
                                            href={leave.attachment_url}
                                            onClick={(event) => event.stopPropagation()}
                                            className="text-primary flex items-center gap-1 underline-offset-2 hover:underline"
                                        >
                                            <Paperclip className="size-3" /> Lampiran
                                        </a>
                                    ) : null}
                                </div>

                                {leave.status === 'pending' ? (
                                    <Button
                                        size="sm"
                                        variant="outline"
                                        onClick={(event) => {
                                            event.stopPropagation();
                                            setDetail(leave);
                                        }}
                                    >
                                        Batalkan
                                    </Button>
                                ) : null}
                            </div>
                        );
                    })}
                </div>

                {hasMore ? (
                    <div className="flex flex-col items-center gap-2 pt-1">
                        <Button variant="outline" onClick={() => void load(meta.current_page + 1, 'append')} disabled={loadingMore || loading}>
                            {loadingMore ? <Loader2 className="mr-1 size-4 animate-spin" /> : null}
                            {loadingMore ? 'Memuat…' : 'Muat lebih banyak'}
                        </Button>
                        <p className="text-muted-foreground text-xs">
                            Menampilkan {items.length} dari {meta.total} pengajuan
                        </p>
                    </div>
                ) : items.length > 0 ? (
                    <p className="text-muted-foreground text-center text-xs">Semua {meta.total} pengajuan sudah ditampilkan.</p>
                ) : null}
            </CardContent>

            <LeaveRequestDetailDialog
                leave={detail}
                open={detail !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setDetail(null);
                    }
                }}
                onCancelled={() => {
                    void load(1, 'replace');
                }}
            />
        </Card>
    );
}
