import { Badge } from '@/components/ui/badge';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import LeaveHistoryPanel from '@/components/view/dashboard/duty-schedule/leave-history-panel';
import OperatorCalendar from '@/components/view/dashboard/duty-schedule/operator-calendar';
import AdminPage from '@/layouts/dashboard/page';
import { formatDate } from '@/lib/duty-date';
import { type MyDutyScheduleProps } from '@/types/duty-schedule';
import { usePage } from '@inertiajs/react';
import { CalendarClock, Clock } from 'lucide-react';
import { useEffect } from 'react';
import { toast } from 'sonner';

export default function MyDutyScheduleView() {
    const {
        calendar,
        calendarEndpoint,
        upcoming,
        todayDate,
        isOnDutyToday,
        todayHours,
        todayStatus,
        leaveTypes,
        holidays,
        workWeekdays,
        leaveHistory,
        leaveHistoryEndpoint,
        leaveStatuses,
        flash,
    } = usePage<MyDutyScheduleProps>().props;

    useEffect(() => {
        if (flash?.success) {
            toast.success(flash.success);
        }
        if (flash?.error) {
            toast.error(flash.error);
        }
    }, [flash?.success, flash?.error]);

    // Tautan lama memakai redirect ke #riwayat-pengajuan; React baru selesai
    // merender setelah browser mencoba melompat, jadi gulir manual sekali.
    useEffect(() => {
        if (window.location.hash === '#riwayat-pengajuan') {
            document.getElementById('riwayat-pengajuan')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }
    }, []);

    return (
        <AdminPage
            title="Jadwal Saya"
            description="Kalender piket bulanan, hari libur, cuti, dan riwayat pengajuan Anda. Ajukan cuti langsung dari kalender."
            breadcrumbs={[{ title: 'Jadwal Saya', href: route('dashboard.operator.duty-schedule.index') }]}
        >
            <div className="space-y-4">
                <Card>
                    <CardHeader className="pb-2">
                        <CardTitle className="flex items-center gap-2 text-base">
                            <CalendarClock className="size-4" /> Status hari ini
                        </CardTitle>
                    </CardHeader>
                    <CardContent className="text-sm">
                        {isOnDutyToday ? (
                            <div className="space-y-1">
                                <p className="font-medium text-emerald-700 dark:text-emerald-400">Anda bertugas hari ini.</p>
                                {todayHours ? (
                                    <p className="text-muted-foreground flex items-center gap-1">
                                        <Clock className="size-3.5" /> {todayHours.start}–{todayHours.end}
                                    </p>
                                ) : null}
                                {todayStatus ? <p className="text-muted-foreground text-xs">Status jadwal: {todayStatus}</p> : null}
                            </div>
                        ) : (
                            <p className="text-muted-foreground">Anda tidak dijadwalkan bertugas hari ini.</p>
                        )}
                    </CardContent>
                </Card>

                <OperatorCalendar
                    calendar={calendar}
                    calendarEndpoint={calendarEndpoint}
                    leaveTypes={leaveTypes}
                    holidays={holidays}
                    workWeekdays={workWeekdays}
                    todayDate={todayDate}
                />

                <LeaveHistoryPanel
                    initial={leaveHistory}
                    endpoint={leaveHistoryEndpoint}
                    leaveTypes={leaveTypes}
                    leaveStatuses={leaveStatuses}
                />

                <Card>
                    <CardHeader className="pb-3">
                        <CardTitle className="text-base">Jadwal Berikutnya</CardTitle>
                    </CardHeader>
                    <CardContent>
                        {upcoming.length === 0 ? (
                            <p className="text-muted-foreground text-sm">Belum ada jadwal piket mendatang.</p>
                        ) : (
                            <ul className="space-y-2 text-sm">
                                {upcoming.map((item) => (
                                    <li key={item.id} className="flex flex-wrap items-center gap-2 border-b pb-2 last:border-0 last:pb-0">
                                        <span className="font-medium">
                                            {item.day_label}, {formatDate(item.date)}
                                        </span>
                                        {item.hours ? (
                                            <span className="text-muted-foreground text-xs">
                                                {item.hours.start}–{item.hours.end}
                                            </span>
                                        ) : null}
                                        {item.status === 'conflict' ? (
                                            <Badge variant="destructive">{item.status_label}</Badge>
                                        ) : (
                                            <Badge variant="secondary">Terjadwal</Badge>
                                        )}
                                    </li>
                                ))}
                            </ul>
                        )}
                    </CardContent>
                </Card>
            </div>
        </AdminPage>
    );
}
