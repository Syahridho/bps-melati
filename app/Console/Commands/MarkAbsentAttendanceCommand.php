<?php

namespace App\Console\Commands;

use App\Services\AttendanceService;
use Illuminate\Console\Command;

class MarkAbsentAttendanceCommand extends Command
{
    protected $signature = 'attendance:mark-absent
        {--days=31 : Jumlah hari ke belakang maksimal yang dicek untuk mengejar hari terlewat}';

    protected $description = 'Tandai user On Duty tanpa aktivitas pada hari-hari yang sudah berakhir sebagai Tidak Hadir (idempotent).';

    public function handle(AttendanceService $attendance): int
    {
        $lookback = max(1, (int) $this->option('days'));
        $result = $attendance->markAbsentUpToYesterday($lookback);

        if ($result['scanned_days'] === 0) {
            $this->info('Belum ada hari lampau sejak pencatatan kehadiran dimulai.');

            return self::SUCCESS;
        }

        $this->info(sprintf(
            'Selesai memeriksa %d hari (%s s.d. %s): %d catatan Tidak Hadir ditambahkan.',
            $result['scanned_days'],
            $result['from_date'],
            $result['to_date'],
            $result['marked_absent'],
        ));

        return self::SUCCESS;
    }
}
