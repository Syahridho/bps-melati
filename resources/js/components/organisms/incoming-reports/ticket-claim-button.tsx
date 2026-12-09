import {
    AlertDialog,
    AlertDialogAction,
    AlertDialogCancel,
    AlertDialogContent,
    AlertDialogDescription,
    AlertDialogFooter,
    AlertDialogHeader,
    AlertDialogTitle,
    AlertDialogTrigger,
} from '@/components/ui/alert-dialog';
import { Button } from '@/components/ui/button';
import { router } from '@inertiajs/react';
import { Hand, LoaderCircle } from 'lucide-react';
import { useRef, useState } from 'react';
import { toast } from 'sonner';

interface TicketClaimButtonProps {
    ticketId: number;
    disabled?: boolean;
    /** Versi ringkas untuk baris daftar Laporan Masuk. */
    compact?: boolean;
}

export function TicketClaimButton({ ticketId, disabled = false, compact = false }: TicketClaimButtonProps) {
    const [open, setOpen] = useState(false);
    const [processing, setProcessing] = useState(false);
    const submitting = useRef(false);

    const handleClaim = () => {
        if (submitting.current) {
            return;
        }

        submitting.current = true;
        setProcessing(true);

        router.post(
            route('dashboard.operator.incoming-reports.claim', { ticket: ticketId }),
            {},
            {
                preserveScroll: true,
                onSuccess: () => {
                    setOpen(false);
                    toast.success('Tiket berhasil diambil', {
                        description: 'Anda sekarang menjadi PIC laporan ini.',
                    });
                },
                onError: (errors) => {
                    setOpen(false);
                    toast.error('Tidak dapat mengambil tiket', {
                        description: Object.values(errors)[0] ?? 'Tiket mungkin sudah diambil operator lain.',
                    });
                },
                onFinish: () => {
                    submitting.current = false;
                    setProcessing(false);
                },
            },
        );
    };

    return (
        <AlertDialog open={open} onOpenChange={setOpen}>
            <AlertDialogTrigger asChild>
                <Button
                    type="button"
                    size={compact ? 'sm' : 'default'}
                    variant={compact ? 'outline' : 'default'}
                    disabled={disabled || processing}
                    className={compact ? 'h-7 gap-1 px-2 text-[11px]' : 'gap-2'}
                >
                    {processing ? <LoaderCircle className="size-3.5 animate-spin" /> : <Hand className={compact ? 'size-3' : 'size-4'} />}
                    Ambil Tiket
                </Button>
            </AlertDialogTrigger>

            <AlertDialogContent className="w-[calc(100%-2rem)] max-w-md">
                <AlertDialogHeader className="text-left">
                    <AlertDialogTitle className="flex items-center gap-2 text-left text-lg leading-snug">
                        <Hand className="text-primary size-5 shrink-0" />
                        <span>Ambil tiket ini?</span>
                    </AlertDialogTitle>
                </AlertDialogHeader>

                <AlertDialogDescription className="text-left leading-relaxed">
                    Anda akan menjadi PIC laporan ini dan laporan akan muncul di Laporan Saya. Selama belum diambil operator lain, tiket tetap
                    terbuka.
                </AlertDialogDescription>

                <AlertDialogFooter className="gap-2 pt-2 sm:gap-2">
                    <AlertDialogCancel disabled={processing}>Batal</AlertDialogCancel>
                    <AlertDialogAction
                        disabled={processing}
                        onClick={(event) => {
                            event.preventDefault();
                            handleClaim();
                        }}
                    >
                        {processing ? <LoaderCircle className="mr-1.5 size-4 animate-spin" /> : <Hand className="mr-1.5 size-4" />}
                        {processing ? 'Mengambil...' : 'Ya, ambil tiket'}
                    </AlertDialogAction>
                </AlertDialogFooter>
            </AlertDialogContent>
        </AlertDialog>
    );
}
