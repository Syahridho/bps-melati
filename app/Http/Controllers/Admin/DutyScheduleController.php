<?php

namespace App\Http\Controllers\Admin;

use App\Enums\HolidayType;
use App\Enums\LeaveStatus;
use App\Enums\LeaveType;
use App\Enums\UserRole;
use App\Events\DutyScheduleChanged;
use App\Http\Controllers\Concerns\RendersRolePage;
use App\Http\Controllers\Controller;
use App\Http\Requests\ApproveLeaveRequestRequest;
use App\Http\Requests\AssignDutyScheduleRequest;
use App\Http\Requests\ConfirmHolidayImportRequest;
use App\Http\Requests\EmergencyOverrideDutyScheduleRequest;
use App\Http\Requests\ImportHolidaysFileRequest;
use App\Http\Requests\RejectLeaveRequestRequest;
use App\Http\Requests\StoreHolidayRequest;
use App\Http\Requests\UpdateHolidayRequest;
use App\Models\DutySchedule;
use App\Models\Holiday;
use App\Models\LeaveRequest;
use App\Models\OperatorLoginLog;
use App\Models\User;
use App\Models\UserOffDay;
use App\Services\AttendanceService;
use App\Services\AuditLogger;
use App\Services\AuthLoginLogService;
use App\Services\DutyScheduleService;
use App\Services\HolidayExcelService;
use App\Services\LeaveRequestService;
use App\Support\DutyCache;
use App\Support\ExportFilename;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Carbon;
use Inertia\Response;

class DutyScheduleController extends Controller
{
    use RendersRolePage;

    public function __construct(
        private readonly DutyScheduleService $dutySchedules,
        private readonly LeaveRequestService $leaveRequests,
        private readonly AuthLoginLogService $authLoginLogs,
    ) {}

