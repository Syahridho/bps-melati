import {
    AlertDialog,
    AlertDialogAction,
    AlertDialogCancel,
    AlertDialogContent,
    AlertDialogDescription,
    AlertDialogFooter,
    AlertDialogTitle,
} from '@/components/ui/alert-dialog';
import { Avatar, AvatarFallback } from '@/components/ui/avatar';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { ScrollArea } from '@/components/ui/scroll-area';
import { Switch } from '@/components/ui/switch';
import { cn } from '@/lib/utils';
import { type RedistributionOperator, type RedistributionProgress, type RedistributionSettings } from '@/types/settings';
import { router, useForm } from '@inertiajs/react';
import { CheckCircle2, LoaderCircle, Shuffle, TriangleAlert, Users } from 'lucide-react';
import { useCallback, useEffect, useRef, useState } from 'react';
import { toast } from 'sonner';

interface RedistributeUnassignedCardProps {
    redistribution: RedistributionSettings;
}

const numberFormatter = new Intl.NumberFormat('id-ID');

function formatNumber(value: number | null | undefined): string {
    return numberFormatter.format(value ?? 0);
}

function initialsOf(name: string): string {
    return name
        .split(' ')
        .filter(Boolean)
        .slice(0, 2)
        .map((part) => part.charAt(0).toUpperCase())
        .join('');
}

function isOperatorEligible(operator: RedistributionOperator): boolean {
    return operator.is_active && operator.is_available;
}

