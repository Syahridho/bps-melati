<?php

namespace App\Http\Controllers\Dashboard;

use App\Enums\LeaveStatus;
use App\Enums\LeaveType;
use App\Http\Controllers\Concerns\RendersRolePage;
use App\Http\Controllers\Controller;
use App\Models\DutySchedule;
use App\Services\DutyScheduleService;
use App\Services\LeaveRequestService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Inertia\Response;

/**
 * Halaman operator "Jadwal Saya": kalender bulanan jadwal piket pribadi,
 * hari libur, dan cuti milik pengguna. Detail cuti operator lain tidak
 * pernah dikirim; nama operator lain mengikuti config.
 */
class MyDutyScheduleController extends Controller
{
    use RendersRolePage;

    public function index(
        Request $request,
        DutyScheduleService $dutySchedules,
        LeaveRequestService $leaveRequests,
    ): Response {
        $user = $request->user();
        $today = $dutySchedules->today();
        $month = $this->resolveMonth($request->query('month'), $dutySchedules) ?? $today;

        $upcoming = DutySchedule::query()
            ->with('operator:id,name,avatar_path')
            ->forOperator($user)
            ->whereDate('date', '>=', $today->toDateString())
            ->orderBy('date')
            ->limit(10)
            ->get()
            ->map(fn (DutySchedule $schedule): array => [
                'id' => $schedule->id,
                'date' => $schedule->date->toDateString(),
                'day_label' => $dutySchedules->dayLabel($schedule->date),
                'hours' => $dutySchedules->hoursFor($schedule->date),
                'status' => $schedule->status->value,
                'status_label' => $schedule->status->label(),
            ])
            ->values()
            ->all();

        $todaySchedule = DutySchedule::query()
            ->whereDate('date', $today->toDateString())
            ->where('user_id', $user->id)
            ->first();

        return $this->renderPage($request, 'duty-schedule/index', [
            'calendar' => $dutySchedules->calendarFor($user, $month),
            'calendarEndpoint' => route('dashboard.operator.duty-calendar.index'),
            'upcoming' => $upcoming,
            'todayDate' => $today->toDateString(),
            'isOnDutyToday' => $todaySchedule !== null,
            'todayHours' => $dutySchedules->hoursFor($today),
            'todayStatus' => $todaySchedule?->status->label(),
            'lateToleranceMinutes' => (int) config('duty_schedule.late_tolerance_minutes', 10),
            'leaveTypes' => LeaveType::options(),
            'holidays' => $dutySchedules->holidayNamesAround($today),
            'workWeekdays' => array_map('intval', (array) config('duty_schedule.work_days', [])),
            'leaveHistory' => $leaveRequests->historyFor($user),
            'leaveHistoryEndpoint' => route('dashboard.operator.leave-history.index'),
            'leaveStatuses' => collect(LeaveStatus::cases())
                ->mapWithKeys(fn (LeaveStatus $status): array => [$status->value => $status->label()])
                ->all(),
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
