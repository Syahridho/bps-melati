<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use App\Services\DutyScheduleService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Endpoint JSON kalender bulanan operator. Halaman "Jadwal Saya" memakai
 * endpoint ini saat berpindah bulan dan saat menerima event realtime, supaya
 * satu bulan cukup satu permintaan (dan satu cache Redis per bulan).
 */
class MyDutyCalendarController extends Controller
{
    public function __invoke(Request $request, DutyScheduleService $dutySchedules): JsonResponse
    {
        $month = $this->resolveMonth($request->query('month'), $dutySchedules) ?? $dutySchedules->today();

        return response()->json([
            'calendar' => $dutySchedules->calendarFor($request->user(), $month),
        ]);
    }

    private function resolveMonth(mixed $value, DutyScheduleService $dutySchedules): ?Carbon
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        try {
            if (preg_match('/^\d{4}-\d{2}$/', $value) === 1) {
                return Carbon::createFromFormat('!Y-m', $value, $dutySchedules->timezone())->startOfMonth();
            }

            return Carbon::parse($value, $dutySchedules->timezone())->startOfMonth();
        } catch (\Throwable) {
            return null;
        }
    }
}
