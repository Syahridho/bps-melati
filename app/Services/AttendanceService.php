<?php

namespace App\Services;

use App\Enums\UserRole;
use App\Models\DutySchedule;
use App\Models\DutyScheduleOverride;
use App\Models\Holiday;
use App\Models\OperatorLoginLog;
use App\Models\Setting;
use App\Models\User;
use App\Models\UserAttendance;
use App\Models\UserOffDay;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Manajemen kehadiran dan status jadwal sederhana: On Duty dan Off Duty.
 * Tanggal tanpa jadwal On Duty otomatis dianggap Off Duty.
 */
class AttendanceService
{
    public const TZ = 'Asia/Jakarta';

    public const TRACKING_START_SETTING_KEY = 'attendance_tracking_started_at';

    public function today(): Carbon
    {
        return now()->timezone(self::TZ)->startOfDay();
    }

    public function trackingStartDate(): Carbon
    {
        $raw = trim((string) Setting::get(self::TRACKING_START_SETTING_KEY, ''));
        if ($raw !== '') {
            try {
                return Carbon::parse($raw, self::TZ)->startOfDay();
            } catch (\Throwable) {
                // fallback to today
            }
        }

        $today = $this->today();
        Setting::set(self::TRACKING_START_SETTING_KEY, $today->toDateString());

        return $today;
    }

