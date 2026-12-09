import {
    AlertDialog,
    AlertDialogAction,
    AlertDialogCancel,
    AlertDialogContent,
    AlertDialogDescription,
    AlertDialogFooter,
    AlertDialogHeader,
    AlertDialogTitle,
} from '@/components/ui/alert-dialog';
import { Avatar, AvatarFallback, AvatarImage } from '@/components/ui/avatar';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Textarea } from '@/components/ui/textarea';
import { Tooltip, TooltipContent, TooltipProvider, TooltipTrigger } from '@/components/ui/tooltip';
import { cn } from '@/lib/utils';
import { type DutyDay, type DutyOperator, type DutyWeek } from '@/types/duty-schedule';
import { CalendarDays, Clock, GripVertical, Lock, ShieldAlert, TriangleAlert, X } from 'lucide-react';
import { useState } from 'react';
import { toast } from 'sonner';

interface WeeklyBoardProps {
    week: DutyWeek;
    operators: DutyOperator[];
    processing: boolean;
    onAssign: (date: string, userId: number, confirmPending?: boolean) => void;
    onRemove: (date: string) => void;
    onEmergencyOverride?: (date: string, userId: number, reason: string) => void;
}

interface PendingAction {
    date: string;
    userId: number;
    title: string;
    description: string;
}

const LOCKED_TOOLTIP = 'Terkunci: hari ini/hari yang sudah lewat tidak bisa diubah';

function initials(name: string): string {
    return name
        .split(' ')
        .map((part) => part.charAt(0))
        .slice(0, 2)
        .join('')
        .toUpperCase();
}

function forbidReason(day: DutyDay, userId: number | null): string | null {
    if (day.is_locked) {
        return LOCKED_TOOLTIP;
    }

    if (!day.is_work_day) {
        return 'Akhir pekan — tidak ada jadwal piket.';
    }

    if (day.holiday !== null) {
        return `Hari libur: ${day.holiday.name}.`;
    }

    if (userId !== null) {
        const leave = day.approved_leaves.find((item) => item.user_id === userId);
        if (leave) {
            return `Operator sedang ${leave.type_label.toLowerCase()} (disetujui).`;
        }
    }

    return null;
}

