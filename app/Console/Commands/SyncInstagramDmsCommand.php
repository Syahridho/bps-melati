<?php

namespace App\Console\Commands;

use App\Services\Social\InstagramDmSyncService;
use App\Support\WibDate;
use Illuminate\Console\Command;

class SyncInstagramDmsCommand extends Command
{
    protected $signature = 'instagram:sync-dms
        {--since= : Ambil DM setelah waktu ini (ISO 8601 atau YYYY-MM-DD)}
        {--dry-run : Simulasi tanpa menyimpan perubahan ke database}';

    protected $description = 'Sinkronkan cadangan DM Instagram lewat endpoint conversations Graph API.';

    public function handle(InstagramDmSyncService $syncService): int
    {
        $sinceRaw = $this->option('since');
        $since = is_string($sinceRaw) && trim($sinceRaw) !== '' ? WibDate::parse($sinceRaw) : null;
        $dryRun = (bool) $this->option('dry-run');

        $result = $syncService->sync($since, $dryRun);

        if (! $result['ok']) {
            $this->error($result['error'] ?? 'Sinkronisasi Instagram DM gagal.');

            return self::FAILURE;
        }

        $prefix = $dryRun ? '[DRY-RUN] ' : '';
        $this->info("{$prefix}Instagram DM selesai: fetched={$result['fetched']}, created={$result['created']}, appended={$result['appended']}, reopened={$result['reopened']}, echo={$result['echo']}, skipped={$result['skipped']}.");

        return self::SUCCESS;
    }
}
