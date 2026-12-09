<?php

namespace App\Services;

use App\Enums\DutyStatus;
use App\Enums\HolidayType;
use App\Enums\LeaveStatus;
use App\Events\DutyScheduleChanged;
use App\Models\DutySchedule;
use App\Models\DutyScheduleOverride;
use App\Models\Holiday;
use App\Models\LeaveRequest;
use App\Models\OperatorLoginLog;
use App\Models\User;
use App\Support\DutyCache;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Satu pintu logika jadwal piket operator.
 *
 * Tanggung jawab:
 *  - assign/ganti/hapus operator pada satu tanggal (validasi hari kerja,
 *    hari libur, cuti disetujui, satu operator per tanggal),
 *  - lock Redis per tanggal supaya dua admin tidak saling menimpa,
 *  - invalidasi cache minggu/hari,
 *  - menandai jadwal `conflict` saat cuti disetujui atau tanggal jadi libur
 *    (jadwal TIDAK pernah dihapus otomatis),
 *  - ringkasan mingguan yang dipakai papan jadwal.
 */
class DutyScheduleService
{
    private const DAY_LABELS = [
        1 => 'Senin',
        2 => 'Selasa',
        3 => 'Rabu',
        4 => 'Kamis',
        5 => 'Jumat',
        6 => 'Sabtu',
        7 => 'Minggu',
    ];

    public function timezone(): string
    {
        return DutyCache::timezone();
    }

    public function today(): Carbon
    {
        return DutyCache::today();
    }

    public function mondayOf(Carbon|string $date): Carbon
    {
        return Carbon::parse($date, $this->timezone())->startOfWeek(Carbon::MONDAY);
    }

    /**
     * @return array{start: string, end: string}|null
     */
    public function hoursFor(Carbon $date): ?array
    {
        $hours = config('duty_schedule.hours.'.$date->isoWeekday());

        return is_array($hours) ? $hours : null;
    }

    public function isWorkDay(Carbon $date): bool
    {
        return in_array($date->isoWeekday(), (array) config('duty_schedule.work_days', []), true);
    }

    public function dayLabel(Carbon $date): string
    {
        return self::DAY_LABELS[$date->isoWeekday()] ?? $date->format('l');
    }

    public function formatDate(Carbon $date): string
    {
        return $date->copy()->locale('id')->isoFormat('dddd, D MMMM YYYY');
    }

    /**
     * Daftar hari libur satu tahun, di-cache per tahun.
     *
     * @return array<string, array{id: int, name: string, type: string}>
     */
    public function holidaysForYear(int $year): array
    {
        return Cache::remember(
            DutyCache::holidayYearKey($year),
            (int) config('duty_schedule.cache.holidays_ttl', 86400),
            function () use ($year): array {
                return Holiday::query()
                    ->forYear($year)
                    ->get(['id', 'date', 'name', 'type'])
                    ->mapWithKeys(fn (Holiday $holiday): array => [
                        $holiday->date->toDateString() => [
                            'id' => $holiday->id,
                            'name' => $holiday->name,
                            'type' => $holiday->type->value,
                            'type_label' => $holiday->type->label(),
                        ],
                    ])
                    ->all();
            },
        );
    }

    /**
     * @return array{id: int, name: string, type: string, type_label: string}|null
     */
    public function holidayOn(Carbon $date): ?array
    {
        return $this->holidaysForYear((int) $date->format('Y'))[$date->toDateString()] ?? null;
    }

    /**
     * Cuti/izin disetujui pada satu bulan, di-cache per bulan.
     *
     * @return array<int, array{id: int, user_id: int, type: string, start_date: string, end_date: string}>
     */
    public function approvedLeavesForMonth(Carbon $date): array
    {
        $month = $date->copy()->startOfMonth();

        return Cache::remember(
            DutyCache::leaveMonthKey($month),
            (int) config('duty_schedule.cache.leaves_ttl', 1800),
            function () use ($month): array {
                return LeaveRequest::query()
                    ->withStatus(LeaveStatus::Approved)
                    ->whereDate('start_date', '<=', $month->copy()->endOfMonth()->toDateString())
                    ->whereDate('end_date', '>=', $month->toDateString())
                    ->get(['id', 'user_id', 'type', 'start_date', 'end_date'])
                    ->map(fn (LeaveRequest $leave): array => [
                        'id' => $leave->id,
                        'user_id' => $leave->user_id,
                        'type' => $leave->type->value,
                        'type_label' => $leave->type->label(),
                        'start_date' => $leave->start_date->toDateString(),
                        'end_date' => $leave->end_date->toDateString(),
                    ])
                    ->all();
            },
        );
    }

