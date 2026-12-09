<?php

namespace App\Console\Commands;

use App\Models\CommentImportRun;
use App\Models\Ticket;
use Illuminate\Console\Command;

class BackfillImportRunStatsCommand extends Command
{
    protected $signature = 'social:backfill-import-run-stats';

    protected $description = 'Cocokkan tiket impor lama ke riwayat comment_import_runs dan isi snapshot klasifikasinya.';

    public function handle(): int
    {
        $runs = CommentImportRun::query()
            ->where('status', 'success')
            ->where('created', '>', 0)
            ->where('pengaduan_count', 0)
            ->where('aspirasi_count', 0)
            ->where('permintaan_informasi_count', 0)
            ->whereNotNull('started_at')
            ->whereNotNull('finished_at')
            ->orderBy('id')
            ->get();

        $matchedRuns = 0;

        foreach ($runs as $run) {
            $from = $run->started_at->copy()->subSeconds(5);
            $to = $run->finished_at->copy()->addSeconds(5);

            $ticketQuery = Ticket::query()
                ->whereNull('import_run_id')
                ->where('source_app', 'social_'.$run->platform)
                ->where('is_backfill', (bool) $run->is_backfill);

            if ($run->is_backfill && $run->since !== null && $run->until !== null) {
                $ticketQuery->whereBetween('external_occurred_at', [$run->since, $run->until]);
            } else {
                $ticketQuery->whereBetween('created_at', [$from, $to]);
            }

            $grouped = (clone $ticketQuery)
                ->selectRaw('classification, COUNT(*) as total')
                ->groupBy('classification')
                ->pluck('total', 'classification');

            $totalMatched = (int) $grouped->sum();
            if ($totalMatched === 0) {
                continue;
            }

            (clone $ticketQuery)->update(['import_run_id' => $run->id]);

            $run->update([
                'pengaduan_count' => (int) ($grouped['pengaduan'] ?? 0),
                'aspirasi_count' => (int) ($grouped['aspirasi'] ?? 0),
                'permintaan_informasi_count' => (int) ($grouped['permintaan_informasi'] ?? 0),
            ]);

            $matchedRuns++;
        }

        if ($matchedRuns > 0) {
            CommentImportRun::invalidateSummaryCache();
        }

        $this->info("Selesai mencocokkan {$matchedRuns} riwayat impor lama.");

        return self::SUCCESS;
    }
}
