import LoginLogsTab from '@/components/view/dashboard/duty-schedule/login-logs-tab';
import HolidaysTab from '@/components/view/dashboard/duty-schedule/holidays-tab';
import LeaveRequestsTab from '@/components/view/dashboard/duty-schedule/leave-requests-tab';
import TodayDutyCard from '@/components/view/dashboard/duty-schedule/today-duty-card';
import WeeklyBoard from '@/components/view/dashboard/duty-schedule/weekly-board';
import { Button } from '@/components/ui/button';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { useDutyRealtimeSubscriber } from '@/hooks/use-duty-realtime';
import AdminPage from '@/layouts/dashboard/page';
import { addDays } from '@/lib/duty-date';
import { type DutyScheduleAdminProps } from '@/types/duty-schedule';
import { router, usePage } from '@inertiajs/react';
import { ChevronLeft, ChevronRight, Copy } from 'lucide-react';
import { useCallback, useEffect, useState } from 'react';
import { toast } from 'sonner';

const TABS = ['jadwal', 'cuti', 'libur', 'log'] as const;

export default function DutyScheduleAdminView() {
    const { week, weekQuery, operators, leaveRequests, holidays, holidayYear, loginLogs, logDate, today, todayDate, leaveTypes, holidayTypes, lateToleranceMinutes, flash } =
        usePage<DutyScheduleAdminProps>().props;

    const [processing, setProcessing] = useState(false);

    const initialTab = typeof window !== 'undefined' ? new URLSearchParams(window.location.search).get('tab') : null;
    const [tab, setTab] = useState<string>(TABS.includes((initialTab ?? '') as (typeof TABS)[number]) ? (initialTab as string) : 'jadwal');

    useEffect(() => {
        if (flash?.success) {
            toast.success(flash.success);
        }
        if (flash?.error) {
            toast.error(flash.error);
        }
    }, [flash?.success, flash?.error]);

    const reload = useCallback(() => {
        router.reload({ only: ['week', 'leaveRequests', 'leaveCounts', 'holidays', 'loginLogs', 'today'] });
    }, []);

    useDutyRealtimeSubscriber(reload);

    const goToWeek = (date: string) => {
        router.get(
            route('dashboard.admin.duty-schedules.index'),
            { week: date, log_date: logDate, holiday_year: holidayYear },
            { preserveScroll: true, preserveState: true },
        );
    };

    const assign = (date: string, userId: number, confirmPending = false) => {
        setProcessing(true);
        router.post(
            route('dashboard.admin.duty-schedules.assign'),
            { date, user_id: userId, confirm_pending: confirmPending },
            {
                preserveScroll: true,
                onFinish: () => setProcessing(false),
                onError: (errors) => {
                    const message = errors.date ?? errors.user_id ?? errors.confirm_pending ?? 'Gagal menyimpan jadwal.';
                    toast.error(message);
                    reload();
                },
            },
        );
    };

    const remove = (date: string) => {
        setProcessing(true);
        router.delete(route('dashboard.admin.duty-schedules.destroy', date), {
            preserveScroll: true,
            onFinish: () => setProcessing(false),
            onError: (errors) => {
                const message = errors.date ?? 'Gagal menghapus jadwal.';
                toast.error(message);
                reload();
            },
        });
    };

    const copyWeek = () => {
        setProcessing(true);
        router.post(
            route('dashboard.admin.duty-schedules.copy-week'),
            { week: week.week_start },
            {
                preserveScroll: true,
                onFinish: () => setProcessing(false),
                onError: (errors) => {
                    toast.error(errors.week ?? 'Gagal menyalin jadwal minggu sebelumnya.');
                    reload();
                },
            },
        );
    };

    const emergencyOverride = (date: string, userId: number, reason: string) => {
        setProcessing(true);
        router.post(
            route('dashboard.admin.duty-schedules.emergency-override'),
            { date, user_id: userId, reason },
            {
                preserveScroll: true,
                onFinish: () => setProcessing(false),
                onError: (errors) => {
                    const message = errors.reason ?? errors.user_id ?? errors.date ?? 'Gagal mencatat penggantian darurat.';
                    toast.error(message);
                    reload();
                },
            },
        );
    };

    const decide = (action: 'approve' | 'reject') => (id: number, note: string) => {
        setProcessing(true);
        router.patch(
            route(`dashboard.admin.leave-requests.${action}`, id),
            { review_note: note },
            {
                preserveScroll: true,
                onFinish: () => setProcessing(false),
                onError: (errors) => toast.error(errors.review_note ?? 'Gagal memproses pengajuan.'),
            },
        );
    };

    const createHoliday = (payload: { date: string; name: string; type: string }) => {
        setProcessing(true);
        router.post(route('dashboard.admin.holidays.store'), payload, {
            preserveScroll: true,
            onFinish: () => setProcessing(false),
            onError: (errors) => toast.error(errors.date ?? errors.name ?? 'Gagal menambah hari libur.'),
        });
    };

    const deleteHoliday = (id: number) => {
        setProcessing(true);
        router.delete(route('dashboard.admin.holidays.destroy', id), {
            preserveScroll: true,
            onFinish: () => setProcessing(false),
        });
    };

    const changeLogDate = (date: string) => {
        router.get(
            route('dashboard.admin.duty-schedules.index'),
            { week: weekQuery, log_date: date, holiday_year: holidayYear, tab: 'log' },
            { preserveScroll: true, preserveState: true },
        );
    };

    const changeHolidayYear = (year: number) => {
        router.get(
            route('dashboard.admin.duty-schedules.index'),
            { week: weekQuery, log_date: logDate, holiday_year: year, tab: 'libur' },
            { preserveScroll: true, preserveState: true },
        );
    };

    return (
        <AdminPage
            title="Jadwal Operator"
            description="Susun piket mingguan, kelola pengajuan cuti, hari libur, dan pantau login operator yang bertugas."
            breadcrumbs={[{ title: 'Jadwal Operator', href: route('dashboard.admin.duty-schedules.index') }]}
        >
            <div className="space-y-4">
                <TodayDutyCard today={today} toleranceMinutes={lateToleranceMinutes} />

                <Tabs value={tab} onValueChange={setTab} className="space-y-4">
                    <TabsList className="grid h-auto w-full grid-cols-2 gap-1 sm:inline-flex sm:h-9 sm:w-auto">
                        <TabsTrigger value="jadwal" className="py-2 sm:py-1">Jadwal Mingguan</TabsTrigger>
                        <TabsTrigger value="cuti" className="py-2 sm:py-1">Pengajuan Cuti</TabsTrigger>
                        <TabsTrigger value="libur" className="py-2 sm:py-1">Hari Libur</TabsTrigger>
                        <TabsTrigger value="log" className="py-2 sm:py-1">Log Login</TabsTrigger>
                    </TabsList>

                    <TabsContent value="jadwal" className="space-y-4">
                        <div className="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
                            <div>
                                <p className="text-sm font-semibold">{week.week_label}</p>
                                <p className="text-muted-foreground text-xs">
                                    {week.is_current_week ? 'Minggu berjalan' : 'Minggu lain'}
                                </p>
                            </div>
                            <div className="grid grid-cols-2 gap-2 sm:flex sm:flex-wrap sm:items-center">
                                <Button variant="outline" size="sm" className="h-10 w-full sm:h-8 sm:w-auto" onClick={copyWeek} disabled={processing}>
                                    <Copy className="mr-1.5 size-3.5" /> Salin minggu lalu
                                </Button>
                                <Button variant="outline" size="sm" className="h-10 w-full sm:h-8 sm:w-auto" onClick={() => goToWeek(addDays(week.week_start, -7))}>
                                    <ChevronLeft className="mr-1 size-4" /> Sebelumnya
                                </Button>
                                <Button variant="outline" size="sm" className="h-10 w-full sm:h-8 sm:w-auto" onClick={() => goToWeek(todayDate)} disabled={week.is_current_week}>
                                    Minggu ini
                                </Button>
                                <Button variant="outline" size="sm" className="h-10 w-full sm:h-8 sm:w-auto" onClick={() => goToWeek(addDays(week.week_start, 7))}>
                                    Berikutnya <ChevronRight className="ml-1 size-4" />
                                </Button>
                            </div>
                        </div>

                        <WeeklyBoard
                            week={week}
                            operators={operators}
                            processing={processing}
                            onAssign={assign}
                            onRemove={remove}
                            onEmergencyOverride={emergencyOverride}
                        />
                    </TabsContent>

                    <TabsContent value="cuti">
                        <LeaveRequestsTab
                            leaveRequests={leaveRequests}
                            processing={processing}
                            onApprove={decide('approve')}
                            onReject={decide('reject')}
                        />
                    </TabsContent>

                    <TabsContent value="libur">
                        <HolidaysTab
                            holidays={holidays}
                            holidayYear={holidayYear}
                            holidayTypes={holidayTypes}
                            processing={processing}
                            onCreate={createHoliday}
                            onDelete={deleteHoliday}
                            onYearChange={changeHolidayYear}
                        />
                    </TabsContent>

                    <TabsContent value="log">
                        <LoginLogsTab
                            logs={loginLogs}
                            logDate={logDate}
                            todayDate={todayDate}
                            toleranceMinutes={lateToleranceMinutes}
                            onDateChange={changeLogDate}
                        />
                    </TabsContent>
                </Tabs>

                <p className="text-muted-foreground text-xs">
                    Tipe pengajuan tersedia: {Object.values(leaveTypes).join(', ')}.
                </p>
            </div>
        </AdminPage>
    );
}