    public function approvedLeaveFor(User $user, Carbon $date): ?array
    {
        foreach ($this->approvedLeavesForMonth($date) as $leave) {
            if ((int) $leave['user_id'] !== (int) $user->id) {
                continue;
            }

            if ($date->toDateString() >= $leave['start_date'] && $date->toDateString() <= $leave['end_date']) {
                return $leave;
            }
        }

        return null;
    }

    public function pendingLeaveFor(User $user, Carbon $date): ?LeaveRequest
    {
        return LeaveRequest::query()
            ->where('user_id', $user->id)
            ->withStatus(LeaveStatus::Pending)
            ->overlapping($date->copy()->startOfDay(), $date->copy()->endOfDay())
            ->first();
    }

    /**
     * Assign atau ganti operator pada satu tanggal.
     *
     * @return array{schedule: DutySchedule, action: 'created'|'updated'|'replaced'}
     *
     * @throws ValidationException
     */
    public function assign(Carbon $date, User $operator, User $actor, ?string $note = null, bool $confirmPending = false): array
    {
        $date = $date->copy()->timezone($this->timezone())->startOfDay();
        $this->guardDateEditable($date, $actor, 'assign');

        $lockKey = 'duty:lock:'.$date->toDateString();

        $result = Cache::lock($lockKey, (int) config('duty_schedule.lock_seconds', 10))
            ->block((int) config('duty_schedule.lock_wait_seconds', 5), function () use ($date, $operator, $actor, $note, $confirmPending): array {
                return DB::transaction(function () use ($date, $operator, $actor, $note, $confirmPending): array {
                    $this->guardAssignable($date, $operator, $confirmPending);

                    $existing = DutySchedule::query()
                        ->with('operator:id,name')
                        ->whereDate('date', $date->toDateString())
                        ->lockForUpdate()
                        ->first();

                    $before = $existing === null ? null : [
                        'operator_id' => $existing->user_id,
                        'operator_name' => $existing->operator?->name,
                        'status' => $existing->status->value,
                    ];

                    if ($existing !== null && (int) $existing->user_id === (int) $operator->id) {
                        $existing->update([
                            'assigned_by' => $actor->id,
                            'note' => $note,
                            'status' => DutyStatus::Active,
                        ]);

                        return ['schedule' => $existing, 'action' => 'updated', 'before' => $before];
                    }

                    if ($existing !== null) {
                        $existing->update([
                            'user_id' => $operator->id,
                            'assigned_by' => $actor->id,
                            'note' => $note,
                            'status' => DutyStatus::Active,
                        ]);

                        return ['schedule' => $existing, 'action' => 'replaced', 'before' => $before];
                    }

                    $schedule = DutySchedule::create([
                        'date' => $date->toDateString(),
                        'user_id' => $operator->id,
                        'assigned_by' => $actor->id,
                        'note' => $note,
                        'status' => DutyStatus::Active,
                    ]);

                    return ['schedule' => $schedule, 'action' => 'created', 'before' => null];
                });
            });

        $this->invalidateForDate($date);
        DutyCache::forgetToday($date->toDateString());

        $eventType = $result['action'] === 'replaced' ? 'duty.schedule.replaced' : 'duty.schedule.assigned';

        AuditLogger::log(
            eventType: $eventType,
            category: 'jadwal',
            actor: $actor,
            request: request(),
            meta: [
                'date' => $date->toDateString(),
                'before' => $result['before'],
                'after' => [
                    'operator_id' => $operator->id,
                    'operator_name' => $operator->name,
                    'status' => DutyStatus::Active->value,
                ],
                'operator_id' => $operator->id,
                'operator_name' => $operator->name,
            ],
        );

        DutyScheduleChanged::dispatch($eventType, $date->toDateString(), $operator->id);

        return ['schedule' => $result['schedule'], 'action' => $result['action']];
    }