    /**
     * Catat aktivitas kunjungan halaman / login pertama user terautentikasi pada hari ini (WIB).
     */
    public function recordPageActivity(User $user, ?Carbon $at = null): void
    {
        $now = ($at ?? now())->copy()->timezone(self::TZ);
        $dateStr = $now->toDateString();
        $cacheKey = "attendance:recorded:{$dateStr}:{$user->id}";

        if (Cache::has($cacheKey)) {
            return;
        }

        // Satu query ringan (insertOrIgnore) agar tidak menambah beban query halaman.
        UserAttendance::query()->insertOrIgnore([
            'user_id' => $user->id,
            'date' => $dateStr,
            'status' => UserAttendance::STATUS_HADIR,
            'first_activity_at' => $now,
            'source' => 'page_visit',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $secondsLeft = max(60, (int) $now->diffInSeconds($now->copy()->endOfDay(), false));
        Cache::put($cacheKey, true, $secondsLeft);
    }

    /**
     * Tandai user On Duty yang tidak memiliki aktivitas pada hari-hari lampau
     * sebagai Tidak Hadir. Idempotent dan mengejar hari terlewat.
     *
     * @return array{scanned_days: int, marked_absent: int, from_date: string|null, to_date: string|null}
     */
    public function markAbsentUpToYesterday(int $lookbackDays = 31): array
    {
        $today = $this->today();
        $yesterday = $today->copy()->subDay();
        $startDate = $this->trackingStartDate();
        $minLookback = $today->copy()->subDays(max(1, $lookbackDays));

        if ($startDate->lessThan($minLookback)) {
            $startDate = $minLookback;
        }

        if ($startDate->greaterThan($yesterday)) {
            return [
                'scanned_days' => 0,
                'marked_absent' => 0,
                'from_date' => null,
                'to_date' => null,
            ];
        }

        $scannedDays = 0;
        $markedAbsent = 0;

        $cursor = $startDate->copy();
        while ($cursor->lessThanOrEqualTo($yesterday)) {
            $scannedDays++;
            $dateStr = $cursor->toDateString();

            $onDutyUserIds = $this->effectiveOnDutyUserIdsForDate($cursor);
            if ($onDutyUserIds !== []) {
                $existingUserIds = UserAttendance::query()
                    ->whereDate('date', $dateStr)
                    ->whereIn('user_id', $onDutyUserIds)
                    ->pluck('user_id')
                    ->map(fn ($id): int => (int) $id)
                    ->all();

                // Juga cek operator_login_logs agar operator yang sudah login tidak ditandai Tidak Hadir.
                $loggedInIds = OperatorLoginLog::query()
                    ->whereDate('date', $dateStr)
                    ->whereIn('user_id', $onDutyUserIds)
                    ->pluck('user_id')
                    ->map(fn ($id): int => (int) $id)
                    ->all();

                $presentOrRecorded = array_unique(array_merge($existingUserIds, $loggedInIds));

                foreach ($onDutyUserIds as $userId) {
                    if (in_array($userId, $presentOrRecorded, true)) {
                        continue;
                    }

                    UserAttendance::query()->firstOrCreate(
                        [
                            'user_id' => $userId,
                            'date' => $dateStr,
                        ],
                        [
                            'status' => UserAttendance::STATUS_TIDAK_HADIR,
                            'first_activity_at' => null,
                            'source' => 'scheduler',
                        ],
                    );

                    $markedAbsent++;
                }
            }

            $cursor->addDay();
        }

        return [
            'scanned_days' => $scannedDays,
            'marked_absent' => $markedAbsent,
            'from_date' => $startDate->toDateString(),
            'to_date' => $yesterday->toDateString(),
        ];
    }

    /**
     * Daftar user_id yang eksplisit ditandai Off Duty pada suatu tanggal (WIB).
     *
     * @return list<int>
     */
    public function unavailableUserIdsForDate(?Carbon $date = null): array
    {
        if (! Schema::hasTable('user_off_days')) {
            return [];
        }

        $target = ($date ?? now())->copy()->timezone(self::TZ)->toDateString();

        return UserOffDay::query()
            ->whereDate('date', $target)
            ->pluck('user_id')
            ->map(fn ($id): int => (int) $id)
            ->values()
            ->all();
    }

    /**
     * Daftar user_id yang efektif On Duty pada suatu tanggal (WIB).
     *
     * @return list<int>
     */
    public function effectiveOnDutyUserIdsForDate(Carbon $date): array
    {
        $dateStr = $date->copy()->timezone(self::TZ)->toDateString();
        $offIds = $this->unavailableUserIdsForDate($date);

        $override = DutyScheduleOverride::query()
            ->whereDate('date', $dateStr)
            ->first();

        if ($override !== null) {
            $replacementId = (int) $override->replacement_user_id;

            return in_array($replacementId, $offIds, true) ? [] : [$replacementId];
        }

        $scheduledIds = DutySchedule::query()
            ->whereDate('date', $dateStr)
            ->pluck('user_id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        return array_values(array_diff($scheduledIds, $offIds));
    }

    /**
     * Set user menjadi Off Duty pada tanggal tertentu.
     * Bila user sedang dijadwalkan On Duty pada tanggal mendatang, jadwal On Duty-nya
     * dihapus secara otomatis; bila tanggal sudah terkunci, ditolak.
     */
    public function setOffDuty(User $user, Carbon $date, ?User $actor = null, ?string $note = null): UserOffDay
    {
        $target = $date->copy()->timezone(self::TZ)->startOfDay();
        $dateStr = $target->toDateString();

        $existingDuty = DutySchedule::query()
            ->whereDate('date', $dateStr)
            ->where('user_id', $user->id)
            ->first();

        if ($existingDuty !== null) {
            if ($existingDuty->isLocked()) {
                throw ValidationException::withMessages([
                    'date' => DutySchedule::LOCKED_MESSAGE,
                ]);
            }

            $existingDuty->delete();
        }

        return UserOffDay::query()->updateOrCreate(
            [
                'user_id' => $user->id,
                'date' => $dateStr,
            ],
            [
                'note' => $note !== null && trim($note) !== '' ? trim($note) : null,
                'created_by' => $actor?->id,
            ],
        );
    }

    /**
     * Alias lama untuk kompatibilitas.
     */
    public function markOffDay(User $user, Carbon $date, ?User $actor = null, ?string $note = null): UserOffDay
    {
        return $this->setOffDuty($user, $date, $actor, $note);
    }

    /**
     * Kembalikan user dari Off Duty menjadi On Duty pada tanggal mendatang.
     *
     * @return array<string, mixed>
     */
    public function setOnDuty(User $user, Carbon $date, User $actor): array
    {
        $target = $date->copy()->timezone(self::TZ)->startOfDay();
        $dateStr = $target->toDateString();

        if (DutySchedule::isDateLocked($target)) {
            throw ValidationException::withMessages([
                'date' => DutySchedule::LOCKED_MESSAGE,
            ]);
        }

        UserOffDay::query()
            ->where('user_id', $user->id)
            ->whereDate('date', $dateStr)
            ->delete();

        return app(DutyScheduleService::class)->assign($target, $user, $actor);
    }

    public function isUserOffOn(User $user, Carbon $date): bool
    {
        if (! Schema::hasTable('user_off_days')) {
            return false;
        }

        return UserOffDay::query()
            ->where('user_id', $user->id)
            ->whereDate('date', $date->copy()->timezone(self::TZ)->toDateString())
            ->exists();
    }

    /**
     * Matriks kehadiran bulanan (baris = user, kolom = tanggal 1..N).
     *
     * @return array<string, mixed>
     */
    public function monthlyMatrix(string $month): array
    {
        $monthStart = $this->parseMonthStart($month);
        $monthEnd = $monthStart->copy()->endOfMonth();
        $today = $this->today();
        $trackingStart = $this->trackingStartDate();

        $users = User::query()
            ->whereIn('role', [UserRole::Operator->value, UserRole::OperatorTim->value])
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'role', 'avatar_path']);

        $context = $this->loadMonthContext($monthStart, $monthEnd);

        $days = [];
        $cursor = $monthStart->copy();
        while ($cursor->lessThanOrEqualTo($monthEnd)) {
            $dateStr = $cursor->toDateString();
            $holiday = $context['holidays'][$dateStr] ?? null;
            $days[] = [
                'date' => $dateStr,
                'day' => (int) $cursor->format('j'),
                'weekday_short' => $cursor->copy()->locale('id')->isoFormat('dd'),
                'is_weekend' => $cursor->isWeekend(),
                'is_today' => $cursor->equalTo($today),
                'is_holiday' => $holiday !== null,
                'holiday_name' => $holiday['name'] ?? null,
            ];
            $cursor->addDay();
        }

        $rows = [];
        foreach ($users as $user) {
            $cells = [];
            $summary = [
                'on_duty' => 0,
                'hadir' => 0,
                'tidak_hadir' => 0,
                'off' => 0,
                'belum' => 0,
            ];

            $cursor = $monthStart->copy();
            while ($cursor->lessThanOrEqualTo($monthEnd)) {
                $cell = $this->buildCell($user->id, $cursor, $today, $trackingStart, $context);
                $cells[$cursor->toDateString()] = $cell;

                if ($cell['schedule'] === 'on_duty') {
                    $summary['on_duty']++;
                }
                if (isset($summary[$cell['display_status']])) {
                    $summary[$cell['display_status']]++;
                }

                $cursor->addDay();
            }

            $rows[] = [
                'id' => $user->id,
                'name' => $user->name,
                'role' => $user->role->value,
                'avatar_url' => $user->avatar_url,
                'summary' => $summary,
                'cells' => $cells,
            ];
        }

        return [
            'month' => $monthStart->format('Y-m'),
            'month_label' => $monthStart->copy()->locale('id')->isoFormat('MMMM YYYY'),
            'tracking_started_at' => $trackingStart->toDateString(),
            'days' => $days,
            'users' => $rows,
        ];
    }

    /**
     * Detail kehadiran harian untuk satu user pada satu bulan.
     *
     * @return array<string, mixed>
     */
    public function userMonthlyDetail(User $user, string $month): array
    {
        $monthStart = $this->parseMonthStart($month);
        $monthEnd = $monthStart->copy()->endOfMonth();
        $today = $this->today();
        $trackingStart = $this->trackingStartDate();
        $context = $this->loadMonthContext($monthStart, $monthEnd);

        $rows = [];
        $cursor = $monthStart->copy();
        while ($cursor->lessThanOrEqualTo($monthEnd)) {
            $cell = $this->buildCell($user->id, $cursor, $today, $trackingStart, $context);
            $rows[] = array_merge($cell, [
                'date' => $cursor->toDateString(),
                'date_label' => $cursor->copy()->locale('id')->isoFormat('dddd, D MMMM YYYY'),
                'is_weekend' => $cursor->isWeekend(),
                'is_today' => $cursor->equalTo($today),
                'can_toggle_duty' => ! DutySchedule::isDateLocked($cursor),
            ]);
            $cursor->addDay();
        }

        return [
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'role' => $user->role->value,
            ],
            'month' => $monthStart->format('Y-m'),
            'month_label' => $monthStart->copy()->locale('id')->isoFormat('MMMM YYYY'),
            'tracking_started_at' => $trackingStart->toDateString(),
            'rows' => $rows,
        ];
    }

