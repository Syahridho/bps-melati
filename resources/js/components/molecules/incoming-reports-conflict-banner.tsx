import { type ReplyConflict } from '@/types/incoming-reports';
import { AlertTriangle } from 'lucide-react';

interface ConflictBannerProps {
    conflict: ReplyConflict;
    /** Dipakai untuk mengarahkan pengguna langsung ke aksi lanjutan (ubah jenis balasan). */
    onUseSubstantif?: () => void;
    /** Dipakai untuk mengonfirmasi pengiriman ulang pada balasan ganda Instagram. */
    onConfirmDuplicate?: () => void;
}

/**
 * Banner 409: orang lain sudah memberi Respon Awal lebih dulu atau balasan ganda terdeteksi.
 * Draft pengguna sengaja tidak dihapus — hanya jenis tanggapan atau konfirmasi yang disiapkan ulang.
 */
export function IncomingReportsConflictBanner({ conflict, onUseSubstantif, onConfirmDuplicate }: ConflictBannerProps) {
    const respondedAt = conflict.responded_at
        ? new Date(conflict.responded_at).toLocaleString('id-ID', { dateStyle: 'long', timeStyle: 'short' })
        : null;

    return (
        <div className="rounded-lg border border-amber-500/30 bg-amber-500/10 px-4 py-3 text-sm text-amber-700 dark:text-amber-400">
            <div className="flex items-start gap-2">
                <AlertTriangle className="mt-0.5 size-4 shrink-0" />
                <div className="space-y-1">
                    <p className="font-medium">{conflict.message}</p>
                    {conflict.responded_by && respondedAt && (
                        <p className="text-xs opacity-80">
                            {conflict.responded_by} — {respondedAt}
                        </p>
                    )}
                    {conflict.code === 'duplicate_social_reply' && onConfirmDuplicate ? (
                        <button
                            type="button"
                            onClick={onConfirmDuplicate}
                            className="text-xs font-semibold underline underline-offset-2 hover:no-underline"
                        >
                            Tetap kirim?
                        </button>
                    ) : onUseSubstantif ? (
                        <button
                            type="button"
                            onClick={onUseSubstantif}
                            className="text-xs font-semibold underline underline-offset-2 hover:no-underline"
                        >
                            Lanjutkan sebagai Respon Substantif
                        </button>
                    ) : null}
                </div>
            </div>
        </div>
    );
}

export { IncomingReportsConflictBanner as ConflictBanner };