    /**
     * Hapus operator dari satu tanggal.
     *
     * @throws ValidationException
     */
    public function remove(Carbon $date, User $actor, ?int $scheduleId = null): bool
    {
        $date = $date->copy()->timezone($this->timezone())->startOfDay();

        // Jika ID record dikirim, selalu periksa tanggal record di DB (anti manipulasi payload).
        if ($scheduleId !== null) {
            $targetSchedule = DutySchedule::query()->find($scheduleId);
            if ($targetSchedule !== null) {
                $date = $targetSchedule->date->copy()->timezone($this->timezone())->startOfDay();
            }
        }

        $this->guardDateEditable($date, $actor, 'remove');

        $lockKey = 'duty:lock:'.$date->toDateString();

        $removed = Cache::lock($lockKey, (int) config('duty_schedule.lock_seconds', 10))
            ->block((int) config('duty_schedule.lock_wait_seconds', 5), function () use ($date): ?array {
                return DB::transaction(function () use ($date): ?array {
                    $schedule = DutySchedule::query()
                        ->with('operator:id,name')
                        ->whereDate('date', $date->toDateString())
                        ->lockForUpdate()
                        ->first();

                    if ($schedule === null) {
                        return null;
                    }

                    if ($schedule->isLocked()) {
                        throw ValidationException::withMessages([
                            'date' => DutySchedule::LOCKED_MESSAGE,
                        ]);
                    }

                    $snapshot = [
                        'user_id' => $schedule->user_id,
                        'operator_name' => $schedule->operator?->name,
                        'status' => $schedule->status->value,
                    ];

                    $schedule->delete();

                    return $snapshot;
                });
            });

        if ($removed === null) {
            return false;
        }

        $this->invalidateForDate($date);
        DutyCache::forgetToday($date->toDateString());

        AuditLogger::log(
            eventType: 'duty.schedule.removed',
            category: 'jadwal',
            actor: $actor,
            request: request(),
            meta: [
                'date' => $date->toDateString(),
                'before' => [
                    'operator_id' => $removed['user_id'],
                    'operator_name' => $removed['operator_name'],
                    'status' => $removed['status'],
                ],
                'after' => null,
                'operator_id' => $removed['user_id'],
            ],
        );

        DutyScheduleChanged::dispatch('duty.schedule.removed', $date->toDateString(), $removed['user_id']);

        return true;
    }

    /**
     * Salin jadwal dari minggu sebelumnya ke minggu target, melewati hari terkunci.
     *
     * @return array{copied: int, skipped_locked: int, skipped_other: int}
     */
    public function copyFromPreviousWeek(Carbon $targetMonday, User $actor): array
    {
        $targetMonday = $this->mondayOf($targetMonday);
        $sourceMonday = $targetMonday->copy()->subWeek();
        $sourceSunday = $sourceMonday->copy()->endOfWeek(Carbon::SUNDAY);

        $sourceSchedules = DutySchedule::query()
            ->with('operator')
            ->betweenDates($sourceMonday, $sourceSunday)
            ->get()
            ->keyBy(fn (DutySchedule $s): int => $s->date->isoWeekday());

        $copied = 0;
        $skippedLocked = 0;
        $skippedOther = 0;

        for ($offset = 0; $offset < 7; $offset++) {
            $targetDate = $targetMonday->copy()->addDays($offset);

            if (DutySchedule::isDateLocked($targetDate)) {
                $skippedLocked++;

                continue;
            }

            $source = $sourceSchedules->get($targetDate->isoWeekday());
            $operator = $source?->operator;
            if (! $source instanceof DutySchedule || ! $operator instanceof User) {
                $skippedOther++;

                continue;
            }

            try {
                $this->assign($targetDate, $operator, $actor, $source->note, true);
                $copied++;
            } catch (ValidationException) {
                $skippedOther++;
            }
        }

        AuditLogger::log(
            eventType: 'duty.schedule.week_copied',
            category: 'jadwal',
            actor: $actor,
            request: request(),
            meta: [
                'target_week' => $targetMonday->toDateString(),
                'source_week' => $sourceMonday->toDateString(),
                'copied' => $copied,
                'skipped_locked' => $skippedLocked,
                'skipped_other' => $skippedOther,
            ],
        );

        return [
            'copied' => $copied,
            'skipped_locked' => $skippedLocked,
            'skipped_other' => $skippedOther,
        ];
    }

