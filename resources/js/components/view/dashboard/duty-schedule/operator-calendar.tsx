import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import LeaveRequestDetailDialog from '@/components/view/dashboard/duty-schedule/leave-request-detail';
import LeaveRequestDialog from '@/components/view/dashboard/leave-requests/leave-request-dialog';
import { useDutyRealtimeSubscriber } from '@/hooks/use-duty-realtime';
import { addMonths, buildMonthMatrix, formatDate, monthKey, parseIsoDate } from '@/lib/duty-date';
import { cn } from '@/lib/utils';
import { type DutyCalendarDay, type DutyCalendarMonth, type LeaveRequestItem } from '@/types/duty-schedule';
import { BriefcaseBusiness, CalendarPlus, ChevronLeft, ChevronRight, Clock, MoreHorizontal, TriangleAlert } from 'lucide-react';
import { useCallback, useEffect, useMemo, useState } from 'react';
import { toast } from 'sonner';

interface OperatorCalendarProps {
    calendar: DutyCalendarMonth;
    calendarEndpoint: string;
    leaveTypes: Record<string, string>;
    holidays: Record<string, string>;
    workWeekdays: number[];
    todayDate: string;
}

function leaveTone(status: string): string {
    switch (status) {
        case 'approved':
            return 'border-emerald-300 bg-emerald-50 text-emerald-700 dark:border-emerald-800 dark:bg-emerald-950/40 dark:text-emerald-300';
        case 'pending':
            return 'border-amber-300 bg-amber-50 text-amber-700 dark:border-amber-800 dark:bg-amber-950/40 dark:text-amber-300';
        default:
            return 'border-border bg-muted text-muted-foreground';
    }
}

function leaveDotTone(status: string): string {
    switch (status) {
        case 'approved':
            return 'bg-emerald-500';
        case 'pending':
            return 'bg-amber-500';
        default:
            return 'bg-muted-foreground';
    }
}

function dayNumber(date: string): number {
    return parseIsoDate(date).getDate();
}

function DayCellBadges({ day, onLeaveClick }: { day: DutyCalendarDay; onLeaveClick: (id: number) => void }) {
    const isMine = day.duty?.is_mine === true;
    const onSolidPrimary = isMine && day.duty?.is_conflict !== true && day.holiday === null;

    return (
        <div className="hidden min-w-0 flex-col gap-1 sm:flex">
            {day.holiday ? (
                <p
                    className={cn('truncate text-[11px] font-medium', onSolidPrimary ? 'text-primary-foreground' : 'text-destructive')}
                    title={day.holiday.name}
                >
                    {day.holiday.name}
                </p>
            ) : null}

            {day.duty ? (
                <div
                    className={cn(
                        'min-w-0 rounded border px-1.5 py-1 text-[11px] leading-tight',
                        day.duty.is_conflict
                            ? 'border-destructive/60 bg-destructive/10 text-destructive'
                            : onSolidPrimary
                              ? 'border-primary-foreground/40 bg-primary-foreground/15 text-primary-foreground font-semibold'
                              : isMine
                                ? 'border-primary/50 bg-primary/10 text-primary font-semibold'
                                : 'border-border bg-muted/60 text-muted-foreground',
                    )}
                >
                    <span className="flex min-w-0 items-center gap-1">
                        {isMine ? <BriefcaseBusiness className="size-3 shrink-0" aria-hidden /> : null}
                        <span className="truncate">{isMine ? 'Piket Anda' : (day.duty.operator_name ?? 'Operator lain')}</span>
                    </span>
                    {day.hours ? (
                        <span
                            className={cn(
                                'block truncate',
                                onSolidPrimary ? 'text-primary-foreground text-sm font-bold' : 'text-muted-foreground text-[10px]',
                            )}
                        >
                            {day.hours.start}–{day.hours.end}
                        </span>
                    ) : null}
                    {day.duty.is_conflict ? <span className="block font-medium">Perlu pengganti</span> : null}
                </div>
            ) : null}

            {day.my_leaves.map((leave) => (
                <button
                    key={leave.id}
                    type="button"
                    onClick={(event) => {
                        event.stopPropagation();
                        onLeaveClick(leave.id);
                    }}
                    className={cn(
                        'truncate rounded border px-1.5 py-0.5 text-left text-[10px] leading-tight hover:underline',
                        leaveTone(leave.status),
                    )}
                    title={`${leave.type_label} — ${leave.status_label}. Klik untuk detail.`}
                >
                    {leave.type_label} · {leave.status_label}
                </button>
            ))}
        </div>
    );
}

