import { Button } from '@/components/ui/button';
import { Link } from '@inertiajs/react';

interface MyReportsEmptyStateProps {
    hasActiveFilters: boolean;
    assignmentMode: string;
    incomingHref: string;
    onResetFilters?: () => void;
}

export function MyReportsEmptyState({ hasActiveFilters, assignmentMode, incomingHref, onResetFilters }: MyReportsEmptyStateProps) {
    if (hasActiveFilters) {
        return (
            <div className="flex flex-col items-center gap-3">
                <p className="text-sm">Tidak ada laporan yang cocok dengan filter.</p>
                {onResetFilters ? (
                    <Button type="button" variant="outline" size="sm" onClick={onResetFilters}>
                        Reset filter
                    </Button>
                ) : null}
            </div>
        );
    }

    if (assignmentMode === 'free') {
        return (
            <>
                <p className="text-sm">Belum ada laporan yang Anda tangani.</p>
                <p className="max-w-md text-xs">
                    Pada mode keroyokan (free), laporan tidak memiliki penanggung jawab (PIC), sehingga daftar ini bisa kosong.
                </p>
            </>
        );
    }

    return (
        <>
            <p className="text-sm">Belum ada laporan yang Anda tangani.</p>
            <Link href={incomingHref} className="text-primary text-xs font-medium hover:underline">
                Ambil tiket di Laporan Masuk
            </Link>
        </>
    );
}
