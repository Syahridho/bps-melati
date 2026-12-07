import { Button } from '@/components/ui/button';
import { Calendar } from '@/components/ui/calendar';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Textarea } from '@/components/ui/textarea';
import { addDays, formatDate, isoWeekday, parseIsoDate, toIsoDate } from '@/lib/duty-date';
import { cn } from '@/lib/utils';
import { useForm } from '@inertiajs/react';
import { format } from 'date-fns';
import { id as idLocale } from 'date-fns/locale';
import { CalendarDays, CalendarIcon, ChevronDown, Info } from 'lucide-react';
import { useEffect, useMemo, useRef, useState } from 'react';
import { type DateRange, type Matcher } from 'react-day-picker';
import { toast } from 'sonner';

interface LeaveRequestDialogProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    leaveTypes: Record<string, string>;
    /** Peta tanggal libur (YYYY-MM-DD → nama) untuk hitung hari kerja efektif. */
    holidays: Record<string, string>;
    workWeekdays: number[];
    todayDate: string;
    /** Tanggal yang diklik pada kalender; terisi sebagai rentang satu hari. */
    initialDate?: string | null;
    onSubmitted?: () => void;
}

function countWorkDays(from: string, to: string, workWeekdays: number[], holidays: Record<string, string>): number {
    let cursor = from;
    let total = 0;

    while (cursor <= to) {
        if (workWeekdays.includes(isoWeekday(cursor)) && holidays[cursor] === undefined) {
            total += 1;
        }

        cursor = addDays(cursor, 1);
    }

    return total;
}