    /**
     * Halaman admin "Jadwal Operator": papan mingguan, pengajuan cuti,
     * hari libur, dan log login dalam satu respons.
     */
    public function index(Request $request): Response
    {
        $week = $this->resolveDate($request->query('week')) ?? $this->dutySchedules->today();
        $logMonth = $this->authLoginLogs->normalizeMonth($request->query('log_month'));
        $holidayYear = (int) ($request->query('holiday_year') ?? $this->dutySchedules->today()->format('Y'));

        $operators = User::query()
            ->where('role', UserRole::Operator)
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'avatar_path'])
            ->map(fn (User $user): array => [
                'id' => $user->id,
                'name' => $user->name,
                'avatar_url' => $user->avatar_url,
            ])
            ->values()
            ->all();

        $leaveRequests = LeaveRequest::query()
            ->with(['user:id,name', 'reviewer:id,name'])
            ->latest()
            ->limit(200)
            ->get()
            ->map(fn (LeaveRequest $leave): array => $this->leavePayload($leave))
            ->values()
            ->all();

        $holidays = Holiday::query()
            ->forYear($holidayYear)
            ->orderBy('date')
            ->get()
            ->map(fn (Holiday $holiday): array => [
                'id' => $holiday->id,
                'date' => $holiday->date->toDateString(),
                'name' => $holiday->name,
                'type' => $holiday->type->value,
                'type_label' => $holiday->type->label(),
            ])
            ->values()
            ->all();

        $loginLogs = OperatorLoginLog::query()
            ->with('user:id,name')
            ->onDate($this->dutySchedules->today()->toDateString())
            ->orderByDesc('logged_in_at')
            ->limit(200)
            ->get()
            ->map(fn (OperatorLoginLog $log): array => [
                'id' => $log->id,
                'user_id' => $log->user_id,
                'operator_name' => $log->user?->name,
                'logged_in_at' => $log->logged_in_at?->toIso8601String(),
                'is_on_duty' => $log->is_on_duty,
                'late_minutes' => $log->late_minutes,
                'ip_address' => $log->ip_address,
            ])
            ->values()
            ->all();

        return $this->renderPage($request, 'duty-schedules/index', [
            'week' => $this->dutySchedules->weekOverview($week),
            // Selalu kirim Senin sebagai acuan minggu supaya URL dan tombol
            // navigasi tidak menyimpan tanggal tengah minggu.
            'weekQuery' => $this->dutySchedules->mondayOf($week)->toDateString(),
            'operators' => $operators,
            'leaveRequests' => $leaveRequests,
            'leaveCounts' => [
                'pending' => LeaveRequest::query()->withStatus(LeaveStatus::Pending)->count(),
                'approved' => LeaveRequest::query()->withStatus(LeaveStatus::Approved)->count(),
            ],
            'holidays' => $holidays,
            'holidayYear' => $holidayYear,
            'loginLogs' => $loginLogs,
            'logMonth' => $logMonth,
            'currentMonth' => $this->authLoginLogs->currentMonth(),
            'allUsers' => $this->authLoginLogs->usersForFilter(),
            'today' => $this->dutySchedules->todayDuty(),
            'todayDate' => $this->dutySchedules->today()->toDateString(),
            'leaveTypes' => LeaveType::options(),
            'holidayTypes' => HolidayType::options(),
            'lateToleranceMinutes' => (int) config('duty_schedule.late_tolerance_minutes', 10),
        ]);
    }

    public function assign(AssignDutyScheduleRequest $request): RedirectResponse
    {
        $validated = $request->validated();
        $date = Carbon::parse($validated['date'], $this->dutySchedules->timezone())->startOfDay();

        // Anti manipulasi payload: jika schedule_id dikirim, gunakan tanggal asli di database.
        if (! empty($validated['schedule_id'])) {
            $existing = DutySchedule::query()->find((int) $validated['schedule_id']);
            if ($existing !== null) {
                $date = $existing->date->copy()->timezone($this->dutySchedules->timezone())->startOfDay();
            }
        }

        $operator = User::query()->findOrFail($validated['user_id']);

        $result = $this->dutySchedules->assign(
            $date,
            $operator,
            $request->user(),
            $validated['note'] ?? null,
            $request->confirmPending(),
        );

        $message = match ($result['action']) {
            'replaced' => "Operator untuk {$this->dutySchedules->formatDate($date)} diganti menjadi {$operator->name}.",
            'updated' => "Jadwal {$operator->name} pada {$this->dutySchedules->formatDate($date)} diperbarui.",
            default => "{$operator->name} dijadwalkan pada {$this->dutySchedules->formatDate($date)}.",
        };

        return redirect()->back()->with('flash', ['success' => $message]);
    }

    public function destroy(Request $request, string $date): RedirectResponse
    {
        abort_unless(preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1, 404);

        $scheduleId = $request->filled('schedule_id') ? $request->integer('schedule_id') : null;
        $removed = $this->dutySchedules->remove(
            Carbon::parse($date, $this->dutySchedules->timezone())->startOfDay(),
            $request->user(),
            $scheduleId,
        );

        return redirect()->back()->with('flash', [
            $removed ? 'success' : 'error' => $removed
                ? 'Jadwal berhasil dihapus.'
                : 'Tidak ada jadwal pada tanggal tersebut.',
        ]);
    }

    public function copyWeek(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'week' => ['required', 'date_format:Y-m-d'],
        ]);

        $targetMonday = Carbon::parse($validated['week'], $this->dutySchedules->timezone())->startOfDay();
        $summary = $this->dutySchedules->copyFromPreviousWeek($targetMonday, $request->user());

        $message = "Berhasil menyalin {$summary['copied']} jadwal dari minggu sebelumnya.";
        if ($summary['skipped_locked'] > 0) {
            $message .= " {$summary['skipped_locked']} hari terkunci dilewati.";
        }

        return redirect()->back()->with('flash', ['success' => $message]);
    }

    public function emergencyOverride(EmergencyOverrideDutyScheduleRequest $request): RedirectResponse
    {
        $validated = $request->validated();
        $date = Carbon::parse($validated['date'], $this->dutySchedules->timezone())->startOfDay();
        $replacement = User::query()->findOrFail($validated['user_id']);

        $this->dutySchedules->emergencyOverride(
            $date,
            $replacement,
            $request->user(),
            $validated['reason'],
        );

        return redirect()->back()->with('flash', [
            'success' => "Penggantian darurat hari ini dicatat untuk {$replacement->name}.",
        ]);
    }

    public function approve(ApproveLeaveRequestRequest $request, LeaveRequest $leaveRequest): RedirectResponse
    {
        $conflicts = $this->leaveRequests->approve(
            $leaveRequest,
            $request->user(),
            $request->validated('review_note'),
        );

        $message = 'Pengajuan disetujui.';
        if ($conflicts > 0) {
            $message .= " {$conflicts} jadwal ditandai sebagai konflik dan perlu pengganti.";
        }

        return redirect()->back()->with('flash', ['success' => $message]);
    }

    public function reject(RejectLeaveRequestRequest $request, LeaveRequest $leaveRequest): RedirectResponse
    {
        $this->leaveRequests->reject($leaveRequest, $request->user(), $request->validated('review_note'));

        return redirect()->back()->with('flash', ['success' => 'Pengajuan ditolak.']);
    }

    public function storeHoliday(StoreHolidayRequest $request): RedirectResponse
    {
        $holiday = Holiday::create([
            ...$request->validated(),
            'created_by' => $request->user()->id,
        ]);

        DutyCache::forgetHolidayYear((int) $holiday->date->format('Y'));
        $conflicts = $this->dutySchedules->markConflictsForHoliday($holiday);

        AuditLogger::log(
            eventType: 'holiday.created',
            category: 'jadwal',
            actor: $request->user(),
            request: $request,
            meta: ['holiday_id' => $holiday->id, 'date' => $holiday->date->toDateString()],
        );

        DutyScheduleChanged::dispatch('holiday.created', $holiday->date->toDateString(), null);

        $message = 'Hari libur ditambahkan.';
        if ($conflicts > 0) {
            $message .= " {$conflicts} jadwal pada tanggal itu ditandai konflik.";
        }

        return redirect()->back()->with('flash', ['success' => $message]);
    }

    public function updateHoliday(UpdateHolidayRequest $request, Holiday $holiday): RedirectResponse
    {
        $oldDate = $holiday->date->copy();
        $holiday->update($request->validated());

        DutyCache::forgetHolidayYear((int) $oldDate->format('Y'));
        DutyCache::forgetHolidayYear((int) $holiday->date->format('Y'));
        $this->dutySchedules->markConflictsForHoliday($holiday);

        AuditLogger::log(
            eventType: 'holiday.updated',
            category: 'jadwal',
            actor: $request->user(),
            request: $request,
            meta: ['holiday_id' => $holiday->id, 'date' => $holiday->date->toDateString()],
        );

        DutyScheduleChanged::dispatch('holiday.updated', $holiday->date->toDateString(), null);

        return redirect()->back()->with('flash', ['success' => 'Hari libur diperbarui.']);
    }

    public function destroyHoliday(Request $request, Holiday $holiday): RedirectResponse
    {
        $date = $holiday->date->toDateString();
        $year = (int) $holiday->date->format('Y');

        $holiday->delete();

        DutyCache::forgetHolidayYear($year);

        AuditLogger::log(
            eventType: 'holiday.deleted',
            category: 'jadwal',
            actor: $request->user(),
            request: $request,
            meta: ['date' => $date],
        );

        DutyScheduleChanged::dispatch('holiday.deleted', $date, null);

        return redirect()->back()->with('flash', ['success' => 'Hari libur dihapus.']);
    }

    public function downloadHolidayTemplate(HolidayExcelService $excel): HttpResponse
    {
        $spreadsheet = $excel->generateTemplate();
        $content = $excel->writeTemplateToString($spreadsheet);

        return response($content, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="template-import-hari-libur.xlsx"',
            'Cache-Control' => 'no-store, no-cache',
        ]);
    }

    public function previewHolidayImport(ImportHolidaysFileRequest $request, HolidayExcelService $excel): JsonResponse
    {
        try {
            $result = $excel->parseAndValidate($request->file('file'));
        } catch (\Throwable) {
            return response()->json([
                'message' => 'File tidak dapat dibaca. Pastikan format .xlsx, .xls, atau .csv valid.',
            ], 422);
        }

        return response()->json($result);
    }

    public function confirmHolidayImport(ConfirmHolidayImportRequest $request, HolidayExcelService $excel): JsonResponse
    {
        $validated = $request->validated();
        $result = $excel->importRows(
            rows: $validated['rows'],
            duplicateMode: $validated['duplicate_mode'],
            actorId: $request->user()->id,
        );

        AuditLogger::log(
            eventType: 'holiday.imported',
            category: 'jadwal',
            actor: $request->user(),
            request: $request,
            meta: [
                'imported' => $result['imported'],
                'overwritten' => $result['overwritten'],
                'skipped' => $result['skipped'],
                'conflicts' => $result['conflicts'],
                'duplicate_mode' => $validated['duplicate_mode'],
                'years' => $result['years'],
            ],
        );

        if ($result['imported'] > 0) {
            DutyScheduleChanged::dispatch('holiday.imported', $result['dates'][0] ?? now()->toDateString(), null);
        }

        $message = "{$result['imported']} hari libur berhasil diimpor ({$result['skipped']} dilewati).";
        if ($result['conflicts'] > 0) {
            $message .= " {$result['conflicts']} jadwal pada tanggal terkait ditandai konflik.";
        }

        return response()->json([
            'message' => $message,
            ...$result,
        ]);
    }

    public function attendanceMatrix(Request $request, AttendanceService $attendance): JsonResponse
    {
        $month = (string) $request->query('month', $attendance->today()->format('Y-m'));

        return response()->json($attendance->monthlyMatrix($month));
    }

    public function attendanceUserDetail(Request $request, User $user, AttendanceService $attendance): JsonResponse
    {
        $month = (string) $request->query('month', $attendance->today()->format('Y-m'));

        return response()->json($attendance->userMonthlyDetail($user, $month));
    }

    public function storeOffDay(Request $request, AttendanceService $attendance): JsonResponse|RedirectResponse
    {
        $validated = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'date' => ['required', 'date'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        $operator = User::query()->findOrFail((int) $validated['user_id']);
        $date = Carbon::parse((string) $validated['date'], AttendanceService::TZ)->startOfDay();
        $offDay = $attendance->setOffDuty($operator, $date, $request->user(), $validated['note'] ?? null);

        if ($request->expectsJson()) {
            return response()->json([
                'message' => "{$operator->name} diatur menjadi Off Duty pada {$date->toDateString()}.",
                'off_day' => [
                    'id' => $offDay->id,
                    'user_id' => $offDay->user_id,
                    'date' => $offDay->date->toDateString(),
                    'note' => $offDay->note,
                ],
            ], 201);
        }

        return back()->with('success', "{$operator->name} diatur menjadi Off Duty pada {$date->toDateString()}.");
    }

    public function setOnDuty(Request $request, AttendanceService $attendance): JsonResponse|RedirectResponse
    {
        $validated = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'date' => ['required', 'date'],
        ]);

        $operator = User::query()->findOrFail((int) $validated['user_id']);
        $date = Carbon::parse((string) $validated['date'], AttendanceService::TZ)->startOfDay();
        $attendance->setOnDuty($operator, $date, $request->user());

        if ($request->expectsJson()) {
            return response()->json([
                'message' => "{$operator->name} dikembalikan menjadi On Duty pada {$date->toDateString()}.",
            ]);
        }

        return back()->with('success', "{$operator->name} dikembalikan menjadi On Duty pada {$date->toDateString()}.");
    }

    public function destroyOffDay(Request $request, UserOffDay $offDay): JsonResponse|RedirectResponse
    {
        $offDay->delete();

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Status Off berhasil dihapus.']);
        }

        return back()->with('success', 'Status Off berhasil dihapus.');
    }

    /**
     * @return array<string, mixed>
     */
    private function leavePayload(LeaveRequest $leave): array
    {
        return array_merge([
            'id' => $leave->id,
            'user_id' => $leave->user_id,
            'operator_name' => $leave->user?->name,
            'type' => $leave->type->value,
            'type_label' => $leave->type->label(),
            'start_date' => $leave->start_date->toDateString(),
            'end_date' => $leave->end_date->toDateString(),
            'days' => (int) $leave->start_date->diffInDays($leave->end_date) + 1,
            'reason' => $leave->reason,
            'status' => $leave->status->value,
            'status_label' => $leave->status->label(),
            'reviewer_name' => $leave->reviewer?->name,
            'reviewed_at' => $leave->reviewed_at?->toIso8601String(),
            'review_note' => $leave->review_note,
            'created_at' => $leave->created_at?->toIso8601String(),
        ], $this->leaveRequests->attachmentMetadata($leave));
    }

    /**
     * Endpoint JSON Log Login (dari `auth_logs`, semua role, read-only, khusus admin).
     */
    public function loginLogs(Request $request): JsonResponse
    {
        $perPage = (int) $request->query('per_page', 15);

        return response()->json($this->authLoginLogs->paginate($request->query(), $perPage));
    }

    /**
     * Export Excel (.xlsx) Log Login sesuai filter aktif (waktu WIB, khusus admin).
     */
    public function exportLoginLogsExcel(Request $request): HttpResponse
    {
        $binary = $this->authLoginLogs->buildExcelBinary($request->query());
        $filename = ExportFilename::make('Log-Login', now()->timezone(AuthLoginLogService::TZ)->format('Ymd-His'), 'xlsx');

        return response($binary, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ]);
    }

    /**
     * Export PDF (cetak A4 landscape) Log Login sesuai filter aktif (waktu WIB, khusus admin).
     */
    public function exportLoginLogsPdf(Request $request): View
    {
        $export = $this->authLoginLogs->allForExport($request->query());

        return view('duty-schedules.login-logs-pdf', [
            'rows' => $export['rows'],
            'filterSummary' => $export['filter_summary'],
            'printedAt' => now()->timezone(AuthLoginLogService::TZ)->locale('id')->translatedFormat('d F Y, H.i').' WIB',
        ]);
    }

    private function resolveDate(mixed $value): ?Carbon
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        try {
            return Carbon::parse($value, $this->dutySchedules->timezone())->startOfDay();
        } catch (\Throwable) {
            return null;
        }
    }
}
