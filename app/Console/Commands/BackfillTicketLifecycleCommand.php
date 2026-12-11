<?php

namespace App\Console\Commands;

use App\Models\Ticket;
use Illuminate\Console\Command;

class BackfillTicketLifecycleCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'tickets:backfill-lifecycle {--execute : Terapkan perubahan ke database (default dry-run)}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Backfill first_completed_at dan has_been_completed pada tiket yang pernah selesai (idempoten).';

    public function handle(): int
    {
        $execute = (bool) $this->option('execute');

        $query = Ticket::query()
            ->where(function ($q): void {
                $q->where('status', 'selesai')
                    ->orWhereNotNull('completed_at');
            })
            ->where(function ($q): void {
                $q->whereNull('first_completed_at')
                    ->orWhere('has_been_completed', false);
            });

        $total = (clone $query)->count();
        $this->info(($execute ? '[EXECUTE]' : '[DRY-RUN]')." Tiket yang perlu dibackfill: {$total}");

        if ($total === 0 || ! $execute) {
            return self::SUCCESS;
        }

        $updated = 0;

        $query->chunkById(200, function ($tickets) use (&$updated): void {
            foreach ($tickets as $ticket) {
                $completedAt = $ticket->first_completed_at ?? $ticket->completed_at ?? $ticket->updated_at ?? now();

                Ticket::query()
                    ->whereKey($ticket->id)
                    ->update([
                        'first_completed_at' => $completedAt,
                        'has_been_completed' => true,
                    ]);

                $updated++;
            }
        });

        $this->info("Selesai backfill {$updated} tiket.");

        return self::SUCCESS;
    }
}
