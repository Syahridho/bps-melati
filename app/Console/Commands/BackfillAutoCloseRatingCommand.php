<?php

namespace App\Console\Commands;

use App\Actions\AutoCloseTickets;
use App\Models\Ticket;
use App\Services\TicketCacheInvalidator;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Mengisi rating 5 otomatis untuk tiket yang SUDAH ditutup otomatis sebelum
 * fitur rating otomatis ada dan belum memiliki rating.
 *
 * Aman dijalankan berulang: hanya tiket berstatus selesai dengan
 * closed_reason = auto_close dan rating NULL yang disentuh.
 */
class BackfillAutoCloseRatingCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'tickets:backfill-auto-close-rating
        {--dry-run : Tampilkan jumlah tiket yang akan diubah tanpa menulis data (perilaku default)}
        {--force : Jalankan perubahan. Tanpa flag ini command hanya simulasi}';

    /**
     * @var string
     */
    protected $description = 'Isi rating 5 otomatis (komentar kosong) untuk tiket auto close lama yang belum berating.';

    public function handle(): int
    {
        $force = (bool) $this->option('force');
        $rating = (int) config('auto_close.rating', 5);

        $candidates = $this->candidateQuery()->count();

        if (! $force) {
            $this->info(sprintf(
                'DRY RUN — %d tiket auto close tanpa rating akan diberi rating %d.',
                $candidates,
                $rating,
            ));
            $this->comment('Jalankan ulang dengan --force untuk benar-benar mengubah data.');

            Log::info('Backfill rating auto close (dry run).', [
                'candidates' => $candidates,
                'rating' => $rating,
            ]);

            return self::SUCCESS;
        }

        if ($candidates === 0) {
            $this->info('Tidak ada tiket auto close tanpa rating yang perlu diisi.');

            Log::info('Backfill rating auto close selesai tanpa perubahan.', ['updated' => 0]);

            return self::SUCCESS;
        }

        $updatedTotal = 0;

        $this->candidateQuery()->chunkById(200, function ($tickets) use (&$updatedTotal, $rating): void {
            $updatedIds = DB::transaction(function () use ($tickets, $rating): array {
                $ids = [];

                foreach ($tickets as $ticket) {
                    $updated = Ticket::query()
                        ->whereKey($ticket->id)
                        ->where('status', 'selesai')
                        ->where('closed_reason', AutoCloseTickets::CLOSED_REASON)
                        ->whereNull('rating')
                        ->update([
                            'rating' => $rating,
                            'rating_comment' => null,
                            'rated_at' => $ticket->completed_at ?? now(),
                            'rating_source' => AutoCloseTickets::RATING_SOURCE_AUTO,
                        ]);

                    if ($updated === 1) {
                        $ids[] = (int) $ticket->id;
                    }
                }

                return $ids;
            });

            if ($updatedIds !== []) {
                $invalidator = app(TicketCacheInvalidator::class);

                foreach ($updatedIds as $ticketId) {
                    $ticket = Ticket::query()->find($ticketId);

                    if ($ticket !== null) {
                        $invalidator->invalidateTicket($ticket);
                    }
                }
            }

            $updatedTotal += count($updatedIds);

            $this->line(sprintf('  %d tiket diperbarui pada chunk ini.', count($updatedIds)));
        });

        $this->info(sprintf('Backfill selesai: %d tiket diberi rating %d otomatis.', $updatedTotal, $rating));

        Log::info('Backfill rating auto close selesai.', [
            'updated' => $updatedTotal,
            'candidates' => $candidates,
            'rating' => $rating,
        ]);

        return self::SUCCESS;
    }

    /**
     * @return Builder<Ticket>
     */
    private function candidateQuery(): Builder
    {
        return Ticket::query()
            ->where('status', 'selesai')
            ->where('closed_reason', AutoCloseTickets::CLOSED_REASON)
            ->whereNull('rating');
    }
}