function DayCellMobileMarkers({ day }: { day: DutyCalendarDay }) {
    const isMine = day.duty?.is_mine === true;
    const onSolidPrimary = isMine && day.duty?.is_conflict !== true && day.holiday === null;

    return (
        <div className="flex flex-wrap items-center gap-1 sm:hidden">
            {day.duty ? (
                isMine ? (
                    <span
                        className={cn(
                            'inline-flex items-center gap-0.5 rounded px-1 py-0.5 text-[9px] leading-none font-semibold',
                            onSolidPrimary ? 'bg-primary-foreground text-primary' : 'bg-primary text-primary-foreground',
                        )}
                    >
                        <BriefcaseBusiness className="size-2.5" aria-hidden />
                        Piket
                    </span>
                ) : (
                    <span className={cn('size-2 rounded-full', day.duty.is_conflict ? 'bg-destructive' : 'bg-muted-foreground')} aria-hidden />
                )
            ) : null}
            {day.holiday ? <span className="bg-destructive size-2 rounded-full" aria-hidden /> : null}
            {day.my_leaves[0] ? <span className={cn('size-2 rounded-full', leaveDotTone(day.my_leaves[0].status))} aria-hidden /> : null}
        </div>
    );
}

export default function OperatorCalendar({
    calendar: initialCalendar,
    calendarEndpoint,
    leaveTypes,
    holidays,
    workWeekdays,
    todayDate,
}: OperatorCalendarProps) {
    const [calendar, setCalendar] = useState<DutyCalendarMonth>(initialCalendar);
    const [loading, setLoading] = useState(false);
    const [detailDate, setDetailDate] = useState<string | null>(null);
    const [leaveDate, setLeaveDate] = useState<string | null | undefined>(undefined);
    const [menuDate, setMenuDate] = useState<string | null>(null);
    const [detailLeave, setDetailLeave] = useState<LeaveRequestItem | null>(null);

    const openLeaveDetail = useCallback(async (id: number) => {
        try {
            const response = await fetch(route('dashboard.operator.leave-history.show', id), {
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                credentials: 'same-origin',
            });

            if (!response.ok) {
                throw new Error('request failed');
            }

            const payload = (await response.json()) as { leaveRequest: LeaveRequestItem };
            setDetailLeave(payload.leaveRequest);
        } catch {
            toast.error('Gagal memuat detail pengajuan.');
        }
    }, []);

    useEffect(() => {
        setCalendar(initialCalendar);
    }, [initialCalendar]);

    const loadMonth = useCallback(
        async (month: string) => {
            setLoading(true);

            try {
                const response = await fetch(`${calendarEndpoint}?month=${encodeURIComponent(month)}`, {
                    headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                    credentials: 'same-origin',
                });

                if (!response.ok) {
                    throw new Error('request failed');
                }

                const payload = (await response.json()) as { calendar: DutyCalendarMonth };
                setCalendar(payload.calendar);
            } catch {
                toast.error('Gagal memuat kalender. Coba lagi.');
            } finally {
                setLoading(false);
            }
        },
        [calendarEndpoint],
    );

    const refresh = useCallback(() => {
        void loadMonth(calendar.month);
    }, [loadMonth, calendar.month]);

    useDutyRealtimeSubscriber(refresh);

    const weeks = useMemo(() => buildMonthMatrix(`${calendar.month}-01`), [calendar.month]);
    const dayByDate = useMemo(() => new Map(calendar.days.map((day) => [day.date, day])), [calendar.days]);
    const currentMonthPrefix = calendar.month;
    const detailDay = detailDate === null ? null : (dayByDate.get(detailDate) ?? null);

    const monthDays = calendar.days.filter((day) => day.date.startsWith(currentMonthPrefix));
    const agendaDays = monthDays.filter((day) => day.holiday !== null || day.duty !== null || day.my_leaves.length > 0);

    const goToMonth = (month: string) => {
        if (month === calendar.month || loading) {
            return;
        }

        void loadMonth(month);
    };

    return (
        <div className="space-y-4">
            <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                <div>
                    <h2 className="text-lg font-semibold capitalize">{calendar.label}</h2>
                    <p className="text-muted-foreground text-xs">Jadwal piket, hari libur, dan cuti Anda dalam satu bulan.</p>
                </div>
                <div className="flex flex-wrap items-center gap-2">
                    <Button
                        variant="outline"
                        size="icon"
                        onClick={() => goToMonth(addMonths(`${calendar.month}-01`, -1))}
                        disabled={loading}
                        aria-label="Bulan sebelumnya"
                    >
                        <ChevronLeft className="size-4" />
                    </Button>
                    <Button
                        variant="outline"
                        size="sm"
                        onClick={() => goToMonth(monthKey(todayDate))}
                        disabled={loading || calendar.month === monthKey(todayDate)}
                    >
                        Hari ini
                    </Button>
                    <Button
                        variant="outline"
                        size="icon"
                        onClick={() => goToMonth(addMonths(`${calendar.month}-01`, 1))}
                        disabled={loading}
                        aria-label="Bulan berikutnya"
                    >
                        <ChevronRight className="size-4" />
                    </Button>
                    <Button onClick={() => setLeaveDate(null)} className="sm:ml-2">
                        <CalendarPlus className="mr-1 size-4" /> Ajukan Cuti
                    </Button>
                </div>
            </div>

            <Card className={cn('overflow-hidden', loading && 'opacity-60')}>
                <CardContent className="p-0">
                    <div className="bg-muted/40 text-muted-foreground grid grid-cols-7 border-b text-[11px] font-medium">
                        {['Sen', 'Sel', 'Rab', 'Kam', 'Jum', 'Sab', 'Min'].map((label) => (
                            <div key={label} className="px-1 py-2 text-center">
                                {label}
                            </div>
                        ))}
                    </div>

                    <div className="grid grid-cols-7">
                        {weeks.flat().map((date) => {
                            const day = dayByDate.get(date);
                            const inMonth = date.startsWith(currentMonthPrefix);
                            const outside = !inMonth;
                            const isConflict = day?.duty?.is_conflict === true;
                            const isHoliday = day?.holiday !== null && day?.holiday !== undefined;
                            const isMine = day?.duty?.is_mine === true && !isConflict && !isHoliday;

                            return (
                                <div
                                    key={date}
                                    onClick={() => {
                                        if (!inMonth) {
                                            goToMonth(monthKey(date));
                                            return;
                                        }

                                        setDetailDate(date);
                                    }}
                                    onContextMenu={(event) => {
                                        event.preventDefault();
                                        setMenuDate(date);
                                    }}
                                    className={cn(
                                        'relative flex min-h-16 min-w-0 cursor-pointer flex-col gap-1 border-b border-l p-1.5 transition-colors first:border-l-0 sm:min-h-28 sm:p-2',
                                        isMine ? 'hover:bg-primary/90' : 'hover:bg-accent/40',
                                        outside && 'bg-muted/20 text-muted-foreground/60',
                                        !outside && isMine && 'border-primary/80 bg-primary text-primary-foreground shadow-sm',
                                        !outside && !isMine && isConflict && 'border-destructive/60 bg-destructive/10',
                                        !outside && !isMine && !isConflict && isHoliday && 'bg-destructive/5',
                                        !isMine && day?.is_weekend && 'bg-muted/40',
                                        day?.is_today &&
                                            (isMine ? 'ring-ring ring-offset-background ring-2 ring-offset-2' : 'ring-primary ring-2 ring-inset'),
                                    )}
                                >
                                    <div className="flex items-start justify-between gap-1">
                                        <span
                                            className={cn(
                                                'flex size-6 shrink-0 items-center justify-center rounded-full text-xs font-medium',
                                                isMine
                                                    ? 'bg-primary-foreground text-primary font-bold'
                                                    : day?.is_today && 'bg-primary text-primary-foreground',
                                            )}
                                        >
                                            {dayNumber(date)}
                                        </span>

                                        <DropdownMenu open={menuDate === date} onOpenChange={(open) => setMenuDate(open ? date : null)}>
                                            <DropdownMenuTrigger asChild>
                                                <button
                                                    type="button"
                                                    aria-label={`Menu tanggal ${formatDate(date)}`}
                                                    onClick={(event) => {
                                                        event.stopPropagation();
                                                        setMenuDate(date);
                                                    }}
                                                    className={cn(
                                                        '-mt-1 rounded p-0.5 opacity-70 transition-opacity hover:opacity-100 focus-visible:opacity-100',
                                                        isMine
                                                            ? 'text-primary-foreground/80 hover:bg-primary-foreground/15 hover:text-primary-foreground'
                                                            : 'text-muted-foreground hover:bg-accent hover:text-foreground',
                                                    )}
                                                >
                                                    <MoreHorizontal className="size-4" />
                                                </button>
                                            </DropdownMenuTrigger>
                                            <DropdownMenuContent align="end" className="w-64">
                                                <DropdownMenuItem onSelect={() => setLeaveDate(date)}>
                                                    <CalendarPlus className="mr-2 size-4" /> Ajukan cuti/izin pada tanggal ini
                                                </DropdownMenuItem>
                                                <DropdownMenuItem onSelect={() => setDetailDate(date)}>
                                                    {day?.is_today ? 'Lihat detail hari ini' : 'Lihat detail tanggal ini'}
                                                </DropdownMenuItem>
                                            </DropdownMenuContent>
                                        </DropdownMenu>
                                    </div>

                                    {day ? (
                                        <>
                                            <DayCellBadges day={day} onLeaveClick={(id) => void openLeaveDetail(id)} />
                                            <DayCellMobileMarkers day={day} />
                                        </>
                                    ) : null}
                                </div>
                            );
                        })}
                    </div>
                </CardContent>
            </Card>

            <div className="text-muted-foreground flex flex-wrap items-center gap-3 text-xs">
                <span className="flex items-center gap-1.5">
                    <span className="bg-primary text-primary-foreground ring-ring/40 flex size-4 items-center justify-center rounded-sm ring-2">
                        <BriefcaseBusiness className="size-2.5" aria-hidden />
                    </span>
                    Piket Anda
                </span>
                <span className="flex items-center gap-1.5">
                    <span className="bg-muted-foreground/35 size-2.5 rounded-full" /> Operator lain
                </span>
                <span className="flex items-center gap-1.5">
                    <span className="size-2.5 rounded-full bg-emerald-500" /> Cuti disetujui
                </span>
                <span className="flex items-center gap-1.5">
                    <span className="size-2.5 rounded-full bg-amber-500" /> Menunggu
                </span>
                <span className="flex items-center gap-1.5">
                    <span className="bg-destructive size-2.5 rounded-full" /> Libur / konflik
                </span>
                <span className="hidden sm:inline">Klik sel untuk detail, klik kanan atau tombol ⋯ untuk menu cepat.</span>
            </div>

            <Card className="lg:hidden">
                <CardHeader className="pb-2">
                    <CardTitle className="text-base">Agenda bulan ini</CardTitle>
                </CardHeader>
                <CardContent className="space-y-2">
                    {agendaDays.length === 0 ? (
                        <p className="text-muted-foreground text-sm">Belum ada agenda pada bulan ini.</p>
                    ) : (
                        agendaDays.map((day) => (
                            <div key={day.date} className="flex items-start justify-between gap-2 border-b pb-2 last:border-0 last:pb-0">
                                <div className="min-w-0">
                                    <p className="text-sm font-medium">
                                        {day.weekday}, {formatDate(day.date)}
                                    </p>
                                    {day.holiday ? <p className="text-destructive text-xs">{day.holiday.name}</p> : null}
                                    {day.duty ? (
                                        <div className="mt-1 flex flex-wrap items-center gap-1.5">
                                            {day.duty.is_mine ? (
                                                <Badge className="bg-primary text-primary-foreground gap-1">
                                                    <BriefcaseBusiness className="size-3" aria-hidden />
                                                    Piket Anda
                                                </Badge>
                                            ) : (
                                                <span className="text-muted-foreground text-xs">{day.duty.operator_name ?? 'Operator lain'}</span>
                                            )}
                                            {day.hours ? (
                                                <span
                                                    className={cn(
                                                        'flex items-center gap-1',
                                                        day.duty.is_mine ? 'text-sm font-semibold' : 'text-muted-foreground text-xs',
                                                    )}
                                                >
                                                    <Clock className="size-3.5" aria-hidden />
                                                    {day.hours.start}–{day.hours.end}
                                                </span>
                                            ) : null}
                                            {day.duty.is_conflict ? <Badge variant="destructive">Perlu pengganti</Badge> : null}
                                        </div>
                                    ) : null}
                                    {day.my_leaves.map((leave) => (
                                        <button key={leave.id} type="button" onClick={() => void openLeaveDetail(leave.id)} className="mt-1 mr-1">
                                            <Badge variant="outline" className={cn(leaveTone(leave.status), 'hover:underline')}>
                                                {leave.type_label} · {leave.status_label}
                                            </Badge>
                                        </button>
                                    ))}
                                </div>
                                <Button size="sm" variant="outline" onClick={() => setLeaveDate(day.date)}>
                                    Ajukan
                                </Button>
                            </div>
                        ))
                    )}
                </CardContent>
            </Card>

            <Dialog open={detailDay !== null} onOpenChange={(open) => !open && setDetailDate(null)}>
                <DialogContent className="sm:max-w-md">
                    <DialogHeader>
                        <DialogTitle className="capitalize">
                            {detailDay ? `${detailDay.weekday}, ${formatDate(detailDay.date, { month: 'long' })}` : ''}
                        </DialogTitle>
                        <DialogDescription>Ringkasan jadwal dan cuti pada tanggal ini.</DialogDescription>
                    </DialogHeader>

                    {detailDay ? (
                        <div className="space-y-3 text-sm">
                            {detailDay.holiday ? (
                                <p className="text-destructive flex items-center gap-2 font-medium">
                                    <TriangleAlert className="size-4" /> Hari libur: {detailDay.holiday.name} ({detailDay.holiday.type_label})
                                </p>
                            ) : null}

                            {detailDay.is_weekend ? (
                                <p className="text-muted-foreground">Akhir pekan — tidak ada jadwal piket.</p>
                            ) : detailDay.duty ? (
                                <div className="space-y-1">
                                    <p className="font-medium">
                                        {detailDay.duty.is_mine ? 'Anda bertugas' : (detailDay.duty.operator_name ?? 'Operator lain bertugas')}
                                    </p>
                                    {detailDay.hours ? (
                                        <p className="text-muted-foreground flex items-center gap-1 text-xs">
                                            <Clock className="size-3.5" /> {detailDay.hours.start}–{detailDay.hours.end}
                                        </p>
                                    ) : null}
                                    {detailDay.duty.is_conflict ? <Badge variant="destructive">{detailDay.duty.status_label}</Badge> : null}
                                </div>
                            ) : (
                                <p className="text-muted-foreground">Belum ada operator yang dijadwalkan.</p>
                            )}

                            {detailDay.my_leaves.length > 0 ? (
                                <div className="space-y-1">
                                    <p className="text-muted-foreground text-xs font-medium">Pengajuan Anda</p>
                                    {detailDay.my_leaves.map((leave) => (
                                        <div key={leave.id} className="flex flex-wrap items-center gap-2">
                                            <button
                                                type="button"
                                                onClick={() => void openLeaveDetail(leave.id)}
                                                className="cursor-pointer"
                                                title="Lihat detail pengajuan"
                                            >
                                                <Badge variant="outline" className={cn(leaveTone(leave.status), 'hover:underline')}>
                                                    {leave.type_label} · {leave.status_label}
                                                </Badge>
                                            </button>
                                            <span className="text-muted-foreground text-xs">
                                                {formatDate(leave.start_date)} – {formatDate(leave.end_date)}
                                            </span>
                                        </div>
                                    ))}
                                </div>
                            ) : null}
                        </div>
                    ) : null}

                    <DialogFooter className="gap-2">
                        <Button variant="outline" onClick={() => setDetailDate(null)}>
                            Tutup
                        </Button>
                        {detailDay && !detailDay.is_weekend && detailDay.holiday === null ? (
                            <Button
                                onClick={() => {
                                    setLeaveDate(detailDay.date);
                                    setDetailDate(null);
                                }}
                            >
                                <CalendarPlus className="mr-1 size-4" /> Ajukan cuti
                            </Button>
                        ) : null}
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <LeaveRequestDetailDialog
                leave={detailLeave}
                open={detailLeave !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setDetailLeave(null);
                    }
                }}
                onCancelled={refresh}
            />

            {leaveDate !== undefined ? (
                <LeaveRequestDialog
                    key={leaveDate ?? 'blank'}
                    open
                    onOpenChange={(open) => {
                        if (!open) {
                            setLeaveDate(undefined);
                        }
                    }}
                    leaveTypes={leaveTypes}
                    holidays={holidays}
                    workWeekdays={workWeekdays}
                    todayDate={todayDate}
                    initialDate={leaveDate}
                    onSubmitted={refresh}
                />
            ) : null}
        </div>
    );
}
