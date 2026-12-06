import { Button } from '@/components/ui/button';
import { Calendar } from '@/components/ui/calendar';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Popover, PopoverContent, PopoverTrigger } from '@/components/ui/popover';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Textarea } from '@/components/ui/textarea';
import { addDays, formatDate, isoWeekday, parseIsoDate, toIsoDate } from '@/lib/duty-date';
import { useForm } from '@inertiajs/react';
import { CalendarIcon } from 'lucide-react';
import { useMemo, useState } from 'react';
import { type DateRange } from 'react-day-picker';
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

    const [range, setRange] = useState<DateRange | undefined>(
        initialDate ? { from: parseIsoDate(initialDate), to: parseIsoDate(initialDate) } : undefined,
    );

    const startDate = form.data.start_date;
    const endDate = form.data.end_date || form.data.start_date;

    const effectiveWorkDays = useMemo(
        () => (startDate === '' ? 0 : countWorkDays(startDate, endDate, workWeekdays, holidays)),
        [startDate, endDate, workWeekdays, holidays],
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
            <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-lg">
                <DialogHeader>
                    <DialogTitle>Ajukan cuti/izin</DialogTitle>
                    <DialogDescription>
                        Pengajuan akan dikirim ke admin untuk disetujui. Status awal selalu menunggu.
                    </DialogDescription>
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
                        <Popover>
                            <PopoverTrigger asChild>
                                <Button type="button" variant="outline" className="w-full justify-start text-left font-normal">
                                    <CalendarIcon className="mr-2 size-4" />
                                    {range?.from
                                        ? `${formatDate(toIsoDate(range.from))}${range.to ? ` – ${formatDate(toIsoDate(range.to))}` : ''}`
                                        : 'Pilih rentang tanggal'}
                                </Button>
                            </PopoverTrigger>
                            <PopoverContent className="w-auto p-0" align="start">
                                <Calendar
                                    mode="range"
                                    selected={range}
                                    onSelect={(value) => {
                                        setRange(value);
                                        form.setData('start_date', value?.from ? toIsoDate(value.from) : '');
                                        form.setData('end_date', value?.to ? toIsoDate(value.to) : value?.from ? toIsoDate(value.from) : '');
                                        form.clearErrors('start_date', 'end_date');
                                    }}
                                    numberOfMonths={1}
                                />
                            </PopoverContent>
                        </Popover>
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