    /**
     * Penggantian darurat khusus HARI INI tanpa menghapus jadwal operator semula.
     *
     * @throws ValidationException
     */
    public function emergencyOverride(Carbon $date, User $replacementOperator, User $actor, string $reason): DutyScheduleOverride
    {
        $date = $date->copy()->timezone($this->timezone())->startOfDay();
        $today = $this->today();

        if (! $date->isSameDay($today)) {
            $this->logLockedAttempt($date, $actor, 'emergency_override');

            throw ValidationException::withMessages([
                'date' => 'Penggantian darurat hanya diperbolehkan untuk jadwal hari ini.',
            ]);
        }

        $trimmedReason = trim($reason);
        if (mb_strlen($trimmedReason) < 10) {
            throw ValidationException::withMessages([
                'reason' => 'Alasan penggantian darurat wajib diisi minimal 10 karakter.',
            ]);
        }

        $this->guardAssignable($date, $replacementOperator, true, allowLockedToday: true);

        $lockKey = 'duty:lock:'.$date->toDateString();

        $result = Cache::lock($lockKey, (int) config('duty_schedule.lock_seconds', 10))
            ->block((int) config('duty_schedule.lock_wait_seconds', 5), function () use ($date, $replacementOperator, $actor, $trimmedReason): array {
                return DB::transaction(function () use ($date, $replacementOperator, $actor, $trimmedReason): array {
                    $existing = DutySchedule::query()
                        ->with('operator:id,name')
                        ->whereDate('date', $date->toDateString())
                        ->first();

                    if ($existing !== null && (int) $existing->user_id === (int) $replacementOperator->id) {
                        throw ValidationException::withMessages([
                            'user_id' => 'Operator pengganti harus berbeda dari operator yang terjadwal.',
                        ]);
                    }

                    $override = DutyScheduleOverride::query()->updateOrCreate(
                        ['date' => $date->toDateString()],
                        [
                            'duty_schedule_id' => $existing?->id,
                            'original_user_id' => $existing?->user_id,
                            'replacement_user_id' => $replacementOperator->id,
                            'created_by' => $actor->id,
                            'reason' => $trimmedReason,
                        ]
                    );

                    return ['override' => $override, 'existing' => $existing];
                });
            });

        $this->invalidateForDate($date);
        DutyCache::forgetToday($date->toDateString());

        /** @var DutySchedule|null $existing */
        $existing = $result['existing'];
        /** @var DutyScheduleOverride $override */
        $override = $result['override'];

        AuditLogger::log(
            eventType: 'duty.schedule.emergency_override',
            category: 'jadwal',
            actor: $actor,
            request: request(),
            meta: [
                'date' => $date->toDateString(),
                'original_operator_id' => $existing?->user_id,
                'original_operator_name' => $existing?->operator?->name,
                'replacement_operator_id' => $replacementOperator->id,
                'replacement_operator_name' => $replacementOperator->name,
                'reason' => $trimmedReason,
            ],
        );

        DutyScheduleChanged::dispatch('duty.schedule.emergency_override', $date->toDateString(), $replacementOperator->id);

        return $override;
    }

    public function guardDateEditable(Carbon $date, User $actor, string $action): void
    {
        if (DutySchedule::isDateLocked($date)) {
            $this->logLockedAttempt($date, $actor, $action);

            throw ValidationException::withMessages([
                'date' => DutySchedule::LOCKED_MESSAGE,
            ]);
        }
    }

    private function logLockedAttempt(Carbon $date, User $actor, string $action): void
    {
        AuditLogger::log(
            eventType: 'duty.schedule.locked_attempt',
            category: 'jadwal',
            actor: $actor,
            request: request(),
            meta: [
                'date' => $date->toDateString(),
                'action' => $action,
                'endpoint' => request()?->path(),
            ],
            severity: 'warning',
        );
    }