export default function WeeklyBoard({ week, operators, processing, onAssign, onRemove, onEmergencyOverride }: WeeklyBoardProps) {
    const [draggingId, setDraggingId] = useState<number | null>(null);
    const [dragOverDate, setDragOverDate] = useState<string | null>(null);
    const [confirmAction, setConfirmAction] = useState<PendingAction | null>(null);
    const [overrideDay, setOverrideDay] = useState<DutyDay | null>(null);
    const [overrideOperatorId, setOverrideOperatorId] = useState<string>('');
    const [overrideReason, setOverrideReason] = useState<string>('');

    const operatorById = (id: number | null): DutyOperator | undefined => operators.find((operator) => operator.id === id);

    const askAssign = (day: DutyDay, userId: number) => {
        const reason = forbidReason(day, userId);
        if (reason !== null) {
            toast.error(reason);
            return;
        }

        const operator = operatorById(userId);
        const notes: string[] = [];

        if (day.schedule !== null && day.schedule.operator.id !== userId) {
            notes.push(`${day.schedule.operator.name} sudah terjadwal dan akan diganti.`);
        }

        if (day.pending_leaves.some((leave) => leave.user_id === userId)) {
            notes.push(`${operator?.name ?? 'Operator'} memiliki pengajuan yang masih menunggu persetujuan.`);
        }

        if (notes.length > 0) {
            setConfirmAction({
                date: day.date,
                userId,
                title: 'Konfirmasi jadwal',
                description: notes.join(' '),
            });
            return;
        }

        onAssign(day.date, userId);
    };

    const handleDrop = (event: React.DragEvent<HTMLDivElement>, day: DutyDay) => {
        event.preventDefault();
        setDragOverDate(null);

        const raw = event.dataTransfer.getData('text/plain');
        const userId = Number(raw);
        setDraggingId(null);

        if (day.is_locked) {
            toast.error(LOCKED_TOOLTIP);
            return;
        }

        if (!Number.isFinite(userId) || userId <= 0) {
            return;
        }

        askAssign(day, userId);
    };

    const openOverrideDialog = (day: DutyDay) => {
        setOverrideDay(day);
        setOverrideOperatorId('');
        setOverrideReason('');
    };

    const submitOverride = () => {
        if (!overrideDay || !onEmergencyOverride) {
            return;
        }
        const userId = Number(overrideOperatorId);
        const trimmed = overrideReason.trim();
        if (!Number.isFinite(userId) || userId <= 0) {
            toast.error('Pilih operator pengganti terlebih dahulu.');
            return;
        }
        if (trimmed.length < 10) {
            toast.error('Alasan penggantian darurat minimal 10 karakter.');
            return;
        }
        onEmergencyOverride(overrideDay.date, userId, trimmed);
        setOverrideDay(null);
    };

    return (
        <div className="space-y-4">
            <Card>
                <CardHeader className="pb-3">
                    <CardTitle className="flex items-center gap-2 text-base">
                        <GripVertical className="size-4" />
                        Panel Operator
                    </CardTitle>
                    <p className="text-muted-foreground text-xs">
                        Seret kartu operator ke kolom hari mendatang (besok dan seterusnya), atau gunakan pilihan operator di tiap hari.
                    </p>
                </CardHeader>
                <CardContent>
                    {operators.length === 0 ? (
                        <p className="text-muted-foreground text-sm">Belum ada operator aktif.</p>
                    ) : (
                        <div className="flex flex-wrap gap-2">
                            {operators.map((operator) => (
                                <div
                                    key={operator.id}
                                    draggable={!processing}
                                    onDragStart={(event) => {
                                        event.dataTransfer.setData('text/plain', String(operator.id));
                                        event.dataTransfer.effectAllowed = 'move';
                                        setDraggingId(operator.id);
                                    }}
                                    onDragEnd={() => {
                                        setDraggingId(null);
                                        setDragOverDate(null);
                                    }}
                                    className={cn(
                                        'bg-card flex cursor-grab items-center gap-2 rounded-md border px-3 py-2 text-sm shadow-xs select-none',
                                        draggingId === operator.id && 'opacity-50',
                                        processing && 'cursor-not-allowed opacity-60',
                                    )}
                                    title="Seret ke kolom hari yang dapat diedit"
                                >
                                    <Avatar className="size-6">
                                        {operator.avatar_url ? <AvatarImage src={operator.avatar_url} alt={operator.name} /> : null}
                                        <AvatarFallback className="text-[10px]">{initials(operator.name)}</AvatarFallback>
                                    </Avatar>
                                    <span className="max-w-40 truncate">{operator.name}</span>
                                </div>
                            ))}
                        </div>
                    )}
                </CardContent>
            </Card>

            <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4 xl:grid-cols-7">
                {week.days.map((day) => {
                    const isLocked = Boolean(day.is_locked);
                    const reason = forbidReason(day, draggingId);
                    const invalid = reason !== null;
                    const hasPending = day.pending_leaves.length > 0;
                    const isConflict = day.schedule?.status === 'conflict';

                    return (
                        <div
                            key={day.date}
                            onDragOver={(event) => {
                                if (!isLocked && day.is_work_day && !invalid) {
                                    event.preventDefault();
                                    event.dataTransfer.dropEffect = 'move';
                                } else {
                                    event.dataTransfer.dropEffect = 'none';
                                }
                                setDragOverDate(day.date);
                            }}
                            onDragLeave={() => setDragOverDate((current) => (current === day.date ? null : current))}
                            onDrop={(event) => handleDrop(event, day)}
                            className={cn(
                                'flex min-h-44 flex-col gap-3 rounded-lg border p-3 transition-colors',
                                isLocked && 'bg-muted/50',
                                isLocked && draggingId !== null && 'cursor-not-allowed',
                                day.is_weekend && !isLocked && 'bg-muted/40 text-muted-foreground',
                                day.is_today && 'ring-primary ring-2',
                                day.holiday !== null && 'border-destructive/60 bg-destructive/10',
                                isConflict && 'border-destructive/60 bg-destructive/10',
                                hasPending && day.holiday === null && !isConflict && 'border-amber-400 bg-amber-50 dark:bg-amber-950/30',
                                dragOverDate === day.date && draggingId !== null && (invalid ? 'ring-destructive ring-2' : 'ring-primary ring-2'),
                            )}
                        >
                            <div className="space-y-1">
                                <div className="flex items-center justify-between gap-1">
                                    <div className="flex items-center gap-1.5">
                                        <p className="text-sm font-semibold">{day.weekday}</p>
                                        {isLocked ? (
                                            <TooltipProvider>
                                                <Tooltip>
                                                    <TooltipTrigger asChild>
                                                        <span
                                                            className="text-muted-foreground inline-flex items-center"
                                                            aria-label={LOCKED_TOOLTIP}
                                                            title={LOCKED_TOOLTIP}
                                                        >
                                                            <Lock className="size-3.5" />
                                                        </span>
                                                    </TooltipTrigger>
                                                    <TooltipContent>
                                                        <p>{LOCKED_TOOLTIP}</p>
                                                    </TooltipContent>
                                                </Tooltip>
                                            </TooltipProvider>
                                        ) : null}
                                    </div>
                                    {day.is_today ? <Badge variant="secondary">Hari ini</Badge> : null}
                                </div>
                                <p className="text-muted-foreground text-xs">
                                    {new Date(`${day.date}T00:00:00`).toLocaleDateString('id-ID', {
                                        day: '2-digit',
                                        month: 'short',
                                        year: 'numeric',
                                    })}
                                </p>
                                {day.hours ? (
                                    <p className="text-muted-foreground flex items-center gap-1 text-xs">
                                        <Clock className="size-3" />
                                        {day.hours.start}–{day.hours.end}
                                    </p>
                                ) : (
                                    <p className="text-muted-foreground text-xs">Tidak ada jadwal</p>
                                )}
                            </div>

                            {day.holiday ? (
                                <div className="text-destructive flex items-start gap-1 text-xs font-medium">
                                    <TriangleAlert className="mt-0.5 size-3.5 shrink-0" />
                                    <span>
                                        {day.holiday.name} ({day.holiday.type_label})
                                    </span>
                                </div>
                            ) : null}

                            {day.schedule ? (
                                <div className="space-y-2">
                                    <div className="bg-background flex items-center gap-2 rounded-md border p-2">
                                        <Avatar className="size-7">
                                            {day.schedule.operator.avatar_url ? (
                                                <AvatarImage src={day.schedule.operator.avatar_url} alt={day.schedule.operator.name} />
                                            ) : null}
                                            <AvatarFallback className="text-[10px]">{initials(day.schedule.operator.name)}</AvatarFallback>
                                        </Avatar>
                                        <div className="min-w-0 flex-1">
                                            <p className="truncate text-sm font-medium">{day.schedule.operator.name}</p>
                                            {isConflict ? (
                                                <p className="text-destructive text-[11px] font-medium">Perlu pengganti</p>
                                            ) : null}
                                        </div>
                                        {!isLocked ? (
                                            <Button
                                                type="button"
                                                variant="ghost"
                                                size="icon"
                                                className="size-7"
                                                disabled={processing}
                                                onClick={() => onRemove(day.date)}
                                                aria-label={`Hapus jadwal ${day.weekday}`}
                                            >
                                                <X className="size-3.5" />
                                            </Button>
                                        ) : null}
                                    </div>
                                </div>
                            ) : day.is_work_day && day.holiday === null ? (
                                <p className="text-muted-foreground text-xs">Belum ada operator.</p>
                            ) : null}

                            {day.override ? (
                                <div className="rounded-md border border-amber-500/40 bg-amber-500/10 p-2 text-xs text-amber-800 dark:text-amber-300">
                                    <p className="font-medium">
                                        Diganti: {day.override.original_operator?.name ?? 'Kosong'} → {day.override.replacement_operator.name}
                                    </p>
                                    <p className="mt-0.5 opacity-90">({day.override.reason})</p>
                                </div>
                            ) : null}

                            {draggingId !== null && invalid ? (
                                <p className="text-destructive text-xs font-medium">{reason}</p>
                            ) : null}

                            {hasPending ? (
                                <p className="text-xs font-medium text-amber-700 dark:text-amber-400">
                                    Ada pengajuan menunggu persetujuan.
                                </p>
                            ) : null}

                            {day.is_work_day && day.holiday === null ? (
                                <div className="mt-auto space-y-2">
                                    {isLocked ? (
                                        <div
                                            className="bg-muted text-muted-foreground flex h-8 w-full cursor-not-allowed items-center justify-between rounded-md border px-2.5 text-xs"
                                            title={LOCKED_TOOLTIP}
                                        >
                                            <span className="truncate">
                                                {day.schedule ? day.schedule.operator.name : 'Terkunci (tidak dapat diubah)'}
                                            </span>
                                            <Lock className="size-3 shrink-0" />
                                        </div>
                                    ) : (
                                        <Select
                                            value={day.schedule ? String(day.schedule.operator.id) : ''}
                                            onValueChange={(value) => {
                                                const userId = Number(value);
                                                if (Number.isFinite(userId) && userId > 0) {
                                                    askAssign(day, userId);
                                                }
                                            }}
                                            disabled={processing}
                                        >
                                            <SelectTrigger className="h-8 w-full text-xs" aria-label={`Pilih operator ${day.weekday}`}>
                                                <SelectValue placeholder="Pilih operator" />
                                            </SelectTrigger>
                                            <SelectContent>
                                                {operators.map((operator) => (
                                                    <SelectItem key={operator.id} value={String(operator.id)}>
                                                        {operator.name}
                                                    </SelectItem>
                                                ))}
                                            </SelectContent>
                                        </Select>
                                    )}

                                    {day.can_emergency_override && onEmergencyOverride ? (
                                        <Button
                                            type="button"
                                            variant="outline"
                                            size="sm"
                                            className="h-7 w-full gap-1 border-amber-500/40 text-[11px] text-amber-700 hover:bg-amber-500/10 dark:text-amber-300"
                                            disabled={processing}
                                            onClick={() => openOverrideDialog(day)}
                                        >
                                            <ShieldAlert className="size-3" />
                                            Penggantian darurat
                                        </Button>
                                    ) : null}
                                </div>
                            ) : null}
                        </div>
                    );
                })}
            </div>

            <p className="text-muted-foreground flex items-center gap-1 text-xs">
                <CalendarDays className="size-3.5" />
                Sabtu dan Minggu nonaktif. Hari ini dan hari yang sudah lewat terkunci (read-only). Merah = libur/cuti/konflik, kuning = pengajuan
                menunggu, biru = hari ini.
            </p>

            <AlertDialog open={confirmAction !== null} onOpenChange={(open) => !open && setConfirmAction(null)}>
                <AlertDialogContent>
                    <AlertDialogHeader>
                        <AlertDialogTitle>{confirmAction?.title}</AlertDialogTitle>
                        <AlertDialogDescription>{confirmAction?.description}</AlertDialogDescription>
                    </AlertDialogHeader>
                    <AlertDialogFooter>
                        <AlertDialogCancel>Batal</AlertDialogCancel>
                        <AlertDialogAction
                            onClick={() => {
                                if (confirmAction) {
                                    onAssign(confirmAction.date, confirmAction.userId, true);
                                }
                                setConfirmAction(null);
                            }}
                        >
                            Lanjutkan
                        </AlertDialogAction>
                    </AlertDialogFooter>
                </AlertDialogContent>
            </AlertDialog>

            <Dialog open={overrideDay !== null} onOpenChange={(open) => !open && setOverrideDay(null)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Penggantian Darurat Hari Ini</DialogTitle>
                        <DialogDescription>
                            Jadwal asli ({overrideDay?.schedule?.operator.name ?? 'Kosong'}) tetap dipertahankan sebagai riwayat. Penggantian dicatat
                            terpisah dan masuk Audit Log.
                        </DialogDescription>
                    </DialogHeader>
                    <div className="space-y-4">
                        <div className="space-y-2">
                            <Label htmlFor="override-operator">Operator Pengganti</Label>
                            <Select value={overrideOperatorId} onValueChange={setOverrideOperatorId}>
                                <SelectTrigger id="override-operator">
                                    <SelectValue placeholder="Pilih operator pengganti" />
                                </SelectTrigger>
                                <SelectContent>
                                    {operators
                                        .filter((op) => op.id !== overrideDay?.schedule?.operator.id)
                                        .map((operator) => (
                                            <SelectItem key={operator.id} value={String(operator.id)}>
                                                {operator.name}
                                            </SelectItem>
                                        ))}
                                </SelectContent>
                            </Select>
                        </div>
                        <div className="space-y-2">
                            <Label htmlFor="override-reason">Alasan Penggantian (min. 10 karakter)</Label>
                            <Textarea
                                id="override-reason"
                                value={overrideReason}
                                onChange={(e) => setOverrideReason(e.target.value)}
                                placeholder="Contoh: Operator mendadak sakit demam tinggi sejak pagi hari."
                                rows={3}
                            />
                        </div>
                    </div>
                    <DialogFooter>
                        <Button type="button" variant="outline" onClick={() => setOverrideDay(null)}>
                            Batal
                        </Button>
                        <Button type="button" onClick={submitOverride} disabled={processing}>
                            Simpan Penggantian Darurat
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </div>
    );
}
