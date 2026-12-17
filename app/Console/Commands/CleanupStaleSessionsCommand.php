<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Support\AuthLogger;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Membersihkan current_session_id milik sesi yang sudah tidak ada / basi.
 *
 * Dipanggil tiap menit sebagai jaring pengaman. Ambang waktu tetap menjadi
 * penentu utama; perintah ini hanya mencegah kolom pada user tidak pernah
 * bersih bila browser ditutup tanpa logout dan tidak ada login baru.
 */
class CleanupStaleSessionsCommand extends Command
{
    protected $signature = 'sessions:cleanup {--threshold= : Ambang menit sesi dianggap basi}';

    protected $description = 'Kosongkan current_session_id untuk sesi yang sudah basi atau berakhir.';

    public function handle(): int
    {
        $threshold = (int) ($this->option('threshold') ?: config('session_policy.active_threshold_minutes', 5));
        $cutoff = now()->subMinutes($threshold);

        $staleUsers = User::whereNotNull('current_session_id')
            ->where(function ($query) use ($cutoff) {
                $query->whereNull('last_activity_at')->orWhere('last_activity_at', '<=', $cutoff);
            })
            ->get(['id', 'current_session_id', 'last_activity_at']);

        if ($staleUsers->isNotEmpty()) {
            foreach ($staleUsers as $staleUser) {
                AuthLogger::markSessionEnded(
                    $staleUser,
                    $staleUser->current_session_id,
                    'expired',
                    $staleUser->last_activity_at ?? now(),
                );
            }

            User::whereIn('id', $staleUsers->pluck('id'))->update([
                'current_session_id' => null,
                'last_activity_at' => null,
                'updated_at' => now(),
            ]);
        }

        $this->info('Sesi basi dibersihkan: '.$staleUsers->count());

        Log::info('Pembersihan sesi basi.', ['count' => $staleUsers->count(), 'threshold_minutes' => $threshold]);

        return self::SUCCESS;
    }
}
