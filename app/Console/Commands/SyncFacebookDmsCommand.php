<?php

namespace App\Console\Commands;

use App\Services\Social\FacebookDmSyncService;
use App\Support\WibDate;
use Illuminate\Console\Command;

class SyncFacebookDmsCommand extends Command
{
    protected $signature = 'facebook:sync-dms
        {--since= : Ambil pesan setelah waktu ISO-8601 tertentu}
        {--dry-run : Hanya hitung pesan tanpa menyimpan}';

    protected $description = 'Sinkronkan cadangan DM Facebook Messenger lewat endpoint conversations Graph API.';

    public function handle(FacebookDmSyncService $syncService): int
    {
        $sinceRaw = $this->option('since');
        $since = is_string($sinceRaw) && trim($sinceRaw) !== '' ? WibDate::parse($sinceRaw) : null;
        $dryRun = (bool) $this->option('dry-run');

        $result = $syncService->sync($since, $dryRun);

        if (! $result['ok']) {
            $this->error((string) ($result['error'] ?? 'Sinkronisasi Facebook DM gagal.'));

            return self::FAILURE;
        }

        $this->info(sprintf(
            'Facebook DM selesai: %d diambil, %d laporan baru, %d ditambahkan ke tiket lama, %d balasan akun resmi, %d dilewati.',
            $result['fetched'],
            $result['created'],
            $result['appended'],
            $result['echo'],
            $result['skipped'],
        ));

        return self::SUCCESS;
    }
}
