import { Badge } from '@/components/ui/badge';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { type LoginLogItem } from '@/types/duty-schedule';

interface LoginLogsTabProps {
    logs: LoginLogItem[];
    logDate: string;
    todayDate: string;
    toleranceMinutes: number;
    onDateChange: (date: string) => void;
}

function formatTime(iso: string | null): string {
    if (!iso) {
        return '-';
    }

    return new Date(iso).toLocaleTimeString('id-ID', { hour: '2-digit', minute: '2-digit', second: '2-digit' });
}

function formatDate(value: string): string {
    return new Date(`${value}T00:00:00`).toLocaleDateString('id-ID', { weekday: 'long', day: '2-digit', month: 'long', year: 'numeric' });
}

export default function LoginLogsTab({ logs, logDate, todayDate, toleranceMinutes, onDateChange }: LoginLogsTabProps) {
    return (
        <Card>
            <CardHeader className="gap-3 pb-3 sm:flex-row sm:items-end sm:justify-between">
                <div>
                    <CardTitle className="text-base">Log Login Operator</CardTitle>
                    <p className="text-muted-foreground text-xs">Login pertama dan status piket dicatat dari event Login Laravel.</p>
                </div>
                <div className="space-y-1.5">
                    <Label htmlFor="log-date" className="text-xs">
                        Tanggal
                    </Label>
                    <Input
                        id="log-date"
                        type="date"
                        className="h-10 w-full sm:h-8 sm:w-40"
                        value={logDate}
                        max={todayDate}
                        onChange={(event) => onDateChange(event.target.value)}
                    />
                </div>
            </CardHeader>
            <CardContent className="space-y-3 overflow-x-auto">
                <p className="text-muted-foreground text-sm">Menampilkan log untuk {formatDate(logDate)}.</p>

                {logs.length === 0 ? (
                    <p className="text-muted-foreground text-sm">Belum ada login operator pada tanggal ini.</p>
                ) : (
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>Operator</TableHead>
                                <TableHead>Jam Login</TableHead>
                                <TableHead>Status Piket</TableHead>
                                <TableHead>Keterlambatan</TableHead>
                                <TableHead>IP</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {logs.map((log) => (
                                <TableRow key={log.id}>
                                    <TableCell className="font-medium">{log.operator_name ?? '-'}</TableCell>
                                    <TableCell>{formatTime(log.logged_in_at)}</TableCell>
                                    <TableCell>
                                        {log.is_on_duty ? <Badge>Bertugas</Badge> : <Badge variant="outline">Tidak bertugas</Badge>}
                                    </TableCell>
                                    <TableCell>
                                        {log.is_on_duty && log.late_minutes !== null ? (
                                            log.late_minutes > toleranceMinutes ? (
                                                <span className="font-medium text-amber-700 dark:text-amber-400">Terlambat {log.late_minutes} menit</span>
                                            ) : (
                                                <span className="text-emerald-700 dark:text-emerald-400">Tepat waktu</span>
                                            )
                                        ) : (
                                            '-'
                                        )}
                                    </TableCell>
                                    <TableCell className="text-muted-foreground font-mono text-xs">{log.ip_address ?? '-'}</TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                )}
            </CardContent>
        </Card>
    );
}
