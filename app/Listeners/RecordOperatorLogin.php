<?php

namespace App\Listeners;

use App\Models\DutySchedule;
use App\Models\DutyScheduleOverride;
use App\Models\OperatorLoginLog;
use App\Models\User;
use App\Models\UserOffDay;
use App\Services\AttendanceService;
use App\Services\DutyScheduleService;
use App\Support\ClientIpResolver;
use App\Support\DutyCache;
use App\Support\UserAgentParser;
use Illuminate\Auth\Events\Login;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Mencatat login operator ke `operator_login_logs` lewat event Login bawaan
 * Laravel (dipicu Auth::guard('web')->login() di AuthenticateUser).
 *
 * Hanya role operator yang dicatat. `is_on_duty` dihitung dari jadwal hari itu
 * dan `late_minutes` dihitung dari jam mulai piket + toleransi di config.
 */
class RecordOperatorLogin
{
    public function handle(Login $event): void
    {
        $user = $event->user;

        if (! $user instanceof User || ! $user->isOperator() || ! $user->is_active) {
            return;
        }

        $service = app(DutyScheduleService::class);
        $timezone = $service->timezone();
        $now = now()->timezone($timezone);
        $date = $now->toDateString();

        $override = DutyScheduleOverride::query()
            ->whereDate('date', $date)
            ->first();

        if ($override !== null) {
            $isOnDuty = (int) $override->replacement_user_id === (int) $user->id;
        } else {
            $schedule = DutySchedule::query()
                ->whereDate('date', $date)
                ->where('user_id', $user->id)
                ->first();
            $isOff = UserOffDay::query()
                ->whereDate('date', $date)
                ->where('user_id', $user->id)
                ->exists();
            $isOnDuty = $schedule !== null && ! $isOff;
        }
        $lateMinutes = null;

        if ($isOnDuty) {
            $lateMinutes = $this->lateMinutes($service, $now, $date);
        }

        OperatorLoginLog::create([
            'user_id' => $user->id,
            'logged_in_at' => $now,
            'date' => $date,
            'ip_address' => ClientIpResolver::resolve(request()) ?? request()->ip(),
            'user_agent' => UserAgentParser::summarize(request()->userAgent()),
            'is_on_duty' => $isOnDuty,
            'late_minutes' => $lateMinutes,
        ]);

        // Sinkronkan kehadiran otomatis agar login langsung tercatat sebagai Hadir (H).
        try {
            app(AttendanceService::class)->recordPageActivity($user, $now);
        } catch (\Throwable $e) {
            report($e);
        }

        if ($isOnDuty) {
            Cache::put(
                DutyCache::firstLoginKey($date, $user->id),
                $now->toIso8601String(),
                DutyCache::secondsUntilEndOfDay(),
            );
        }

        DutyCache::forgetToday($date);
    }

    private function lateMinutes(DutyScheduleService $service, Carbon $now, string $date): int
    {
        $hours = $service->hoursFor($now);

        if ($hours === null) {
            return 0;
        }

        $start = Carbon::parse($date.' '.$hours['start'], $service->timezone());

        return max(0, (int) floor($start->diffInMinutes($now, false)));
    }
}
