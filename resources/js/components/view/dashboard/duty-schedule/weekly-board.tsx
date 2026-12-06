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
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { cn } from '@/lib/utils';
import { type DutyDay, type DutyOperator, type DutyWeek } from '@/types/duty-schedule';
import { CalendarDays, Clock, GripVertical, TriangleAlert, X } from 'lucide-react';
import { useState } from 'react';
import { toast } from 'sonner';

interface WeeklyBoardProps {
    week: DutyWeek;
    operators: DutyOperator[];
    processing: boolean;
    onAssign: (date: string, userId: number, confirmPending?: boolean) => void;
    onRemove: (date: string) => void;
}

interface PendingAction {
    date: string;
    userId: number;
    title: string;
    description: string;
}

function initials(name: string): string {
    return name
        .split(' ')
        .map((part) => part.charAt(0))
        .slice(0, 2)
        .join('')
        .toUpperCase();
}

function forbidReason(day: DutyDay, userId: number | null): string | null {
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

export default function WeeklyBoard({ week, operators, processing, onAssign, onRemove }: WeeklyBoardProps) {
    const [draggingId, setDraggingId] = useState<number | null>(null);
    const [dragOverDate, setDragOverDate] = useState<string | null>(null);
    const [confirmAction, setConfirmAction] = useState<PendingAction | null>(null);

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

        if (!Number.isFinite(userId) || userId <= 0) {
            return;
        }

        askAssign(day, userId);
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
                        Seret kartu operator ke kolom hari, atau gunakan pilihan operator di tiap hari untuk layar sentuh.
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
                                    title="Seret ke kolom hari"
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
                    const reason = forbidReason(day, draggingId);
                    const invalid = reason !== null;
                    const hasPending = day.pending_leaves.length > 0;
                    const isConflict = day.schedule?.status === 'conflict';

                    return (
                        <div
                            key={day.date}
                            onDragOver={(event) => {
                                if (day.is_work_day && !invalid) {
                                    event.preventDefault();
                                }
                                setDragOverDate(day.date);
                            }}
                            onDragLeave={() => setDragOverDate((current) => (current === day.date ? null : current))}
                            onDrop={(event) => handleDrop(event, day)}
                            className={cn(
                                'flex min-h-44 flex-col gap-3 rounded-lg border p-3 transition-colors',
                                day.is_weekend && 'bg-muted/40 text-muted-foreground',
                                day.is_today && 'ring-primary ring-2',
                                day.holiday !== null && 'border-destructive/60 bg-destructive/10',
                                isConflict && 'border-destructive/60 bg-destructive/10',
                                hasPending && day.holiday === null && !isConflict && 'border-amber-400 bg-amber-50 dark:bg-amber-950/30',
                                dragOverDate === day.date && draggingId !== null && (invalid ? 'ring-destructive ring-2' : 'ring-primary ring-2'),
                            )}
                        >
                            <div className="space-y-1">
                                <div className="flex items-center justify-between gap-1">
                                    <p className="text-sm font-semibold">{day.weekday}</p>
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
                                    </div>
                                </div>
                            ) : day.is_work_day && day.holiday === null ? (
                                <p className="text-muted-foreground text-xs">Belum ada operator.</p>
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
                                <div className="mt-auto">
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
                                </div>
                            ) : null}
                        </div>
                    );
                })}
            </div>

            <p className="text-muted-foreground flex items-center gap-1 text-xs">
                <CalendarDays className="size-3.5" />
                Sabtu dan Minggu nonaktif. Merah = libur/cuti/konflik, kuning = pengajuan menunggu, biru = hari ini.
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
        </div>
    );
}
