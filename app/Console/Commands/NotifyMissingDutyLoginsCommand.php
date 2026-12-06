<?php

namespace App\Console\Commands;

use App\Enums\UserRole;
use App\Models\DutySchedule;
use App\Models\OperatorLoginLog;
use App\Models\User;
use App\Notifications\DutyNotification;
use App\Services\DutyScheduleService;
use App\Support\DutyCache;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;

/**
 * Menandai operator yang bertugas hari ini tetapi belum login melewati
 * jam mulai + toleransi. Admin mendapat satu notifikasi per operator per hari.
 */
class NotifyMissingDutyLoginsCommand extends Command
{
    protected $signature = 'duty:notify-missing-logins';

    protected $description = 'Beri tahu admin bila operator piket hari ini belum login melewati toleransi.';

    public function handle(DutyScheduleService $dutySchedules): int
    {
        $today = $dutySchedules->today();

        if (! $dutySchedules->isWorkDay($today)) {
            $this->info('Akhir pekan — tidak ada piket.');

            return self::SUCCESS;
        }

        $hours = $dutySchedules->hoursFor($today);

        if ($hours === null) {
            return self::SUCCESS;
        }

        $start = Carbon::parse($today->toDateString().' '.$hours['start'], $dutySchedules->timezone());
        $threshold = $start->copy()->addMinutes((int) config('duty_schedule.late_tolerance_minutes', 10));

        if (now()->timezone($dutySchedules->timezone())->lt($threshold)) {
            $this->info('Belum melewati batas toleransi.');

            return self::SUCCESS;
        }

        $schedule = DutySchedule::query()
            ->with('operator:id,name')
            ->whereDate('date', $today->toDateString())
            ->first();

        if ($schedule === null || $schedule->operator === null) {
            $this->info('Tidak ada operator bertugas hari ini.');

            return self::SUCCESS;
        }

        $alreadyLoggedIn = OperatorLoginLog::query()
            ->where('user_id', $schedule->user_id)
            ->onDate($today->toDateString())
            ->exists();

        if ($alreadyLoggedIn) {
            $this->info('Operator sudah login hari ini.');

            return self::SUCCESS;
        }

        $cacheKey = DutyCache::missingLoginKey($today->toDateString(), $schedule->user_id);

        if (Cache::has($cacheKey)) {
            $this->info('Notifikasi untuk operator ini sudah dikirim hari ini.');

            return self::SUCCESS;
        }

        Cache::put($cacheKey, true, DutyCache::secondsUntilEndOfDay());

        $adminIds = User::query()
            ->where('role', UserRole::Admin)
            ->where('is_active', true)
            ->pluck('id')
            ->all();

        if ($adminIds !== []) {
            Notification::send(
                User::query()->whereIn('id', $adminIds)->get(),
                new DutyNotification(
                    type: 'jadwal_operator',
                    data: [
                        'title' => 'Operator piket belum login',
                        'message' => "{$schedule->operator->name} bertugas hari ini tetapi belum login melewati batas toleransi.",
                        'url' => route('dashboard.admin.duty-schedules.index'),
                    ],
                    recipientUserIds: $adminIds,
                ),
            );
        }

        $this->warn("Admin diberi tahu: {$schedule->operator->name} belum login.");

        return self::SUCCESS;
    }
}