export function RedistributeUnassignedCard({ redistribution }: RedistributeUnassignedCardProps) {
    const [dialogOpen, setDialogOpen] = useState(false);
    const [confirmOpen, setConfirmOpen] = useState(false);
    const [selectedIds, setSelectedIds] = useState<number[]>([]);
    const [unassignedCount, setUnassignedCount] = useState(redistribution.unassigned_count);
    const [progress, setProgress] = useState<RedistributionProgress | null>(redistribution.progress);
    const completionHandledRef = useRef(false);
    const failureHandledRef = useRef(false);

    const form = useForm<{ operator_ids: number[] }>({
        operator_ids: [],
    });

    const eligibleOperators = redistribution.operators.filter(isOperatorEligible);
    const isRunning = progress?.state === 'queued' || progress?.state === 'running';
    const estimatedPerOperator = selectedIds.length > 0 ? Math.floor(unassignedCount / selectedIds.length) : 0;
    const canSubmit = selectedIds.length > 0 && unassignedCount > 0 && !form.processing && !isRunning;

    const handleProgress = useCallback((next: RedistributionProgress) => {
        setProgress(next);

        if (next.unassigned_count !== undefined) {
            setUnassignedCount(next.unassigned_count);
        }

        if (next.state === 'completed' && !completionHandledRef.current) {
            completionHandledRef.current = true;

            const breakdown = next.per_operator
                .filter((operator) => operator.count > 0)
                .map((operator) => `${operator.name}: ${formatNumber(operator.count)}`)
                .join(' · ');

            toast.success(`${formatNumber(next.assigned)} laporan berhasil dibagi.`, {
                description: breakdown || 'Semua laporan tanpa PIC sudah memiliki penanggung jawab.',
                duration: 8000,
            });

            setDialogOpen(false);
            setSelectedIds([]);
            router.reload({ only: ['assignmentMode', 'redistribution'] });
        }

        if (next.state === 'failed' && !failureHandledRef.current) {
            failureHandledRef.current = true;

            toast.error('Pembagian laporan gagal', {
                description: next.message ?? 'Silakan coba lagi.',
            });
        }
    }, []);

    const pollStatus = useCallback(async () => {
        try {
            const response = await fetch(route('settings.assignment.redistribute.status'), {
                headers: { Accept: 'application/json' },
            });

            if (!response.ok) {
                return;
            }

            handleProgress((await response.json()) as RedistributionProgress);
        } catch {
            // Jaringan lambat/terputus: polling berikutnya akan mencoba lagi.
        }
    }, [handleProgress]);

    useEffect(() => {
        if (!isRunning) {
            return;
        }

        void pollStatus();
        const timer = window.setInterval(() => {
            void pollStatus();
        }, 1500);

        return () => window.clearInterval(timer);
    }, [isRunning, pollStatus]);

    const openDialog = () => {
        completionHandledRef.current = false;
        failureHandledRef.current = false;
        setSelectedIds(eligibleOperators.map((operator) => operator.id));
        setDialogOpen(true);
    };

    const toggleOperator = (operatorId: number, checked: boolean) => {
        setSelectedIds((current) =>
            checked ? [...current.filter((id) => id !== operatorId), operatorId] : current.filter((id) => id !== operatorId),
        );
    };

    const confirmSubmit = () => {
        form.transform(() => ({ operator_ids: selectedIds }));

        form.post(route('settings.assignment.redistribute'), {
            preserveScroll: true,
            onSuccess: () => {
                setConfirmOpen(false);
                completionHandledRef.current = false;
                failureHandledRef.current = false;
                setProgress({
                    state: 'queued',
                    total: unassignedCount,
                    processed: 0,
                    assigned: 0,
                    per_operator: [],
                    started_at: new Date().toISOString(),
                    finished_at: null,
                    message: null,
                });
                void pollStatus();
            },
            onError: (errors) => {
                setConfirmOpen(false);
                toast.error('Gagal membagi laporan', {
                    description: Object.values(errors)[0] ?? 'Periksa kembali operator yang dipilih.',
                });
            },
        });
    };

    const progressPercentage = progress?.total && progress.total > 0 ? Math.min(100, Math.round((progress.processed / progress.total) * 100)) : 0;

    return (
        <>
            <Card>
                <CardHeader>
                    <CardTitle className="flex items-center gap-2 text-lg font-semibold">
                        <Shuffle className="text-primary size-5" />
                        Bagi Laporan Tanpa PIC
                    </CardTitle>
                    <CardDescription>
                        Laporan lama yang masuk sebelum mode Round Robin aktif tidak punya PIC. Bagikan laporan aktif tersebut secara merata ke
                        operator pilihan Anda tanpa mengubah mode penugasan.
                    </CardDescription>
                </CardHeader>
                <CardContent className="space-y-4">
                    <div className="flex flex-wrap items-center gap-2 text-sm">
                        <Badge variant="outline" className="border-amber-500/30 bg-amber-500/10 text-amber-700 dark:text-amber-400">
                            {formatNumber(unassignedCount)} laporan tanpa PIC
                        </Badge>
                        <span className="text-muted-foreground">{eligibleOperators.length} operator aktif tersedia</span>
                    </div>

                    {isRunning && (
                        <div className="space-y-2 rounded-lg border p-3">
                            <div className="flex items-center justify-between text-xs">
                                <span className="flex items-center gap-2 font-medium">
                                    <LoaderCircle className="size-3.5 animate-spin" />
                                    Sedang membagi laporan…
                                </span>
                                <span className="text-muted-foreground">
                                    {formatNumber(progress?.processed)} / {formatNumber(progress?.total)}
                                </span>
                            </div>
                            <div className="bg-muted h-2 overflow-hidden rounded-full">
                                <div className="bg-primary h-full transition-all" style={{ width: `${progressPercentage}%` }} />
                            </div>
                        </div>
                    )}

                    <Button type="button" onClick={openDialog} disabled={unassignedCount === 0 || eligibleOperators.length === 0} className="gap-2">
                        <Users className="size-4" />
                        Bagi Laporan Tanpa PIC
                    </Button>

                    {unassignedCount === 0 && <p className="text-muted-foreground text-xs">Semua laporan aktif sudah memiliki PIC.</p>}
                </CardContent>
            </Card>

            <Dialog open={dialogOpen} onOpenChange={setDialogOpen}>
                <DialogContent className="max-w-xl">
                    <DialogHeader>
                        <DialogTitle className="flex items-center gap-2">
                            <Shuffle className="text-primary size-5" />
                            Bagi Laporan Tanpa PIC
                        </DialogTitle>
                        <DialogDescription>
                            Pilih operator penerima. Laporan dibagi bergiliran sesuai urutan daftar di bawah, dan status aktif operator tidak diubah.
                        </DialogDescription>
                    </DialogHeader>

                    <div className="space-y-3">
                        <div className="bg-muted/40 flex flex-wrap items-center justify-between gap-2 rounded-lg border px-3 py-2 text-sm">
                            <span>
                                <strong>{formatNumber(unassignedCount)}</strong> laporan tanpa PIC
                            </span>
                            <span className="text-muted-foreground">{selectedIds.length} operator dipilih</span>
                        </div>

                        <div className="flex items-center justify-between">
                            <p className="text-sm font-medium">Operator penerima</p>
                            <div className="flex gap-1">
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="sm"
                                    className="h-7 text-xs"
                                    onClick={() => setSelectedIds(eligibleOperators.map((operator) => operator.id))}
                                    disabled={isRunning || form.processing}
                                >
                                    Pilih Semua
                                </Button>
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="sm"
                                    className="h-7 text-xs"
                                    onClick={() => setSelectedIds([])}
                                    disabled={isRunning || form.processing}
                                >
                                    Nonaktifkan Semua
                                </Button>
                            </div>
                        </div>

                        <ScrollArea className="h-64 rounded-lg border">
                            <div className="divide-y">
                                {redistribution.operators.map((operator) => {
                                    const eligible = isOperatorEligible(operator);
                                    const checked = eligible && selectedIds.includes(operator.id);

                                    return (
                                        <div key={operator.id} className="flex items-center gap-3 px-3 py-2.5">
                                            <Avatar className="size-8">
                                                <AvatarFallback className="text-[11px]">{initialsOf(operator.name)}</AvatarFallback>
                                            </Avatar>
                                            <div className="min-w-0 flex-1">
                                                <p className="truncate text-sm font-medium">{operator.name}</p>
                                                {!eligible && (
                                                    <p className="text-muted-foreground text-xs">
                                                        {!operator.is_active ? 'Nonaktif' : 'Tidak tersedia'} — tidak dapat menerima laporan
                                                    </p>
                                                )}
                                            </div>
                                            {!operator.is_active && (
                                                <Badge variant="outline" className="text-muted-foreground text-[10px]">
                                                    Nonaktif
                                                </Badge>
                                            )}
                                            <Switch
                                                checked={checked}
                                                onCheckedChange={(value) => toggleOperator(operator.id, value)}
                                                disabled={!eligible || isRunning || form.processing}
                                                aria-label={`Pilih ${operator.name}`}
                                            />
                                        </div>
                                    );
                                })}
                            </div>
                        </ScrollArea>

                        <p className={cn('text-sm', selectedIds.length > 0 ? 'text-foreground' : 'text-destructive')}>
                            {selectedIds.length > 0 ? (
                                <>
                                    {formatNumber(unassignedCount)} laporan akan dibagi ke {selectedIds.length} operator (±
                                    {formatNumber(estimatedPerOperator)} laporan per operator)
                                </>
                            ) : (
                                'Pilih minimal satu operator untuk melanjutkan.'
                            )}
                        </p>

                        {form.errors.operator_ids && <p className="text-destructive text-xs">{form.errors.operator_ids}</p>}
                    </div>

                    <DialogFooter>
                        <Button type="button" variant="outline" onClick={() => setDialogOpen(false)} disabled={form.processing}>
                            Batal
                        </Button>
                        <Button type="button" onClick={() => setConfirmOpen(true)} disabled={!canSubmit} className="gap-2">
                            {form.processing && <LoaderCircle className="size-4 animate-spin" />}
                            Bagi Sekarang
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <AlertDialog open={confirmOpen} onOpenChange={setConfirmOpen}>
                <AlertDialogContent className="sm:max-w-md">
                    <div className="flex flex-col items-center gap-4 text-center">
                        <div className="flex size-12 items-center justify-center rounded-full bg-amber-500/15">
                            <TriangleAlert className="size-6 text-amber-600 dark:text-amber-400" aria-hidden="true" />
                        </div>

                        <AlertDialogTitle className="text-lg font-semibold">Bagikan laporan sekarang?</AlertDialogTitle>

                        <AlertDialogDescription asChild>
                            <div className="w-full space-y-3 text-sm">
                                <div className="bg-muted/60 grid grid-cols-2 divide-x rounded-lg border py-3">
                                    <div className="px-4">
                                        <p className="text-foreground text-2xl leading-none font-semibold">{formatNumber(unassignedCount)}</p>
                                        <p className="text-muted-foreground mt-1.5 text-xs">laporan tanpa PIC</p>
                                    </div>
                                    <div className="px-4">
                                        <p className="text-foreground text-2xl leading-none font-semibold">{selectedIds.length}</p>
                                        <p className="text-muted-foreground mt-1.5 text-xs">operator terpilih</p>
                                    </div>
                                </div>

                                <p className="text-foreground">
                                    Laporan akan dibagikan <span className="font-medium">bergiliran</span> ke operator terpilih.
                                </p>
                                <p className="text-muted-foreground">
                                    PIC yang sudah ada dan laporan selesai tidak akan berubah. Tindakan ini tercatat di Audit Log.
                                </p>
                            </div>
                        </AlertDialogDescription>
                    </div>

                    <AlertDialogFooter className="mt-2 grid grid-cols-2 gap-2 sm:flex sm:justify-end">
                        <AlertDialogCancel disabled={form.processing} className="mt-0">
                            Batal
                        </AlertDialogCancel>
                        <AlertDialogAction
                            onClick={(event) => {
                                event.preventDefault();
                                confirmSubmit();
                            }}
                            disabled={form.processing}
                            className="gap-2"
                        >
                            {form.processing ? <LoaderCircle className="size-4 animate-spin" /> : <CheckCircle2 className="size-4" />}
                            {form.processing ? 'Membagikan…' : 'Ya, Bagi Sekarang'}
                        </AlertDialogAction>
                    </AlertDialogFooter>
                </AlertDialogContent>
            </AlertDialog>
        </>
    );
}