    private function parseMonthStart(string $month): Carbon
    {
        if (preg_match('/^\d{4}-\d{2}$/', $month) === 1) {
            return Carbon::createFromFormat('Y-m-d', $month.'-01', self::TZ)->startOfDay();
        }

        return $this->today()->startOfMonth();
    }

    /**
     * @return array<string, mixed>
     */
    private function loadMonthContext(Carbon $start, Carbon $end): array
    {
        $startStr = $start->toDateString();
        $endStr = $end->toDateString();

        $duties = [];
        foreach (DutySchedule::query()->whereDate('date', '>=', $startStr)->whereDate('date', '<=', $endStr)->get(['user_id', 'date']) as $row) {
            $duties[$row->date->toDateString()][(int) $row->user_id] = true;
        }

        $overrides = [];
        foreach (DutyScheduleOverride::query()->whereDate('date', '>=', $startStr)->whereDate('date', '<=', $endStr)->get(['date', 'replacement_user_id']) as $row) {
            $overrides[$row->date->toDateString()] = (int) $row->replacement_user_id;
        }

        $offDays = [];
        if (Schema::hasTable('user_off_days')) {
            foreach (UserOffDay::query()->whereDate('date', '>=', $startStr)->whereDate('date', '<=', $endStr)->get(['id', 'user_id', 'date', 'note']) as $row) {
                $offDays[$row->date->toDateString()][(int) $row->user_id] = [
                    'id' => $row->id,
                    'note' => $row->note,
                ];
            }
        }

        $attendances = [];
        if (Schema::hasTable('user_attendances')) {
            foreach (UserAttendance::query()->betweenDates($startStr, $endStr)->get(['user_id', 'date', 'status', 'first_activity_at']) as $row) {
                $attendances[$row->date->toDateString()][(int) $row->user_id] = [
                    'status' => $row->status,
                    'first_activity_at' => $row->first_activity_at?->copy()->timezone(self::TZ)->toIso8601String(),
                    'first_activity_time' => $row->first_activity_at?->copy()->timezone(self::TZ)->format('H:i'),
                ];
            }
        }

        // Gabungkan catatan login dari `operator_login_logs` sebagai fallback agar
        // operator yang sudah login (mis. pukul 15.20 hari ini) langsung tampil Hadir (H).
        foreach (OperatorLoginLog::query()->whereDate('date', '>=', $startStr)->whereDate('date', '<=', $endStr)->orderBy('logged_in_at')->get(['user_id', 'date', 'logged_in_at']) as $log) {
            $d = $log->date->toDateString();
            $uid = (int) $log->user_id;
            if (! isset($attendances[$d][$uid]) || $attendances[$d][$uid]['status'] !== UserAttendance::STATUS_HADIR) {
                $at = $log->logged_in_at?->copy()->timezone(self::TZ);
                $attendances[$d][$uid] = [
                    'status' => UserAttendance::STATUS_HADIR,
                    'first_activity_at' => $at?->toIso8601String(),
                    'first_activity_time' => $at?->format('H:i'),
                ];
            }
        }

        $holidays = [];
        foreach (Holiday::query()->whereDate('date', '>=', $startStr)->whereDate('date', '<=', $endStr)->get(['date', 'name']) as $row) {
            $holidays[$row->date->toDateString()] = ['name' => $row->name];
        }

        return [
            'duties' => $duties,
            'overrides' => $overrides,
            'offDays' => $offDays,
            'attendances' => $attendances,
            'holidays' => $holidays,
        ];
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    private function buildCell(int $userId, Carbon $date, Carbon $today, Carbon $trackingStart, array $context): array
    {
        $dateStr = $date->toDateString();
        $holiday = $context['holidays'][$dateStr] ?? null;
        $offDay = $context['offDays'][$dateStr][$userId] ?? null;

        $isScheduledOnDuty = isset($context['overrides'][$dateStr])
            ? $context['overrides'][$dateStr] === $userId
            : isset($context['duties'][$dateStr][$userId]);

        // Hanya 2 status jadwal: On Duty atau Off Duty.
        // Tanggal tanpa jadwal On Duty (atau yang di-set Off) dianggap Off Duty.
        $isOnDuty = $isScheduledOnDuty && $offDay === null;
        $schedule = $isOnDuty ? 'on_duty' : 'off_duty';

        $attRecord = $context['attendances'][$dateStr][$userId] ?? null;
        $isBeforeTracking = $date->lessThan($trackingStart);
        $isTodayOrFuture = $date->greaterThanOrEqualTo($today);

        // Status tampilan sel matriks (H, TH, B, OFF, -):
        // - Off Duty (tanpa jadwal On Duty) -> selalu OFF (bukan B!).
        // - On Duty + sudah ada aktivitas (user_attendances atau operator_login_logs) -> langsung H!
        // - On Duty + hari ini/mendatang tanpa aktivitas -> B (Belum).
        // - On Duty + tanggal sebelum pencatatan aktif -> - (Tidak ada data).
        // - On Duty + tanggal lampau tanpa aktivitas -> TH (Tidak Hadir).
        if (! $isOnDuty) {
            $displayStatus = 'off';
            $attendanceLabel = 'Off Duty';
        } elseif ($attRecord !== null && $attRecord['status'] === UserAttendance::STATUS_HADIR) {
            $displayStatus = 'hadir';
            $attendanceLabel = 'Hadir';
        } elseif ($isTodayOrFuture) {
            $displayStatus = 'belum';
            $attendanceLabel = 'Belum';
        } elseif ($isBeforeTracking) {
            $displayStatus = 'no_data';
            $attendanceLabel = 'Tidak ada data';
        } else {
            $displayStatus = 'tidak_hadir';
            $attendanceLabel = 'Tidak Hadir';
        }

        return [
            'schedule' => $schedule,
            'schedule_label' => $isOnDuty ? 'On Duty' : 'Off Duty',
            'display_status' => $displayStatus,
            'attendance_label' => $attendanceLabel,
            'first_activity_at' => $attRecord['first_activity_at'] ?? null,
            'first_activity_time' => $attRecord['first_activity_time'] ?? null,
            'is_holiday' => $holiday !== null,
            'holiday_name' => $holiday['name'] ?? null,
            'off_day_id' => $offDay['id'] ?? null,
        ];
    }
}
