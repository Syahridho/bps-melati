import { MonthPicker } from '@/components/molecules/month-picker';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { cn } from '@/lib/utils';
import { CalendarCheck2, CalendarOff, LoaderCircle } from 'lucide-react';
import { useCallback, useEffect, useState } from 'react';
import { toast } from 'sonner';

interface OperatorOption {
    id: number;
    name: string;
    avatar_url?: string | null;
}

interface MatrixDay {
    date: string;
    day: number;
    weekday_short: string;
    is_weekend: boolean;
    is_today: boolean;
    is_holiday: boolean;
    holiday_name: string | null;
}

interface MatrixCell {
    schedule: 'on_duty' | 'off_duty';
    schedule_label: string;
    display_status: 'hadir' | 'tidak_hadir' | 'belum' | 'off' | 'no_data';
    attendance_label: string;
    first_activity_at: string | null;
    first_activity_time: string | null;
    is_holiday: boolean;
    holiday_name: string | null;
    off_day_id: number | null;
}

interface MatrixUserRow {
    id: number;
    name: string;
    role: string;
    summary: {
        on_duty: number;
        hadir: number;
        tidak_hadir: number;
        off: number;
        belum: number;
    };
    cells: Record<string, MatrixCell>;
}

interface MatrixPayload {
    month: string;
    month_label: string;
    tracking_started_at: string;
    days: MatrixDay[];
    users: MatrixUserRow[];
}

interface UserDetailRow extends MatrixCell {
    date: string;
    date_label: string;
    is_weekend?: boolean;
    is_today?: boolean;
    can_toggle_duty?: boolean;
}

interface UserDetailPayload {
    user: { id: number; name: string; role: string };
    month: string;
    month_label: string;
    tracking_started_at: string;
    rows: UserDetailRow[];
}

const CELL_STYLE: Record<MatrixCell['display_status'], { short: string; cls: string; label: string }> = {
    hadir: { short: 'H', cls: 'bg-emerald-500/15 text-emerald-700 border-emerald-500/40 dark:text-emerald-300', label: 'Hadir' },
    tidak_hadir: { short: 'TH', cls: 'bg-rose-500/15 text-rose-700 border-rose-500/40 dark:text-rose-300', label: 'Tidak Hadir' },
    belum: { short: 'B', cls: 'bg-amber-500/10 text-amber-700 border-amber-500/30 dark:text-amber-300', label: 'Belum' },
    off: { short: 'OFF', cls: 'bg-muted text-muted-foreground border-border', label: 'Off Duty' },
    no_data: { short: '-', cls: 'bg-transparent text-muted-foreground/60 border-dashed border-border', label: 'Tidak ada data' },
};

const LIBUR_CELL_STYLE = {
    holiday: 'bg-rose-100/80 text-rose-700 border-rose-300 dark:bg-rose-950/60 dark:text-rose-300 dark:border-rose-800',
    weekend: 'bg-slate-200/80 text-blue-900 border-slate-300 dark:bg-slate-800/80 dark:text-blue-200 dark:border-slate-700',
};

function getCsrfToken(): string {
    const meta = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]');
    return meta?.content ?? '';
}

