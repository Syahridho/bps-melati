<?php

namespace App\Jobs;

use App\Actions\RedistributeUnassignedReports;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Throwable;

/**
 * Menjalankan pembagian laporan tanpa PIC di queue agar request admin tidak
 * menunggu puluhan ribu baris selesai diproses. Progres disimpan di cache dan
 * dibaca halaman Pengaturan lewat endpoint status.
 */
class RedistributeUnassignedReportsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const PROGRESS_KEY = 'redistribute-unassigned-reports:progress';

    public const LOCK_KEY = 'redistribute-unassigned-reports';

    public const PROGRESS_TTL = 3600;

    public int $tries = 1;

    public int $timeout = 3600;

    public bool $failOnTimeout = true;

    /**
     * @param  list<int>  $operatorIds
     */
    public function __construct(
        public array $operatorIds,
        public int $actorId,
    ) {
        $this->onQueue('default');
    }

    public function handle(RedistributeUnassignedReports $action): void
    {
        $lock = Cache::lock(self::LOCK_KEY, $this->timeout);

        if (! $lock->get()) {
            $this->writeProgress([
                'state' => 'failed',
                'message' => 'Proses pembagian laporan lain sedang berjalan.',
            ]);

            return;
        }

        try {
            $actor = User::find($this->actorId);

            if ($actor === null) {
                throw new RuntimeException('Admin yang memulai pembagian tidak ditemukan.');
            }

            $total = $action->eligibleCount();

            $this->writeProgress([
                'state' => 'running',
                'total' => $total,
                'processed' => 0,
                'assigned' => 0,
                'per_operator' => [],
                'started_at' => now()->toIso8601String(),
                'finished_at' => null,
                'message' => null,
            ]);

            $result = $action->handle(
                $this->operatorIds,
                $actor,
                function (int $processed, int $total): void {
                    $this->writeProgress([
                        'state' => 'running',
                        'total' => $total,
                        'processed' => $processed,
                    ]);
                },
            );

            $this->writeProgress([
                'state' => 'completed',
                'total' => $result['total'],
                'processed' => $result['assigned'],
                'assigned' => $result['assigned'],
                'per_operator' => $result['per_operator'],
                'finished_at' => now()->toIso8601String(),
                'message' => null,
            ]);
        } catch (Throwable $exception) {
            report($exception);

            $this->writeProgress([
                'state' => 'failed',
                'finished_at' => now()->toIso8601String(),
                'message' => 'Pembagian laporan gagal: '.$exception->getMessage(),
            ]);

            throw $exception;
        } finally {
            $lock->release();
        }
    }

    public function failed(?Throwable $exception): void
    {
        $current = (array) Cache::get(self::PROGRESS_KEY, []);

        if (($current['state'] ?? null) !== 'failed') {
            $this->writeProgress([
                'state' => 'failed',
                'finished_at' => now()->toIso8601String(),
                'message' => $exception !== null
                    ? 'Pembagian laporan gagal: '.$exception->getMessage()
                    : 'Pembagian laporan gagal.',
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function writeProgress(array $attributes): void
    {
        $current = (array) Cache::get(self::PROGRESS_KEY, []);

        Cache::put(
            self::PROGRESS_KEY,
            array_merge([
                'state' => 'queued',
                'total' => null,
                'processed' => 0,
                'assigned' => 0,
                'per_operator' => [],
                'started_at' => null,
                'finished_at' => null,
                'message' => null,
            ], $current, $attributes),
            self::PROGRESS_TTL,
        );
    }
}
