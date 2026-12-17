import { MonthPicker, formatMonthLabel } from '@/components/molecules/month-picker';
import { RekapPrintActions } from '@/components/organisms/recap/recap-print-actions';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Skeleton } from '@/components/ui/skeleton';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { generateExportFilename } from '@/lib/export-filename';
import { type AuthLoginLogRow, type AuthLoginLogUserOption } from '@/types/duty-schedule';
import { ChevronLeft, ChevronRight, RotateCcw } from 'lucide-react';
import { useCallback, useEffect, useState } from 'react';

const LOGIN_LOGS_PRINT_FRAME_ID = 'login-logs-print-frame';

interface LoginLogsTabProps {
    users: AuthLoginLogUserOption[];
    initialMonth: string;
    currentMonth: string;
}

interface PaginationMeta {
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
    from: number | null;
    to: number | null;
}

export default function LoginLogsTab({ users, initialMonth, currentMonth }: LoginLogsTabProps) {
    const [logMonth, setLogMonth] = useState<string>(initialMonth);
    const [monthLabel, setMonthLabel] = useState<string>(formatMonthLabel(initialMonth));
    const [userId, setUserId] = useState<string>('all');
    const [status, setStatus] = useState<string>('all');
    const [page, setPage] = useState<number>(1);
    const [exportOpen, setExportOpen] = useState<boolean>(false);
    const [loading, setLoading] = useState<boolean>(true);
    const [error, setError] = useState<string | null>(null);
    const [rows, setRows] = useState<AuthLoginLogRow[]>([]);
    const [meta, setMeta] = useState<PaginationMeta>({
        current_page: 1,
        last_page: 1,
        per_page: 15,
        total: 0,
        from: null,
        to: null,
    });

    const syncUrlMonth = useCallback((nextMonth: string) => {
        if (typeof window === 'undefined') {
            return;
        }
        const url = new URL(window.location.href);
        url.searchParams.delete('log_date');
        url.searchParams.set('log_month', nextMonth);
        url.searchParams.set('tab', 'log');
        window.history.replaceState({}, '', `${url.pathname}?${url.searchParams.toString()}`);
    }, []);

    const buildFilterParams = useCallback(
        (includePage = false): URLSearchParams => {
            const params = new URLSearchParams();
            params.set('log_month', logMonth);
            if (userId !== 'all') {
                params.set('user_id', userId);
            }
            if (status !== 'all') {
                params.set('status', status);
            }
            if (includePage) {
                params.set('page', String(page));
            }
            return params;
        },
        [logMonth, userId, status, page],
    );

    const fetchLogs = useCallback(async () => {
        setLoading(true);
        setError(null);
        try {
            const params = buildFilterParams(true);
            const url = `${route('dashboard.admin.duty-schedules.login-logs.index')}?${params.toString()}`;
            const response = await fetch(url, {
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                credentials: 'same-origin',
            });

            if (!response.ok) {
                throw new Error(`Gagal memuat log login (${response.status})`);
            }

            const payload = (await response.json()) as {
                data: AuthLoginLogRow[];
                meta: PaginationMeta;
                filters?: { log_month: string; month_label: string };
            };
            setRows(payload.data ?? []);
            setMeta(payload.meta);
            if (payload.filters?.month_label) {
                setMonthLabel(payload.filters.month_label);
            }
        } catch (err) {
            setError(err instanceof Error ? err.message : 'Gagal memuat data log login.');
        } finally {
            setLoading(false);
        }
    }, [buildFilterParams]);

    useEffect(() => {
        void fetchLogs();
    }, [fetchLogs]);

    const handleMonthChange = (nextMonth: string) => {
        setLogMonth(nextMonth);
        setMonthLabel(formatMonthLabel(nextMonth));
        setPage(1);
        syncUrlMonth(nextMonth);
    };

    const resetFilters = () => {
        setLogMonth(currentMonth);
        setMonthLabel(formatMonthLabel(currentMonth));
        setUserId('all');
        setStatus('all');
        setPage(1);
        syncUrlMonth(currentMonth);
    };

    const handlePrint = useCallback(() => {
        const frame = document.getElementById(LOGIN_LOGS_PRINT_FRAME_ID) as HTMLIFrameElement | null;
        if (!frame || !frame.contentWindow || !frame.contentDocument) {
            return;
        }

        const filename = generateExportFilename('Log-Login', logMonth);
        const iframeWin = frame.contentWindow;
        const iframeDoc = frame.contentDocument;

        const originalParentTitle = document.title;
        const originalIframeTitle = iframeDoc.title;

        document.title = filename;
        iframeDoc.title = filename;

        const restore = () => {
            document.title = originalParentTitle;
            if (iframeDoc) {
                iframeDoc.title = originalIframeTitle;
            }
            iframeWin.removeEventListener('afterprint', restore);
        };

        iframeWin.addEventListener('afterprint', restore);
        setTimeout(restore, 3000);

        iframeWin.print();
    }, [logMonth]);

    const hasActiveFilters = logMonth !== currentMonth || userId !== 'all' || status !== 'all';
    const exportQuery = buildFilterParams(false).toString();
    const excelUrl = `${route('dashboard.admin.duty-schedules.login-logs.excel')}?${exportQuery}`;
    const pdfUrl = `${route('dashboard.admin.duty-schedules.login-logs.pdf')}?${exportQuery}`;

    return (
        <Card>
            <CardHeader className="gap-3 pb-3 sm:flex-row sm:items-start sm:justify-between">
                <div>
                    <CardTitle className="text-base">Log Login Pengguna</CardTitle>
                    <p className="text-muted-foreground text-xs">
                        Riwayat login dan logout semua role per bulan (read-only, zona waktu WIB). Password tidak pernah dicatat.
                    </p>
                </div>
                <div className="flex flex-wrap items-center gap-2">
                    <RekapPrintActions
                        excelUrl={excelUrl}
                        printUrl={pdfUrl}
                        exportOpen={exportOpen}
                        onExportOpenChange={setExportOpen}
                        onPrint={handlePrint}
                        dialogTitle={`Export PDF — Log Login ${monthLabel}`}
                        frameTitle={`Pratinjau log login ${monthLabel}`}
                        frameId={LOGIN_LOGS_PRINT_FRAME_ID}
                        dialogContentClassName="max-w-[calc(100vw-1.5rem)] lg:max-w-6xl"
                        dialogDescription="Pratinjau di bawah adalah dokumen berorientasi landscape lengkap dengan kop surat sesuai filter aktif. Gunakan tombol Cetak / Simpan PDF lalu pilih “Save as PDF” pada dialog printer."
                    />
                </div>
            </CardHeader>

            <CardContent className="space-y-4">
                {/* Filter Bar */}
                <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
                    <div className="space-y-1">
                        <Label htmlFor="login-log-month" className="text-xs">
                            Bulan
                        </Label>
                        <MonthPicker
                            id="login-log-month"
                            value={logMonth}
                            maxMonth={currentMonth}
                            onChange={handleMonthChange}
                            className="w-full"
                        />
                    </div>

                    <div className="space-y-1">
                        <Label htmlFor="login-log-user" className="text-xs">
                            Pengguna / Operator
                        </Label>
                        <Select
                            value={userId}
                            onValueChange={(value) => {
                                setUserId(value);
                                setPage(1);
                            }}
                        >
                            <SelectTrigger id="login-log-user" className="h-9 text-sm">
                                <SelectValue placeholder="Semua pengguna" />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value="all">Semua pengguna</SelectItem>
                                <SelectItem value="unknown">Akun tak dikenal (gagal)</SelectItem>
                                {users.map((user) => (
                                    <SelectItem key={user.id} value={String(user.id)}>
                                        {user.name} ({user.role_label})
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                    </div>

                    <div className="space-y-1">
                        <Label htmlFor="login-log-status" className="text-xs">
                            Status
                        </Label>
                        <Select
                            value={status}
                            onValueChange={(value) => {
                                setStatus(value);
                                setPage(1);
                            }}
                        >
                            <SelectTrigger id="login-log-status" className="h-9 text-sm">
                                <SelectValue placeholder="Semua status" />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value="all">Semua status</SelectItem>
                                <SelectItem value="success">Berhasil</SelectItem>
                                <SelectItem value="failed">Gagal</SelectItem>
                            </SelectContent>
                        </Select>
                    </div>

                    <div className="flex items-end">
                        <Button
                            type="button"
                            variant="ghost"
                            size="sm"
                            className="h-9 w-full sm:w-auto"
                            onClick={resetFilters}
                            disabled={!hasActiveFilters}
                        >
                            <RotateCcw className="mr-1.5 size-3.5" /> Reset
                        </Button>
                    </div>
                </div>

                <p className="text-muted-foreground text-sm">Menampilkan log untuk {monthLabel}.</p>

                {error && <p className="text-destructive text-sm">{error}</p>}

                {/* Table */}
                <div className="overflow-x-auto rounded-md border">
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>Nama</TableHead>
                                <TableHead>Role</TableHead>
                                <TableHead>Tanggal</TableHead>
                                <TableHead>Jam Login</TableHead>
                                <TableHead>Waktu Logout</TableHead>
                                <TableHead>Status Piket</TableHead>
                                <TableHead>Keterlambatan</TableHead>
                                <TableHead>IP</TableHead>
                                <TableHead>Perangkat / Browser</TableHead>
                                <TableHead className="text-center">Status</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {loading ? (
                                Array.from({ length: 5 }).map((_, idx) => (
                                    <TableRow key={idx}>
                                        {Array.from({ length: 10 }).map((__, colIdx) => (
                                            <TableCell key={colIdx}>
                                                <Skeleton className="h-4 w-full" />
                                            </TableCell>
                                        ))}
                                    </TableRow>
                                ))
                            ) : rows.length === 0 ? (
                                <TableRow>
                                    <TableCell colSpan={10} className="text-muted-foreground py-8 text-center text-sm">
                                        Belum ada log login untuk {monthLabel}.
                                    </TableCell>
                                </TableRow>
                            ) : (
                                rows.map((row) => (
                                    <TableRow key={row.id}>
                                        <TableCell className="font-medium whitespace-nowrap">{row.name}</TableCell>
                                        <TableCell className="whitespace-nowrap">{row.role_label}</TableCell>
                                        <TableCell className="whitespace-nowrap tabular-nums">{row.date_wib}</TableCell>
                                        <TableCell className="whitespace-nowrap tabular-nums">{row.login_time_wib}</TableCell>
                                        <TableCell className="whitespace-nowrap tabular-nums">
                                            {row.logout_state === 'active' ? (
                                                <Badge
                                                    variant="outline"
                                                    className="border-emerald-300 bg-emerald-50 text-emerald-700 dark:border-emerald-800 dark:bg-emerald-950/40 dark:text-emerald-300"
                                                >
                                                    Aktif
                                                </Badge>
                                            ) : row.logout_state === 'expired' ? (
                                                <Badge
                                                    variant="outline"
                                                    className="border-amber-300 bg-amber-50 text-amber-700 dark:border-amber-800 dark:bg-amber-950/40 dark:text-amber-300"
                                                >
                                                    Berakhir tanpa logout
                                                </Badge>
                                            ) : (
                                                row.logout_display
                                            )}
                                        </TableCell>
                                        <TableCell className="whitespace-nowrap">
                                            {row.is_on_duty === true ? (
                                                <Badge>Bertugas</Badge>
                                            ) : row.is_on_duty === false ? (
                                                <Badge variant="outline">Tidak bertugas</Badge>
                                            ) : (
                                                '-'
                                            )}
                                        </TableCell>
                                        <TableCell className="whitespace-nowrap">
                                            {row.is_on_duty === true && row.late_minutes !== null ? (
                                                row.is_late ? (
                                                    <span className="font-medium text-amber-700 dark:text-amber-400">{row.lateness_label}</span>
                                                ) : (
                                                    <span className="text-emerald-700 dark:text-emerald-400">{row.lateness_label}</span>
                                                )
                                            ) : (
                                                '-'
                                            )}
                                        </TableCell>
                                        <TableCell className="text-muted-foreground font-mono text-xs whitespace-nowrap">{row.ip_address}</TableCell>
                                        <TableCell className="whitespace-nowrap text-xs">{row.device}</TableCell>
                                        <TableCell className="text-center whitespace-nowrap">
                                            {row.status === 'success' ? (
                                                <Badge className="bg-emerald-600 text-white hover:bg-emerald-600">Berhasil</Badge>
                                            ) : (
                                                <Badge variant="destructive">Gagal</Badge>
                                            )}
                                        </TableCell>
                                    </TableRow>
                                ))
                            )}
                        </TableBody>
                    </Table>
                </div>

                {/* Server Pagination */}
                <div className="flex flex-col items-center justify-between gap-2 text-xs sm:flex-row">
                    <p className="text-muted-foreground">
                        {meta.total > 0
                            ? `Menampilkan ${meta.from ?? 0}–${meta.to ?? 0} dari ${meta.total} log (Halaman ${meta.current_page} dari ${meta.last_page})`
                            : 'Total 0 log'}
                    </p>
                    <div className="flex items-center gap-2">
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            className="h-8"
                            disabled={loading || meta.current_page <= 1}
                            onClick={() => setPage((p) => Math.max(1, p - 1))}
                        >
                            <ChevronLeft className="mr-1 size-3.5" /> Sebelumnya
                        </Button>
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            className="h-8"
                            disabled={loading || meta.current_page >= meta.last_page}
                            onClick={() => setPage((p) => Math.min(meta.last_page, p + 1))}
                        >
                            Berikutnya <ChevronRight className="ml-1 size-3.5" />
                        </Button>
                    </div>
                </div>
            </CardContent>
        </Card>
    );
}