export default function AttendanceMatrixTab({ operators, defaultMonth }: { operators: OperatorOption[]; defaultMonth: string }) {
    const [month, setMonth] = useState(defaultMonth);
    const maxFutureMonth = `${Number(defaultMonth.slice(0, 4)) + 2}-12`;
    const [data, setData] = useState<MatrixPayload | null>(null);
    const [loading, setLoading] = useState(true);

    const [detailOpen, setDetailOpen] = useState(false);
    const [detailLoading, setDetailLoading] = useState(false);
    const [detail, setDetail] = useState<UserDetailPayload | null>(null);

    const [offDialogOpen, setOffDialogOpen] = useState(false);
    const [offUserId, setOffUserId] = useState<string>('');
    const [offDate, setOffDate] = useState<string>('');
    const [offNote, setOffNote] = useState<string>('');
    const [offSubmitting, setOffSubmitting] = useState(false);

    const fetchMatrix = useCallback(async (targetMonth: string) => {
        setLoading(true);
        try {
            const res = await fetch(route('dashboard.admin.duty-schedules.attendance-matrix', { month: targetMonth }), {
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                credentials: 'same-origin',
            });
            if (!res.ok) {
                throw new Error('Gagal memuat matriks kehadiran.');
            }
            const json = (await res.json()) as MatrixPayload;
            setData(json);
        } catch {
            toast.error('Gagal memuat matriks kehadiran bulanan.');
        } finally {
            setLoading(false);
        }
    }, []);

    useEffect(() => {
        void fetchMatrix(month);
    }, [month, fetchMatrix]);

    const openUserDetail = async (userId: number) => {
        setDetailOpen(true);
        setDetailLoading(true);
        setDetail(null);
        try {
            const res = await fetch(route('dashboard.admin.duty-schedules.attendance-user-detail', { user: userId, month }), {
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                credentials: 'same-origin',
            });
            if (!res.ok) {
                throw new Error('Gagal memuat detail kehadiran.');
            }
            const json = (await res.json()) as UserDetailPayload;
            setDetail(json);
        } catch {
            toast.error('Gagal memuat detail kehadiran pengguna.');
        } finally {
            setDetailLoading(false);
        }
    };

    const submitOffDuty = async (userId: number, date: string, note: string | null = null, refreshDetailUserId?: number) => {
        setOffSubmitting(true);
        try {
            const res = await fetch(route('dashboard.admin.duty-schedules.off-days.store'), {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': getCsrfToken(),
                    'X-Requested-With': 'XMLHttpRequest',
                },
                credentials: 'same-origin',
                body: JSON.stringify({ user_id: userId, date, note }),
            });
            const json = (await res.json()) as { message?: string; errors?: Record<string, string[]> };
            if (!res.ok) {
                const firstErr = json.errors ? Object.values(json.errors)[0]?.[0] : null;
                toast.error(firstErr ?? json.message ?? 'Gagal mengatur Off Duty.');
                return;
            }
            toast.success(json.message ?? 'Status Off Duty berhasil disimpan.');
            setOffDialogOpen(false);
            setOffUserId('');
            setOffDate('');
            setOffNote('');
            void fetchMatrix(month);
            if (refreshDetailUserId) {
                void openUserDetail(refreshDetailUserId);
            }
        } catch {
            toast.error('Gagal mengatur Off Duty.');
        } finally {
            setOffSubmitting(false);
        }
    };

    const submitOnDuty = async (userId: number, date: string) => {
        setOffSubmitting(true);
        try {
            const res = await fetch(route('dashboard.admin.duty-schedules.set-on-duty'), {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': getCsrfToken(),
                    'X-Requested-With': 'XMLHttpRequest',
                },
                credentials: 'same-origin',
                body: JSON.stringify({ user_id: userId, date }),
            });
            const json = (await res.json()) as { message?: string; errors?: Record<string, string[]> };
            if (!res.ok) {
                const firstErr = json.errors ? Object.values(json.errors)[0]?.[0] : null;
                toast.error(firstErr ?? json.message ?? 'Gagal mengembalikan ke On Duty.');
                return;
            }
            toast.success(json.message ?? 'Jadwal dikembalikan menjadi On Duty.');
            void fetchMatrix(month);
            void openUserDetail(userId);
        } catch {
            toast.error('Gagal mengembalikan ke On Duty.');
        } finally {
            setOffSubmitting(false);
        }
    };

    return (
        <div className="space-y-4">
            <div className="bg-card flex flex-wrap items-center justify-between gap-3 rounded-lg border p-4">
                <div className="flex flex-wrap items-center gap-3">
                    <div className="flex items-center gap-2">
                        <Label htmlFor="attendance-month" className="text-sm font-medium whitespace-nowrap">
                            Bulan
                        </Label>
                        <MonthPicker
                            id="attendance-month"
                            value={month}
                            maxMonth={maxFutureMonth}
                            onChange={setMonth}
                            className="w-44"
                        />
                    </div>
                    {data && (
                        <span className="text-muted-foreground text-xs">
                            Pencatatan aktif sejak <strong>{data.tracking_started_at}</strong> (WIB)
                        </span>
                    )}
                </div>

                <Button variant="outline" size="sm" onClick={() => setOffDialogOpen(true)}>
                    <CalendarOff className="mr-1.5 size-4" />
                    Set Off Duty
                </Button>
            </div>

            {/* Legenda (H, TH, B, OFF, L, -, Sabtu/Minggu, Tanggal Merah) */}
            <div className="flex flex-wrap items-center gap-2 text-xs">
                <span className="text-muted-foreground font-medium">Legenda:</span>
                {(Object.keys(CELL_STYLE) as Array<keyof typeof CELL_STYLE>).map((key) => (
                    <span key={key} className={cn('inline-flex items-center gap-1 rounded border px-2 py-0.5 font-medium', CELL_STYLE[key].cls)}>
                        <span>{CELL_STYLE[key].short}</span>
                        <span className="font-normal">= {CELL_STYLE[key].label}</span>
                    </span>
                ))}
                <span
                    className={cn(
                        'inline-flex items-center gap-1 rounded border px-2 py-0.5 font-medium',
                        LIBUR_CELL_STYLE.weekend,
                    )}
                >
                    <span>L</span>
                    <span className="font-normal">= Libur</span>
                </span>
                <span className="inline-flex items-center gap-1.5 rounded border border-slate-300 bg-slate-100/90 px-2 py-0.5 font-medium text-blue-900 dark:border-slate-700 dark:bg-slate-800/70 dark:text-blue-300">
                    <span className="size-2.5 rounded-sm bg-slate-300 dark:bg-slate-600" />
                    <span>Sabtu/Minggu</span>
                </span>
                <span className="inline-flex items-center gap-1.5 rounded border border-rose-300 bg-rose-50/90 px-2 py-0.5 font-medium text-rose-700 dark:border-rose-800 dark:bg-rose-950/50 dark:text-rose-300">
                    <span className="size-2.5 rounded-sm bg-rose-400 dark:bg-rose-500" />
                    <span>Tanggal Merah</span>
                </span>
            </div>

            {/* Matriks Bulanan */}
            <div className="bg-card overflow-x-auto rounded-lg border">
                {loading || !data ? (
                    <div className="text-muted-foreground flex items-center justify-center gap-2 py-12 text-sm">
                        <LoaderCircle className="size-4 animate-spin" />
                        <span>Memuat matriks kehadiran...</span>
                    </div>
                ) : data.users.length === 0 ? (
                    <div className="text-muted-foreground py-12 text-center text-sm">Belum ada operator aktif.</div>
                ) : (
                    <Table className="w-max min-w-full border-collapse text-xs">
                        <TableHeader>
                            <TableRow>
                                <TableHead className="bg-card sticky left-0 z-10 min-w-[180px] border-r font-semibold">
                                    Nama User (klik untuk detail)
                                </TableHead>
                                {data.days.map((d) => {
                                    // Tanggal merah menang atas akhir pekan.
                                    const headerBgText = d.is_holiday
                                        ? 'bg-rose-50/90 text-rose-700 dark:bg-rose-950/40 dark:text-rose-300'
                                        : d.is_weekend
                                          ? 'bg-slate-100/90 text-blue-900 dark:bg-slate-800/60 dark:text-blue-300'
                                          : '';

                                    return (
                                        <TableHead
                                            key={d.date}
                                            className={cn(
                                                'min-w-[36px] px-1 py-2 text-center',
                                                headerBgText,
                                                d.is_today && 'ring-primary/70 font-bold ring-2 ring-inset',
                                            )}
                                            title={d.holiday_name ? `${d.date} — ${d.holiday_name}` : d.date}
                                        >
                                            <div>{d.day}</div>
                                            <div className="text-[10px] font-normal">{d.weekday_short}</div>
                                        </TableHead>
                                    );
                                })}
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {data.users.map((user) => (
                                <TableRow key={user.id}>
                                    <TableCell className="bg-card sticky left-0 z-10 border-r font-medium">
                                        <button
                                            type="button"
                                            onClick={() => void openUserDetail(user.id)}
                                            className="text-primary text-left hover:underline"
                                        >
                                            {user.name}
                                        </button>
                                        <div className="text-muted-foreground text-[10px]">
                                            H: {user.summary.hadir} · TH: {user.summary.tidak_hadir} · On Duty: {user.summary.on_duty}
                                        </div>
                                    </TableCell>
                                    {data.days.map((d) => {
                                        const cell = user.cells[d.date];
                                        const isLiburOff = (d.is_holiday || d.is_weekend) && (cell?.display_status ?? 'off') === 'off';
                                        const style = CELL_STYLE[cell?.display_status ?? 'off'];
                                        const badgeCls = isLiburOff
                                            ? d.is_holiday
                                                ? LIBUR_CELL_STYLE.holiday
                                                : LIBUR_CELL_STYLE.weekend
                                            : style.cls;
                                        const badgeShort = isLiburOff ? 'L' : style.short;

                                        // Latar kolom: tanggal merah menang atas akhir pekan; hari ini bergaris tepi.
                                        const colBg = d.is_holiday
                                            ? 'bg-rose-50/70 dark:bg-rose-950/30'
                                            : d.is_weekend
                                              ? 'bg-slate-100/75 dark:bg-slate-800/45'
                                              : '';

                                        const tooltip = [
                                            d.date,
                                            d.holiday_name ? `Tanggal Merah: ${d.holiday_name}` : d.is_weekend ? 'Akhir pekan' : null,
                                            `Jadwal: ${cell?.schedule_label ?? 'Off Duty'}`,
                                            `Kehadiran: ${isLiburOff ? 'Libur' : (cell?.attendance_label ?? 'Off Duty')}`,
                                            cell?.first_activity_time ? `Aktivitas pertama: ${cell.first_activity_time} WIB` : null,
                                        ]
                                            .filter(Boolean)
                                            .join(' | ');
                                        return (
                                            <TableCell
                                                key={d.date}
                                                className={cn(
                                                    'p-1 text-center',
                                                    colBg,
                                                    d.is_today && 'border-primary/60 border-x',
                                                )}
                                                title={d.holiday_name ? `${d.date} — ${d.holiday_name}` : undefined}
                                            >
                                                <span
                                                    title={tooltip}
                                                    className={cn(
                                                        'inline-flex h-6 min-w-[28px] items-center justify-center rounded border px-1 text-[10px] font-semibold',
                                                        badgeCls,
                                                    )}
                                                >
                                                    {badgeShort}
                                                </span>
                                            </TableCell>
                                        );
                                    })}
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                )}
            </div>

            {/* Dialog Detail User */}
            <Dialog open={detailOpen} onOpenChange={setDetailOpen}>
                <DialogContent className="max-h-[85vh] max-w-2xl overflow-y-auto">
                    <DialogHeader>
                        <DialogTitle>{detail ? `Detail Kehadiran — ${detail.user.name}` : 'Detail Kehadiran'}</DialogTitle>
                        <DialogDescription>{detail ? `Periode ${detail.month_label}` : 'Memuat data harian...'}</DialogDescription>
                    </DialogHeader>
                    {detailLoading || !detail ? (
                        <div className="text-muted-foreground flex items-center justify-center gap-2 py-8 text-sm">
                            <LoaderCircle className="size-4 animate-spin" />
                            <span>Memuat detail...</span>
                        </div>
                    ) : (
                        <div className="overflow-x-auto rounded-md border">
                            <Table className="text-xs">
                                <TableHeader>
                                    <TableRow>
                                        <TableHead>Tanggal</TableHead>
                                        <TableHead>Jadwal</TableHead>
                                        <TableHead>Kehadiran</TableHead>
                                        <TableHead>Aktivitas Pertama</TableHead>
                                        <TableHead className="text-right">Aksi</TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {detail.rows.map((row) => {
                                        const isLiburOff = (row.is_holiday || Boolean(row.is_weekend)) && row.display_status === 'off';
                                        const rowBg = row.is_holiday
                                            ? 'bg-rose-50/75 dark:bg-rose-950/30'
                                            : row.is_weekend
                                              ? 'bg-slate-100/80 dark:bg-slate-800/50'
                                              : '';
                                        const dateText = row.is_holiday
                                            ? 'text-rose-700 dark:text-rose-300 font-medium'
                                            : row.is_weekend
                                              ? 'text-blue-900 dark:text-blue-300 font-medium'
                                              : '';
                                        const badgeCls = isLiburOff
                                            ? row.is_holiday
                                                ? LIBUR_CELL_STYLE.holiday
                                                : LIBUR_CELL_STYLE.weekend
                                            : CELL_STYLE[row.display_status].cls;
                                        const badgeLabel = isLiburOff ? 'Libur (L)' : row.attendance_label;

                                        return (
                                            <TableRow
                                                key={row.date}
                                                className={cn(rowBg, row.is_today && 'ring-primary/60 ring-1 ring-inset')}
                                            >
                                                <TableCell className="whitespace-nowrap">
                                                    <div className={dateText}>{row.date_label}</div>
                                                    {row.holiday_name && (
                                                        <div className="text-[10px] font-medium text-rose-600 dark:text-rose-400">
                                                            {row.holiday_name}
                                                        </div>
                                                    )}
                                                </TableCell>
                                                <TableCell>{row.schedule_label}</TableCell>
                                                <TableCell>
                                                    <Badge variant="outline" className={cn('text-[10px]', badgeCls)}>
                                                        {badgeLabel}
                                                    </Badge>
                                                </TableCell>
                                                <TableCell>{row.first_activity_time ? `${row.first_activity_time} WIB` : '-'}</TableCell>
                                                <TableCell className="text-right">
                                                    {row.can_toggle_duty ? (
                                                        row.schedule === 'on_duty' ? (
                                                            <Button
                                                                variant="ghost"
                                                                size="sm"
                                                                className="h-7 px-2 text-xs"
                                                                disabled={offSubmitting}
                                                                onClick={() => void submitOffDuty(detail.user.id, row.date, null, detail.user.id)}
                                                            >
                                                                <CalendarOff className="mr-1 size-3" />
                                                                Set Off Duty
                                                            </Button>
                                                        ) : (
                                                            <Button
                                                                variant="ghost"
                                                                size="sm"
                                                                className="h-7 px-2 text-xs text-emerald-700 dark:text-emerald-300"
                                                                disabled={offSubmitting}
                                                                onClick={() => void submitOnDuty(detail.user.id, row.date)}
                                                            >
                                                                <CalendarCheck2 className="mr-1 size-3" />
                                                                Set On Duty
                                                            </Button>
                                                        )
                                                    ) : null}
                                                </TableCell>
                                            </TableRow>
                                        );
                                    })}
                                </TableBody>
                            </Table>
                        </div>
                    )}
                </DialogContent>
            </Dialog>

            {/* Dialog Set Off Duty */}
            <Dialog open={offDialogOpen} onOpenChange={setOffDialogOpen}>
                <DialogContent className="max-w-md">
                    <DialogHeader>
                        <DialogTitle>Set Off Duty</DialogTitle>
                        <DialogDescription>
                            Operator berstatus Off Duty tidak bertugas pada tanggal tersebut dan dilewati oleh penugasan otomatis (Round Robin).
                        </DialogDescription>
                    </DialogHeader>
                    <div className="space-y-3 py-2">
                        <div className="space-y-1.5">
                            <Label>Operator</Label>
                            <Select value={offUserId} onValueChange={setOffUserId}>
                                <SelectTrigger>
                                    <SelectValue placeholder="Pilih operator" />
                                </SelectTrigger>
                                <SelectContent>
                                    {operators.map((op) => (
                                        <SelectItem key={op.id} value={String(op.id)}>
                                            {op.name}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </div>
                        <div className="space-y-1.5">
                            <Label htmlFor="off-date">Tanggal</Label>
                            <Input id="off-date" type="date" value={offDate} onChange={(e) => setOffDate(e.target.value)} />
                        </div>
                        <div className="space-y-1.5">
                            <Label htmlFor="off-note">Catatan (opsional)</Label>
                            <Input
                                id="off-note"
                                value={offNote}
                                onChange={(e) => setOffNote(e.target.value)}
                                placeholder="Mis. Libur pengganti / tidak bertugas"
                            />
                        </div>
                    </div>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setOffDialogOpen(false)} disabled={offSubmitting}>
                            Batal
                        </Button>
                        <Button
                            onClick={() => {
                                if (!offUserId || !offDate) {
                                    toast.error('Pilih operator dan tanggal terlebih dahulu.');
                                    return;
                                }
                                void submitOffDuty(Number(offUserId), offDate, offNote || null);
                            }}
                            disabled={offSubmitting}
                        >
                            {offSubmitting ? 'Menyimpan...' : 'Simpan Off Duty'}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </div>
    );
}
