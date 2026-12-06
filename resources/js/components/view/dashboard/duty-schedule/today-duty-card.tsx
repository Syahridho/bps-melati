import { Badge } from '@/components/ui/badge';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { type TodayDuty } from '@/types/duty-schedule';
import { CalendarClock, Clock, ShieldAlert } from 'lucide-react';

interface TodayDutyCardProps {
    today: TodayDuty | null;
    toleranceMinutes: number;
}

function formatTime(iso: string | null): string {
    if (!iso) {
        return '-';
    }

    return new Date(iso).toLocaleTimeString('id-ID', { hour: '2-digit', minute: '2-digit' });
}

export default function TodayDutyCard({ today, toleranceMinutes }: TodayDutyCardProps) {
    if (today === null) {
        return (
            <Card>
                <CardHeader className="pb-2">
                    <CardTitle className="flex items-center gap-2 text-base">
                        <CalendarClock className="size-4" /> Bertugas hari ini
                    </CardTitle>
                </CardHeader>
                <CardContent>
                    <p className="text-muted-foreground text-sm">Belum ada operator yang dijadwalkan hari ini.</p>
                </CardContent>
            </Card>
        );
    }

    const late = today.login?.late_minutes ?? null;
    const isLate = late !== null && late > toleranceMinutes;

    return (
        <Card>
            <CardHeader className="pb-2">
                <CardTitle className="flex items-center gap-2 text-base">
                    <CalendarClock className="size-4" /> Bertugas hari ini
                </CardTitle>
            </CardHeader>
            <CardContent className="space-y-2 text-sm">
                <div className="flex flex-wrap items-center gap-2">
                    <span className="font-semibold">{today.operator.name}</span>
                    {today.status === 'conflict' ? (
                        <Badge variant="destructive">Perlu pengganti</Badge>
                    ) : (
                        <Badge variant="secondary">{today.status_label}</Badge>
                    )}
                    {today.holiday ? <Badge variant="destructive">{today.holiday.name}</Badge> : null}
                </div>

                {today.hours ? (
                    <p className="text-muted-foreground flex items-center gap-1.5">
                        <Clock className="size-3.5" />
                        Jam piket {today.hours.start}–{today.hours.end}
                    </p>
                ) : null}

                {today.login === null ? (
                    <p className="text-destructive flex items-center gap-1.5 font-medium">
                        <ShieldAlert className="size-3.5" />
                        Belum login hari ini
                    </p>
                ) : (
                    <p className={isLate ? 'font-medium text-amber-700 dark:text-amber-400' : 'text-emerald-700 dark:text-emerald-400'}>
                        Sudah login pukul {formatTime(today.login.logged_in_at)}
                        {isLate ? ` — terlambat ${late} menit` : late !== null && late > 0 ? ` (${late} menit setelah jam mulai)` : ''}
                    </p>
                )}

                <p className="text-muted-foreground text-xs">Toleransi keterlambatan: {toleranceMinutes} menit.</p>
            </CardContent>
        </Card>
    );
}