export default function LeaveRequestDialog({
    open,
    onOpenChange,
    leaveTypes,
    holidays,
    workWeekdays,
    todayDate,
    initialDate,
    onSubmitted,
}: LeaveRequestDialogProps) {
    const form = useForm<{
        type: string;
        start_date: string;
        end_date: string;
        reason: string;
        attachment: File | null;
    }>({
        type: Object.keys(leaveTypes)[0] ?? 'cuti',
        start_date: initialDate ?? '',
        end_date: initialDate ?? '',
        reason: '',
        attachment: null,
    });

    const initialRange = initialDate ? { from: parseIsoDate(initialDate), to: parseIsoDate(initialDate) } : undefined;

    const [range, setRange] = useState<DateRange | undefined>(initialRange);
    const [calendarOpen, setCalendarOpen] = useState(initialDate === null || initialDate === undefined);
    const [visibleMonth, setVisibleMonth] = useState<Date>(initialRange?.from ?? (initialDate ? parseIsoDate(initialDate) : parseIsoDate(todayDate)));
    const [isDesktop, setIsDesktop] = useState<boolean>(() => (typeof window !== 'undefined' ? window.innerWidth >= 640 : false));
    const triggerRef = useRef<HTMLButtonElement>(null);

    useEffect(() => {
        if (typeof window === 'undefined') return;
        const mql = window.matchMedia('(min-width: 640px)');
        const update = () => setIsDesktop(mql.matches);
        update();
        mql.addEventListener('change', update);
        return () => mql.removeEventListener('change', update);
    }, []);

    useEffect(() => {
        if (!open) return;

        const nextRange = initialDate ? { from: parseIsoDate(initialDate), to: parseIsoDate(initialDate) } : undefined;
        setRange(nextRange);
        setCalendarOpen(initialDate === null || initialDate === undefined);
        setVisibleMonth(nextRange?.from ?? parseIsoDate(todayDate));
        form.setData({
            type: form.data.type || Object.keys(leaveTypes)[0] || 'cuti',
            start_date: initialDate ?? '',
            end_date: initialDate ?? '',
            reason: form.data.reason,
            attachment: form.data.attachment,
        });
        form.clearErrors('start_date', 'end_date');
        // eslint-disable-next-line react-hooks/exhaustive-deps -- sinkronkan saat modal dibuka atau initialDate berubah
    }, [open, initialDate]);

    const startDate = form.data.start_date;
    const endDate = form.data.end_date || form.data.start_date;
    const isSick = form.data.type === 'sakit';

    const effectiveWorkDays = useMemo(
        () => (startDate === '' ? 0 : countWorkDays(startDate, endDate, workWeekdays, holidays)),
        [startDate, endDate, workWeekdays, holidays],
    );

    /**
     * Aturan nonaktif mengikuti validasi backend: akhir pekan/hari non-kerja,
     * hari libur, dan tanggal lampau (khusus Sakit boleh lampau).
     */
    const disabledDays = useMemo<Matcher[]>(
        () => [
            (date: Date) => {
                const iso = toIsoDate(date);

                if (!workWeekdays.includes(isoWeekday(iso))) {
                    return true;
                }

                if (holidays[iso] !== undefined) {
                    return true;
                }

                return iso < todayDate && !isSick;
            },
        ],
        [holidays, isSick, todayDate, workWeekdays],
    );

    const visibleMonthKey = `${visibleMonth.getFullYear()}-${String(visibleMonth.getMonth() + 1).padStart(2, '0')}`;
    const monthHolidays = useMemo(
        () =>
            Object.entries(holidays)
                .filter(([date]) => date.startsWith(visibleMonthKey))
                .sort(([a], [b]) => a.localeCompare(b)),
        [holidays, visibleMonthKey],
    );

    const startIssues: string[] = [];

    if (startDate !== '') {
        if (!workWeekdays.includes(isoWeekday(startDate))) {
            startIssues.push('Tanggal mulai harus hari kerja (Senin–Jumat).');
        }
        if (holidays[startDate] !== undefined) {
            startIssues.push(`Tanggal mulai tidak boleh hari libur: ${holidays[startDate]}.`);
        }
        if (startDate < todayDate && form.data.type !== 'sakit') {
            startIssues.push('Tanggal lampau hanya untuk pengajuan Sakit (lapor susulan).');
        }
    }

    const handleSelect = (value: DateRange | undefined) => {
        setRange(value);

        const nextStart = value?.from ? toIsoDate(value.from) : '';
        const nextEnd = value?.to ? toIsoDate(value.to) : nextStart;

        form.setData('start_date', nextStart);
        form.setData('end_date', nextEnd);
        form.clearErrors('start_date', 'end_date');
    };

    const selectSingleDay = () => {
        if (!range?.from) {
            return;
        }

        const iso = toIsoDate(range.from);
        setRange({ from: range.from, to: range.from });
        form.setData('start_date', iso);
        form.setData('end_date', iso);
        form.clearErrors('start_date', 'end_date');
    };

    const clearRange = () => {
        setRange(undefined);
        form.setData('start_date', '');
        form.setData('end_date', '');
        form.clearErrors('start_date', 'end_date');
    };

    const submit = (event: React.FormEvent) => {
        event.preventDefault();

        form.post(route('dashboard.operator.leave-requests.store'), {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => {
                form.reset();
                setRange(undefined);
                onOpenChange(false);
                onSubmitted?.();
            },
            onError: (errors) => {
                const first = Object.values(errors)[0];
                if (first) {
                    toast.error(first);
                }
            },
        });
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-2xl">
                <DialogHeader>
                    <DialogTitle>Ajukan cuti/izin</DialogTitle>
                    <DialogDescription>Pengajuan akan dikirim ke admin untuk disetujui. Status awal selalu menunggu.</DialogDescription>
                </DialogHeader>

                <form onSubmit={submit} className="space-y-3">
                    <div className="space-y-1.5">
                        <Label htmlFor="leave-type">Jenis pengajuan</Label>
                        <Select value={form.data.type} onValueChange={(value) => form.setData('type', value)}>
                            <SelectTrigger id="leave-type">
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                {Object.entries(leaveTypes).map(([value, label]) => (
                                    <SelectItem key={value} value={value}>
                                        {label}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                        {form.errors.type ? <p className="text-destructive text-xs">{form.errors.type}</p> : null}
                    </div>

                    <div className="space-y-1.5">
                        <Label>Rentang tanggal</Label>
                        <Button
                            ref={triggerRef}
                            type="button"
                            variant="outline"
                            className={cn('w-full justify-between text-left font-normal', !range?.from && 'text-muted-foreground')}
                            onClick={() => setCalendarOpen((previous) => !previous)}
                            aria-expanded={calendarOpen}
                            aria-controls="leave-calendar"
                        >
                            <span className="flex min-w-0 items-center gap-2">
                                <CalendarIcon className="size-4 shrink-0" />
                                <span className="truncate">
                                    {range?.from
                                        ? `${format(range.from, 'd MMM yyyy', { locale: idLocale })}${
                                              range.to && toIsoDate(range.to) !== toIsoDate(range.from)
                                                  ? ` - ${format(range.to, 'd MMM yyyy', { locale: idLocale })}`
                                                  : ''
                                          }`
                                        : 'Pilih rentang tanggal'}
                                </span>
                            </span>
                            <ChevronDown className={cn('size-4 shrink-0 transition-transform', calendarOpen && 'rotate-180')} />
                        </Button>

                        {calendarOpen ? (
                            <div
                                id="leave-calendar"
                                className="bg-popover rounded-md border p-2 shadow-sm"
                                onKeyDown={(event) => {
                                    if (event.key === 'Escape') {
                                        event.preventDefault();
                                        event.stopPropagation();
                                        setCalendarOpen(false);
                                        triggerRef.current?.focus();
                                    }
                                }}
                            >
                                <Calendar
                                    mode="range"
                                    locale={idLocale}
                                    weekStartsOn={1}
                                    defaultMonth={range?.from ?? visibleMonth}
                                    month={visibleMonth}
                                    onMonthChange={setVisibleMonth}
                                    selected={range}
                                    onSelect={handleSelect}
                                    numberOfMonths={isDesktop ? 2 : 1}
                                    disabled={disabledDays}
                                    className="mx-auto"
                                />

                                <div className="bg-muted/40 mt-2 space-y-1.5 rounded-md p-2 text-xs">
                                    <p className="text-muted-foreground flex items-start gap-1.5">
                                        <Info className="mt-0.5 size-3.5 shrink-0" />
                                        <span>
                                            Tanggal abu-abu tidak dapat dipilih: Sabtu/Minggu, hari libur, dan tanggal lampau
                                            {isSick ? ' (Sakit boleh tanggal lampau).' : ' (kecuali jenis Sakit).'}
                                        </span>
                                    </p>
                                    {monthHolidays.length > 0 ? (
                                        <ul className="text-muted-foreground space-y-0.5 pl-5">
                                            {monthHolidays.map(([date, name]) => (
                                                <li key={date}>
                                                    {formatDate(date)} — {name}
                                                </li>
                                            ))}
                                        </ul>
                                    ) : null}
                                </div>

                                <div className="mt-2 flex flex-wrap items-center justify-end gap-2">
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        size="sm"
                                        className="h-7 px-2 text-xs"
                                        onClick={selectSingleDay}
                                        disabled={!range?.from}
                                    >
                                        <CalendarDays className="mr-1 size-3.5" />
                                        Pilih 1 hari
                                    </Button>
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        size="sm"
                                        className="h-7 px-2 text-xs"
                                        onClick={clearRange}
                                        disabled={!range?.from}
                                    >
                                        Hapus pilihan
                                    </Button>
                                </div>
                            </div>
                        ) : null}

                        <p className="text-muted-foreground text-xs">
                            {startDate === '' ? 'Hari kerja efektif dihitung otomatis.' : `${effectiveWorkDays} hari kerja efektif.`}
                        </p>
                        {startIssues.map((issue) => (
                            <p key={issue} className="text-destructive text-xs">
                                {issue}
                            </p>
                        ))}
                        {form.errors.start_date ? <p className="text-destructive text-xs">{form.errors.start_date}</p> : null}
                        {form.errors.end_date ? <p className="text-destructive text-xs">{form.errors.end_date}</p> : null}
                    </div>

                    <div className="space-y-1.5">
                        <Label htmlFor="leave-reason">Alasan</Label>
                        <Textarea
                            id="leave-reason"
                            rows={4}
                            value={form.data.reason}
                            onChange={(event) => form.setData('reason', event.target.value)}
                            placeholder="Jelaskan alasan pengajuan…"
                        />
                        {form.errors.reason ? <p className="text-destructive text-xs">{form.errors.reason}</p> : null}
                    </div>

                    <div className="space-y-1.5">
                        <Label htmlFor="leave-attachment">Lampiran (opsional)</Label>
                        <Input
                            id="leave-attachment"
                            type="file"
                            accept=".pdf,.jpg,.jpeg,.png"
                            onChange={(event) => form.setData('attachment', event.target.files?.[0] ?? null)}
                        />
                        <p className="text-muted-foreground text-xs">PDF/JPG/PNG, maksimal 2 MB. Misalnya surat dokter.</p>
                        {form.errors.attachment ? <p className="text-destructive text-xs">{form.errors.attachment}</p> : null}
                    </div>

                    <DialogFooter className="gap-2">
                        <Button type="button" variant="outline" onClick={() => onOpenChange(false)} disabled={form.processing}>
                            Batal
                        </Button>
                        <Button type="submit" disabled={form.processing || startDate === '' || startIssues.length > 0}>
                            {form.processing ? 'Mengirim…' : 'Kirim Pengajuan'}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
