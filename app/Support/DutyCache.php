<?php

namespace App\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Kunci dan invalidasi cache Redis untuk fitur Jadwal Operator.
 *
 * Semua data di-cache dalam bentuk array skalar supaya aman ketika store
 * berganti (Redis di produksi, array di test). Tidak ada yang bergantung pada
 * cache: setiap pembacaan punya fallback ke database saat cache kosong.
 */
final class DutyCache
{
    public static function timezone(): string
    {
        return (string) config('duty_schedule.timezone', 'Asia/Jakarta');
    }

    public static function today(): Carbon
    {
        return now()->timezone(self::timezone())->startOfDay();
    }

    public static function weekKey(Carbon $date): string
    {
        return 'duty:week:'.$date->copy()->startOfWeek(Carbon::MONDAY)->toDateString();
    }

    public static function holidayYearKey(int $year): string
    {
        return 'duty:holidays:'.$year;
    }

    public static function leaveMonthKey(Carbon $date): string
    {
        return 'duty:leaves:'.$date->format('Y-m');
    }

    public static function calendarMonthKey(Carbon $date): string
    {
        return 'duty:calendar:'.$date->format('Y-m');
    }

    public static function todayKey(?string $date = null): string
    {
        return 'duty:today:'.($date ?? self::today()->toDateString());
    }

    public static function firstLoginKey(string $date, int $userId): string
    {
        return "duty:first-login:{$date}:{$userId}";
    }

    public static function missingLoginKey(string $date, int $userId): string
    {
        return "duty:missing-login:{$date}:{$userId}";
    }

    public static function forgetWeek(Carbon $date): void
    {
        Cache::forget(self::weekKey($date));

        // Kalender operator memuat bulan penuh, termasuk minggu yang
        // melewati pergantian bulan.
        self::forgetCalendarMonthsBetween(
            $date->copy()->startOfWeek(Carbon::MONDAY),
            $date->copy()->endOfWeek(Carbon::SUNDAY),
        );
    }

    public static function forgetWeeksBetween(Carbon $start, Carbon $end): void
    {
        $cursor = $start->copy()->startOfWeek(Carbon::MONDAY);
        $last = $end->copy()->startOfWeek(Carbon::MONDAY);

        while ($cursor->lte($last)) {
            Cache::forget(self::weekKey($cursor));
            $cursor->addWeek();
        }

        self::forgetCalendarMonthsBetween($start, $end);
    }

    public static function forgetHolidayYear(int $year): void
    {
        Cache::forget(self::holidayYearKey($year));

        $month = Carbon::create($year, 1, 1)->startOfMonth();

        for ($i = 0; $i < 12; $i++) {
            Cache::forget(self::calendarMonthKey($month));
            $month->addMonth();
        }
    }

    public static function forgetCalendarMonthsBetween(Carbon $start, Carbon $end): void
    {
        $cursor = $start->copy()->startOfMonth();
        $last = $end->copy()->startOfMonth();

        while ($cursor->lte($last)) {
            Cache::forget(self::calendarMonthKey($cursor));
            $cursor->addMonth();
        }
    }

    public static function forgetLeaveMonths(Carbon $start, Carbon $end): void
    {
        $cursor = $start->copy()->startOfMonth();
        $last = $end->copy()->startOfMonth();

        while ($cursor->lte($last)) {
            Cache::forget(self::leaveMonthKey($cursor));
            $cursor->addMonth();
        }
    }

    public static function forgetToday(?string $date = null): void
    {
        Cache::forget(self::todayKey($date));
    }

    /**
     * TTL sampai akhir hari (detik), minimal satu detik.
     */
    public static function secondsUntilEndOfDay(): int
    {
        $now = now()->timezone(self::timezone());

        return max(1, (int) $now->diffInSeconds($now->copy()->endOfDay()));
    }
}