    /**
     * Validasi aturan bisnis sebelum menulis jadwal.
     *
     * @throws ValidationException
     */
    public function guardAssignable(Carbon $date, User $operator, bool $confirmPending = false, bool $allowLockedToday = false): void
    {
        if (! $allowLockedToday && DutySchedule::isDateLocked($date)) {
            throw ValidationException::withMessages([
                'date' => DutySchedule::LOCKED_MESSAGE,
            ]);
        }
        if (! $this->isWorkDay($date)) {
            throw ValidationException::withMessages([
                'date' => 'Hari Sabtu dan Minggu tidak memiliki jadwal piket.',
            ]);
        }

        $holiday = $this->holidayOn($date);

        if ($holiday !== null) {
            throw ValidationException::withMessages([
                'date' => "Tanggal {$this->formatDate($date)} adalah hari libur: {$holiday['name']}.",
            ]);
        }

        if (! $operator->isOperator() || ! $operator->is_active) {
            throw ValidationException::withMessages([
                'user_id' => 'Pengguna yang dipilih bukan operator aktif.',
            ]);
        }

        $approved = $this->approvedLeaveFor($operator, $date);

        if ($approved !== null) {
            throw ValidationException::withMessages([
                'user_id' => "{$operator->name} sedang {$approved['type_label']} (disetujui) pada tanggal tersebut.",
            ]);
        }

        $pending = $this->pendingLeaveFor($operator, $date);

        if ($pending !== null && ! $confirmPending) {
            throw ValidationException::withMessages([
                'confirm_pending' => "{$operator->name} memiliki pengajuan {$pending->type->label()} yang masih menunggu persetujuan pada tanggal tersebut. Konfirmasi untuk tetap menjadwalkan.",
            ]);
        }
    }

