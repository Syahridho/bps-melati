<?php

namespace App\Console\Commands;

use App\Services\Social\QueueHealthService;
use Illuminate\Console\Command;

class QueueHeartbeat extends Command
{
    protected $signature = 'queue:heartbeat';

    protected $description = 'Tulis heartbeat worker antrean untuk halaman kesehatan queue admin.';

    public function handle(QueueHealthService $health): int
    {
        $health->touchHeartbeat();

        $this->info('Heartbeat antrean diperbarui.');

        return self::SUCCESS;
    }
}
