<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\SplitsInstagramThreads;
use Illuminate\Console\Command;

class SplitMixedInstagramReportsCommand extends Command
{
    use SplitsInstagramThreads;

    protected $signature = 'social:split-mixed-instagram-reports
        {--dry-run : Tampilkan hasil tanpa menyimpan}';

    protected $description = 'Pecah laporan Instagram yang bubble-nya tercampur per komentar root.';

    public function handle(): int
    {
        return $this->handleSplit();
    }
}