    /**
     * Ringkasan satu minggu untuk papan jadwal. Di-cache per minggu.
     *
     * @return array{
     *     week_start: string,
     *     week_end: string,
     *     week_label: string,
     *     is_current_week: bool,
     *     days: array<int, array<string, mixed>>
     * }
     */
    public function weekOverview(Carbon $monday): array
    {
        $monday = $this->mondayOf($monday);

        return Cache::remember(
            DutyCache::weekKey($monday),
            (int) config('duty_schedule.cache.week_ttl', 3600),
            fn (): array => $this->buildWeekOverview($monday),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function buildWeekOverview(Carbon $monday): array
    {
        $sunday = $monday->copy()->endOfWeek(Carbon::SUNDAY);
        $today = $this->today();

        $schedules = DutySchedule::query()
            ->with('operator:id,name,avatar_path')
            ->betweenDates($monday, $sunday)
            ->get()
            ->keyBy(fn (DutySchedule $schedule): string => $schedule->date->toDateString());

        $overrides = DutyScheduleOverride::query()
            ->with(['originalOperator:id,name,avatar_path', 'replacementOperator:id,name,avatar_path'])
            ->whereBetween('date', [$monday->toDateString(), $sunday->toDateString()])
            ->get()
            ->keyBy(fn (DutyScheduleOverride $override): string => $override->date->toDateString());

        $holidays = Holiday::query()
            ->betweenDates($monday, $sunday)
            ->get()
            ->keyBy(fn (Holiday $holiday): string => $holiday->date->toDateString());

        $approvedLeaves = LeaveRequest::query()
            ->withStatus(LeaveStatus::Approved)
            ->overlapping($monday, $sunday)
            ->get(['id', 'user_id', 'type', 'start_date', 'end_date']);

        $pendingLeaves = LeaveRequest::query()
            ->withStatus(LeaveStatus::Pending)
            ->overlapping($monday, $sunday)
            ->get(['id', 'user_id', 'type', 'start_date', 'end_date']);

        $days = [];

        for ($day = $monday->copy(); $day->lte($sunday); $day->addDay()) {
            $key = $day->toDateString();
            $schedule = $schedules->get($key);
            $holiday = $holidays->get($key);

            $approvedForDay = $approvedLeaves
                ->filter(fn (LeaveRequest $leave): bool => $leave->coversDate($day))
                ->map(fn (LeaveRequest $leave): array => [
                    'user_id' => $leave->user_id,
                    'type' => $leave->type->value,
                    'type_label' => $leave->type->label(),
                ])
                ->values()
                ->all();

            $pendingForDay = $pendingLeaves
                ->filter(fn (LeaveRequest $leave): bool => $leave->coversDate($day))
                ->map(fn (LeaveRequest $leave): array => [
                    'user_id' => $leave->user_id,
                    'type' => $leave->type->value,
                    'type_label' => $leave->type->label(),
                ])
                ->values()
                ->all();

            $isWorkDay = $this->isWorkDay($day);
            $override = $overrides->get($key);

            $days[] = [
                'date' => $key,
                'weekday' => $this->dayLabel($day),
                'is_work_day' => $isWorkDay,
                'is_weekend' => ! $isWorkDay,
                'is_today' => $day->isSameDay($today),
                'is_locked' => DutySchedule::isDateLocked($day),
                'can_emergency_override' => $day->isSameDay($today) && $isWorkDay && $holiday === null,
                'hours' => $isWorkDay ? $this->hoursFor($day) : null,
                'holiday' => $holiday === null ? null : [
                    'id' => $holiday->id,
                    'name' => $holiday->name,
                    'type' => $holiday->type->value,
                    'type_label' => $holiday->type->label(),
                ],
                'schedule' => $schedule === null ? null : [
                    'id' => $schedule->id,
                    'status' => $schedule->status->value,
                    'status_label' => $schedule->status->label(),
                    'note' => $schedule->note,
                    'operator' => [
                        'id' => $schedule->operator?->id,
                        'name' => $schedule->operator?->name,
                        'avatar_url' => $schedule->operator?->avatar_url,
                    ],
                ],
                'override' => $override === null ? null : [
                    'id' => $override->id,
                    'reason' => $override->reason,
                    'original_operator' => $override->originalOperator ? [
                        'id' => $override->originalOperator->id,
                        'name' => $override->originalOperator->name,
                        'avatar_url' => $override->originalOperator->avatar_url,
                    ] : null,
                    'replacement_operator' => [
                        'id' => $override->replacementOperator?->id,
                        'name' => $override->replacementOperator?->name,
                        'avatar_url' => $override->replacementOperator?->avatar_url,
                    ],
                    'created_at' => $override->created_at?->toIso8601String(),
                ],
                'approved_leaves' => $approvedForDay,
                'pending_leaves' => $pendingForDay,
            ];
        }

        return [
            'week_start' => $monday->toDateString(),
            'week_end' => $sunday->toDateString(),
            'week_label' => $monday->copy()->locale('id')->isoFormat('D MMM').' – '.$sunday->copy()->locale('id')->isoFormat('D MMM YYYY'),
            'is_current_week' => $monday->isSameWeek($today),
            'days' => $days,
        ];
    }

    /**
     * Tandai jadwal di rentang cuti sebagai konflik (tanpa menghapus).
     */
    public function markConflictsForLeave(LeaveRequest $leave): int
    {
        $affected = DutySchedule::query()
            ->where('user_id', $leave->user_id)
            ->whereDate('date', '>', $this->today()->toDateString())
            ->betweenDates($leave->start_date->copy()->startOfDay(), $leave->end_date->copy()->endOfDay())
            ->update(['status' => DutyStatus::Conflict]);

        DutyCache::forgetWeeksBetween($leave->start_date, $leave->end_date);
        DutyCache::forgetLeaveMonths($leave->start_date, $leave->end_date);

        if ($affected > 0) {
            DutyCache::forgetToday();
            DutyScheduleChanged::dispatch('duty.schedule.conflict', $leave->start_date->toDateString(), $leave->user_id);
        }

        return $affected;
    }

    /**
     * Tandai jadwal pada tanggal libur sebagai konflik (tanpa menghapus).
     */
    public function markConflictsForHoliday(Holiday $holiday): int
    {
        $affected = DutySchedule::query()
            ->whereDate('date', $holiday->date->toDateString())
            ->update(['status' => DutyStatus::Conflict]);

        DutyCache::forgetWeek($holiday->date);
        DutyCache::forgetToday($holiday->date->toDateString());

        if ($affected > 0) {
            DutyScheduleChanged::dispatch('duty.schedule.conflict', $holiday->date->toDateString(), null);
        }

        return $affected;
    }

    /**
     * Operator yang bertugas hari ini + status login pertamanya.
     *
     * @return array<string, mixed>|null
     */
    public function todayDuty(): ?array
    {
        $today = $this->today();
        $key = DutyCache::todayKey($today->toDateString());

        return Cache::remember($key, DutyCache::secondsUntilEndOfDay(), function () use ($today): ?array {
            $schedule = DutySchedule::query()
                ->with('operator:id,name,avatar_path')
                ->whereDate('date', $today->toDateString())
                ->first();

            $override = DutyScheduleOverride::query()
                ->with('replacementOperator:id,name,avatar_path')
                ->whereDate('date', $today->toDateString())
                ->first();

            if ($schedule === null && $override === null) {
                return null;
            }

            $effectiveUserId = $override?->replacement_user_id ?? $schedule?->user_id;
            $effectiveOperator = $override?->replacementOperator ?? $schedule?->operator;

            $login = OperatorLoginLog::query()
                ->where('user_id', $effectiveUserId)
                ->onDate($today->toDateString())
                ->orderBy('logged_in_at')
                ->first();

            return [
                'date' => $today->toDateString(),
                'hours' => $this->hoursFor($today),
                'holiday' => $this->holidayOn($today),
                'status' => $schedule?->status->value ?? DutyStatus::Active->value,
                'status_label' => $schedule?->status->label() ?? DutyStatus::Active->label(),
                'operator' => [
                    'id' => $effectiveOperator?->id,
                    'name' => $effectiveOperator?->name,
                    'avatar_url' => $effectiveOperator?->avatar_url,
                ],
                'login' => $login === null ? null : [
                    'logged_in_at' => $login->logged_in_at?->toIso8601String(),
                    'late_minutes' => $login->late_minutes,
                    'is_on_duty' => $login->is_on_duty,
                ],
            ];
        });
    }

    /**
     * Nama hari libur untuk beberapa tahun di sekitar tanggal acuan.
     * Dipakai frontend untuk menghitung hari kerja efektif pada rentang cuti.
     *
     * @return array<string, string>
     */
    public function holidayNamesAround(Carbon $date): array
    {
        $names = [];
        $year = (int) $date->format('Y');

        for ($y = $year - 1; $y <= $year + 1; $y++) {
            foreach ($this->holidaysForYear($y) as $key => $holiday) {
                $names[$key] = $holiday['name'];
            }
        }

        ksort($names);

        return $names;
    }

    /**
     * Data mentah satu bulan untuk kalender: jadwal, libur, dan cuti
     * pending/disetujui semua operator. Di-cache per bulan supaya satu kali
     * baca tidak menimbulkan N+1; penyaringan milik pengguna dilakukan di
     * calendarFor() sehingga detail cuti operator lain tidak pernah dikirim.
     *
     * @return array{days: array<string, array<string, mixed>>, leaves: array<int, array<string, mixed>>}
     */
    public function monthCalendarData(Carbon $month): array
    {
        $start = $month->copy()->startOfMonth();
        $end = $month->copy()->endOfMonth();

        return Cache::remember(
            DutyCache::calendarMonthKey($start),
            (int) config('duty_schedule.cache.calendar_ttl', 1800),
            function () use ($start, $end): array {
                $schedules = DutySchedule::query()
                    ->with('operator:id,name')
                    ->betweenDates($start, $end)
                    ->get()
                    ->keyBy(fn (DutySchedule $schedule): string => $schedule->date->toDateString());

                $holidays = Holiday::query()
                    ->betweenDates($start, $end)
                    ->get()
                    ->keyBy(fn (Holiday $holiday): string => $holiday->date->toDateString());

                $leaves = LeaveRequest::query()
                    ->with('user:id,name')
                    ->whereIn('status', [LeaveStatus::Pending, LeaveStatus::Approved])
                    ->overlapping($start, $end)
                    ->get(['id', 'user_id', 'type', 'start_date', 'end_date', 'status'])
                    ->map(fn (LeaveRequest $leave): array => [
                        'id' => $leave->id,
                        'user_id' => $leave->user_id,
                        'operator_name' => $leave->user?->name,
                        'type' => $leave->type->value,
                        'type_label' => $leave->type->label(),
                        'status' => $leave->status->value,
                        'status_label' => $leave->status->label(),
                        'start_date' => $leave->start_date->toDateString(),
                        'end_date' => $leave->end_date->toDateString(),
                    ])
                    ->values()
                    ->all();

                $days = [];

                for ($day = $start->copy(); $day->lte($end); $day->addDay()) {
                    $key = $day->toDateString();
                    $schedule = $schedules->get($key);
                    $holiday = $holidays->get($key);
                    $isWorkDay = $this->isWorkDay($day);

                    $days[$key] = [
                        'is_work_day' => $isWorkDay,
                        'hours' => $isWorkDay ? $this->hoursFor($day) : null,
                        'holiday' => $holiday === null ? null : [
                            'name' => $holiday->name,
                            'type' => $holiday->type->value,
                            'type_label' => $holiday->type->label(),
                        ],
                        'duty' => $schedule === null ? null : [
                            'operator_id' => $schedule->operator?->id,
                            'operator_name' => $schedule->operator?->name,
                            'status' => $schedule->status->value,
                            'status_label' => $schedule->status->label(),
                        ],
                    ];
                }

                return ['days' => $days, 'leaves' => $leaves];
            },
        );
    }

    /**
     * Kalender satu bulan untuk operator yang sedang login. Hanya cuti milik
     * sendiri yang dikirim lengkap; cuti operator lain tidak pernah bocor.
     *
     * @return array<string, mixed>
     */
    public function calendarFor(User $viewer, Carbon $month): array
    {
        $start = $month->copy()->startOfMonth();
        $end = $month->copy()->endOfMonth();
        $data = $this->monthCalendarData($start);

        $showOthers = (bool) config('duty_schedule.calendar.show_other_operators', true);
        $today = $this->today();

        // Status yang tidak lagi aktif (ditolak/dibatalkan) hanya perlu untuk
        // pemiliknya, jadi dibaca langsung tanpa ikut cache bersama.
        $personalLeaves = LeaveRequest::query()
            ->where('user_id', $viewer->id)
            ->whereIn('status', [LeaveStatus::Rejected, LeaveStatus::Cancelled])
            ->overlapping($start, $end)
            ->get(['id', 'user_id', 'type', 'start_date', 'end_date', 'status'])
            ->map(fn (LeaveRequest $leave): array => [
                'id' => $leave->id,
                'user_id' => $leave->user_id,
                'operator_name' => $viewer->name,
                'type' => $leave->type->value,
                'type_label' => $leave->type->label(),
                'status' => $leave->status->value,
                'status_label' => $leave->status->label(),
                'start_date' => $leave->start_date->toDateString(),
                'end_date' => $leave->end_date->toDateString(),
            ])
            ->all();

        $ownLeaves = [];

        foreach ([...$data['leaves'], ...$personalLeaves] as $leave) {
            if ((int) $leave['user_id'] === (int) $viewer->id) {
                $ownLeaves[] = $leave;
            }
        }

        $priority = [
            LeaveStatus::Approved->value => 0,
            LeaveStatus::Pending->value => 1,
            LeaveStatus::Rejected->value => 2,
            LeaveStatus::Cancelled->value => 3,
        ];

        $days = [];

        foreach ($data['days'] as $key => $day) {
            $duty = $day['duty'];
            $isMine = $duty !== null && (int) $duty['operator_id'] === (int) $viewer->id;
            $showName = $isMine || $showOthers;

            $leavesForDay = array_values(array_filter(
                $ownLeaves,
                fn (array $leave): bool => $key >= $leave['start_date'] && $key <= $leave['end_date'],
            ));

            usort(
                $leavesForDay,
                fn (array $a, array $b): int => ($priority[$a['status']] ?? 9) <=> ($priority[$b['status']] ?? 9),
            );

            $days[] = [
                'date' => $key,
                'weekday' => $this->dayLabel(Carbon::parse($key, $this->timezone())),
                'is_work_day' => $day['is_work_day'],
                'is_weekend' => ! $day['is_work_day'],
                'is_today' => $key === $today->toDateString(),
                'hours' => $day['hours'],
                'holiday' => $day['holiday'],
                'duty' => $duty === null ? null : [
                    'operator_id' => $showName ? $duty['operator_id'] : null,
                    'operator_name' => $showName ? $duty['operator_name'] : null,
                    'is_mine' => $isMine,
                    'status' => $duty['status'],
                    'status_label' => $duty['status_label'],
                    'is_conflict' => $duty['status'] === DutyStatus::Conflict->value,
                ],
                'my_leaves' => $leavesForDay,
            ];
        }

        return [
            'month' => $start->format('Y-m'),
            'label' => $start->copy()->locale('id')->isoFormat('MMMM YYYY'),
            'year' => (int) $start->format('Y'),
            'month_number' => (int) $start->format('n'),
            'today' => $today->toDateString(),
            'work_weekdays' => array_map('intval', (array) config('duty_schedule.work_days', [])),
            'days' => $days,
        ];
    }

    public function invalidateForDate(Carbon $date): void
    {
        DutyCache::forgetWeek($date);
        DutyCache::forgetToday($date->toDateString());
    }

    /**
     * Bersihkan seluruh cache yang bergantung pada jadwal.
     */
    public function flushCache(): void
    {
        DutyCache::forgetToday();
    }

    /**
     * @return array<int, string>
     */
    public static function holidayTypeLabels(): array
    {
        return array_map(fn (HolidayType $type): string => $type->label(), HolidayType::cases());
    }
}
