import { Button } from '@/components/ui/button';
import { type DeliveryHealth } from '@/types';
import { Link } from '@inertiajs/react';
import { AlertTriangle, ArrowRight } from 'lucide-react';

export function DeliveryHealthBanner({ health }: { health?: DeliveryHealth | null }) {
    if (!health) {
        return null;
    }

    const workerDown = health.heartbeat_at !== null && !health.worker_active;

    if (!workerDown && health.affected === 0) {
        return null;
    }

    const details: string[] = [];

    if (health.affected > 0) {
        details.push(`${health.affected} tanggapan macet atau gagal dikirim.`);
    }

    if (workerDown) {
        details.push('Queue worker tampaknya tidak aktif.');
    }

    if (health.pending_jobs > 0) {
        details.push(`${health.pending_jobs} job menunggu di antrean.`);
    }

    return (
        <div
            role="alert"
            className="flex flex-col gap-3 rounded-lg border border-amber-500/40 bg-amber-500/10 px-4 py-3 text-sm text-amber-900 sm:flex-row sm:items-center sm:justify-between dark:text-amber-200"
        >
            <div className="flex items-start gap-2">
                <AlertTriangle className="mt-0.5 size-4 shrink-0" />
                <div>
                    <p className="font-medium">Pengiriman balasan tertunda. Jalankan queue worker.</p>
                    <p className="text-xs opacity-90">{details.join(' ')}</p>
                </div>
            </div>

            {health.affected > 0 ? (
                <Button asChild size="sm" variant="outline" className="bg-background w-full shrink-0 gap-1.5 text-xs sm:w-auto">
                    <Link href={health.url}>
                        Lihat tanggapan terdampak
                        <ArrowRight className="size-3" />
                    </Link>
                </Button>
            ) : null}
        </div>
    );
}
