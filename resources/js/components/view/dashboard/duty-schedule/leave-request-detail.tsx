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
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Separator } from '@/components/ui/separator';
import { formatDate } from '@/lib/duty-date';
import { type LeaveRequestItem } from '@/types/duty-schedule';
import { router } from '@inertiajs/react';
import { Loader2, Paperclip } from 'lucide-react';
import { useState } from 'react';
import { toast } from 'sonner';

export function leaveStatusBadgeClass(status: string): string {
    switch (status) {
        case 'approved':
            return 'border-transparent bg-emerald-600 text-white hover:bg-emerald-600';
        case 'pending':
            return 'border-transparent bg-amber-500 text-amber-950 hover:bg-amber-500';
        case 'rejected':
            return 'border-transparent bg-red-600 text-white hover:bg-red-600';
        default:
            return 'border-border bg-muted text-muted-foreground';
    }
}

function formatDateTime(value: string | null | undefined): string | null {
    if (!value) {
        return null;
    }

    const date = new Date(value);

    if (Number.isNaN(date.getTime())) {
        return null;
    }

    return date.toLocaleString('id-ID', {
        day: '2-digit',
        month: 'short',
        year: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
    });
}

interface LeaveRequestDetailDialogProps {
    leave: LeaveRequestItem | null;
    open: boolean;
    onOpenChange: (open: boolean) => void;
    onCancelled?: () => void;
}

/**
 * Dialog detail satu pengajuan cuti. Dipakai panel riwayat dan chip cuti di
 * kalender, sehingga keduanya menampilkan info yang sama dan bisa membatalkan
 * pengajuan `pending` lewat endpoint yang sudah ada.
 */
export default function LeaveRequestDetailDialog({ leave, open, onOpenChange, onCancelled }: LeaveRequestDetailDialogProps) {
    const [confirmOpen, setConfirmOpen] = useState(false);
    const [processing, setProcessing] = useState(false);

    const cancel = () => {
        if (leave === null) {
            return;
        }

        router.delete(route('dashboard.operator.leave-requests.cancel', leave.id), {
            preserveScroll: true,
            onStart: () => setProcessing(true),
            onFinish: () => setProcessing(false),
            onSuccess: () => {
                setConfirmOpen(false);
                onOpenChange(false);
                onCancelled?.();
            },
            onError: () => toast.error('Pengajuan tidak dapat dibatalkan.'),
        });
    };

    const submittedAt = formatDateTime(leave?.created_at);
    const reviewedAt = formatDateTime(leave?.reviewed_at);

    return (
        <>
            <Dialog open={open} onOpenChange={onOpenChange}>
                <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-lg">
                    <DialogHeader>
                        <DialogTitle className="flex flex-wrap items-center gap-2">
                            {leave?.type_label ?? 'Detail pengajuan'}
                            {leave ? <Badge className={leaveStatusBadgeClass(leave.status)}>{leave.status_label}</Badge> : null}
                        </DialogTitle>
                        <DialogDescription>Detail pengajuan cuti/izin Anda.</DialogDescription>
                    </DialogHeader>

                    {leave ? (
                        <div className="space-y-3 text-sm">
                            <div>
                                <p className="font-medium">
                                    {formatDate(leave.start_date)} – {formatDate(leave.end_date)}
                                </p>
                                <p className="text-muted-foreground text-xs">
                                    {leave.work_days ?? leave.days} hari kerja efektif
                                    {leave.days !== (leave.work_days ?? leave.days) ? ` (rentang ${leave.days} hari)` : ''}
                                </p>
                            </div>

                            <div>
                                <p className="text-muted-foreground text-xs font-medium">Alasan</p>
                                <p className="whitespace-pre-line">{leave.reason}</p>
                            </div>

                            {leave.attachment_url ? (
                                <a
                                    href={leave.attachment_url}
                                    className="text-primary flex items-center gap-1 text-xs underline-offset-2 hover:underline"
                                >
                                    <Paperclip className="size-3" /> Lihat lampiran
                                </a>
                            ) : null}

                            {leave.review_note ? (
                                <div className="bg-muted/60 rounded-md border p-2">
                                    <p className="text-muted-foreground text-xs font-medium">Catatan admin</p>
                                    <p className="whitespace-pre-line">{leave.review_note}</p>
                                </div>
                            ) : null}

                            <Separator />

                            <div className="text-muted-foreground space-y-1 text-xs">
                                {submittedAt ? <p>Diajukan: {submittedAt}</p> : null}
                                {reviewedAt ? (
                                    <p>
                                        Diputuskan: {reviewedAt}
                                        {leave.reviewer_name ? ` oleh ${leave.reviewer_name}` : ''}
                                    </p>
                                ) : null}
                            </div>
                        </div>
                    ) : null}

                    <DialogFooter className="gap-2">
                        <Button variant="outline" onClick={() => onOpenChange(false)}>
                            Tutup
                        </Button>
                        {leave?.status === 'pending' ? (
                            <Button variant="destructive" onClick={() => setConfirmOpen(true)} disabled={processing}>
                                {processing ? <Loader2 className="mr-1 size-4 animate-spin" /> : null}
                                Batalkan pengajuan
                            </Button>
                        ) : null}
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <AlertDialog open={confirmOpen} onOpenChange={setConfirmOpen}>
                <AlertDialogContent>
                    <AlertDialogHeader>
                        <AlertDialogTitle>Batalkan pengajuan?</AlertDialogTitle>
                        <AlertDialogDescription>
                            Pengajuan {leave?.type_label} pada {leave ? `${formatDate(leave.start_date)} – ${formatDate(leave.end_date)}` : ''} akan dibatalkan dan
                            tidak dapat dikembalikan.
                        </AlertDialogDescription>
                    </AlertDialogHeader>
                    <AlertDialogFooter>
                        <AlertDialogCancel disabled={processing}>Kembali</AlertDialogCancel>
                        <AlertDialogAction
                            onClick={(event) => {
                                event.preventDefault();
                                cancel();
                            }}
                            disabled={processing}
                            className="bg-destructive text-white hover:bg-destructive/90"
                        >
                            {processing ? <Loader2 className="mr-1 size-4 animate-spin" /> : null}
                            Batalkan
                        </AlertDialogAction>
                    </AlertDialogFooter>
                </AlertDialogContent>
            </AlertDialog>
        </>
    );
}
