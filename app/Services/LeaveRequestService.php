<?php

namespace App\Services;

use App\Enums\LeaveStatus;
use App\Enums\LeaveType;
use App\Enums\UserRole;
use App\Events\DutyScheduleChanged;
use App\Models\Holiday;
use App\Models\LeaveRequest;
use App\Models\User;
use App\Notifications\DutyNotification;
use App\Support\DutyCache;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Alur pengajuan cuti/izin operator dan keputusan admin.
 *
 * Saat pengajuan disetujui, jadwal yang sudah ada pada rentang tersebut
 * TIDAK dihapus: statusnya diubah menjadi `conflict` oleh DutyScheduleService
 * lalu admin diminta memilih pengganti.
 */
class LeaveRequestService
{
    public function __construct(private readonly DutyScheduleService $dutySchedules) {}

    /**
     * @param  array{type: string, start_date: string, end_date: string, reason: string, attachment?: UploadedFile|null}  $data
     *
     * @throws ValidationException
     */
    public function submit(User $user, array $data): LeaveRequest
    {
        $start = Carbon::parse($data['start_date'])->startOfDay();
        $end = Carbon::parse($data['end_date'])->startOfDay();

        if ($end->lt($start)) {
            throw ValidationException::withMessages([
                'end_date' => 'Tanggal selesai tidak boleh sebelum tanggal mulai.',
            ]);
        }

        if (! $this->dutySchedules->isWorkDay($start)) {
            throw ValidationException::withMessages([
                'start_date' => 'Tanggal mulai harus hari kerja (Senin–Jumat).',
            ]);
        }

        $holiday = $this->dutySchedules->holidayOn($start);

        if ($holiday !== null) {
            throw ValidationException::withMessages([
                'start_date' => "Tanggal mulai tidak boleh hari libur: {$holiday['name']}.",
            ]);
        }

        // Tanggal lampau hanya untuk Sakit (lapor susulan); jenis lain
        // mengikuti aturan yang sama di backend dan UI.
        if ($start->lt($this->dutySchedules->today()) && $data['type'] !== LeaveType::Sakit->value) {
            throw ValidationException::withMessages([
                'start_date' => 'Tanggal mulai sudah lewat. Hanya pengajuan Sakit yang boleh diajukan untuk tanggal lampau.',
            ]);
        }

        $overlap = LeaveRequest::query()
            ->where('user_id', $user->id)
            ->whereIn('status', [LeaveStatus::Pending->value, LeaveStatus::Approved->value])
            ->overlapping($start, $end)
            ->exists();

        if ($overlap) {
            throw ValidationException::withMessages([
                'start_date' => 'Rentang tanggal bertumpang tindih dengan pengajuan lain yang masih aktif.',
            ]);
        }

        $attachmentPath = null;

        if (($data['attachment'] ?? null) instanceof UploadedFile) {
            $attachmentPath = $data['attachment']->store('leave-attachments', 'local');
        }

        $leave = LeaveRequest::create([
            'user_id' => $user->id,
            'type' => $data['type'],
            'start_date' => $start->toDateString(),
            'end_date' => $end->toDateString(),
            'reason' => $data['reason'],
            'attachment_path' => $attachmentPath,
            'status' => LeaveStatus::Pending,
        ]);

        // Pengajuan pending tampil di papan jadwal dan kalender operator.
        DutyCache::forgetWeeksBetween($start, $end);
        DutyScheduleChanged::dispatch('leave.request.submitted', $start->toDateString(), $user->id);

        AuditLogger::log(
            eventType: 'leave.request.submitted',
            category: 'jadwal',
            actor: $user,
            request: request(),
            meta: [
                'leave_request_id' => $leave->id,
                'type' => $leave->type->value,
                'start_date' => $start->toDateString(),
                'end_date' => $end->toDateString(),
            ],
        );

        $this->notifyAdmins(
            title: 'Pengajuan '.$leave->type->label().' baru',
            message: "{$user->name} mengajukan {$leave->type->label()} pada {$start->format('d/m/Y')} – {$end->format('d/m/Y')}.",
            url: route('dashboard.admin.duty-schedules.index', ['tab' => 'cuti']),
        );

        return $leave;
    }

    /**
     * @throws ValidationException
     */
    public function cancel(LeaveRequest $leave, User $actor): void
    {
        if (! $leave->isPending()) {
            throw ValidationException::withMessages([
                'status' => 'Hanya pengajuan berstatus menunggu yang dapat dibatalkan.',
            ]);
        }

        $leave->update(['status' => LeaveStatus::Cancelled]);

        DutyCache::forgetWeeksBetween($leave->start_date, $leave->end_date);
        DutyScheduleChanged::dispatch('leave.request.cancelled', $leave->start_date->toDateString(), $leave->user_id);

        AuditLogger::log(
            eventType: 'leave.request.cancelled',
            category: 'jadwal',
            actor: $actor,
            request: request(),
            meta: ['leave_request_id' => $leave->id],
        );
    }

    /**
     * Setujui pengajuan; tandai jadwal yang bentrok sebagai konflik.
     *
     * @return int jumlah jadwal yang ditandai konflik
     *
     * @throws ValidationException
     */
    public function approve(LeaveRequest $leave, User $admin, ?string $note = null): int
    {
        $conflicts = DB::transaction(function () use ($leave, $admin, $note): int {
            $locked = LeaveRequest::query()->whereKey($leave->id)->lockForUpdate()->firstOrFail();

            $this->guardPending($locked);

            $locked->update([
                'status' => LeaveStatus::Approved,
                'reviewed_by' => $admin->id,
                'reviewed_at' => now(),
                'review_note' => $note,
            ]);

            return $this->dutySchedules->markConflictsForLeave($locked);
        });

        DutyCache::forgetWeeksBetween($leave->start_date, $leave->end_date);
        DutyCache::forgetLeaveMonths($leave->start_date, $leave->end_date);
        DutyScheduleChanged::dispatch('leave.request.approved', $leave->start_date->toDateString(), $leave->user_id);

        AuditLogger::log(
            eventType: 'leave.request.approved',
            category: 'jadwal',
            actor: $admin,
            request: request(),
            meta: [
                'leave_request_id' => $leave->id,
                'operator_id' => $leave->user_id,
                'conflicts' => $conflicts,
            ],
        );

        $this->notifyUser(
            $leave->user_id,
            title: 'Pengajuan '.$leave->type->label().' disetujui',
            message: "Pengajuan {$leave->type->label()} Anda ({$leave->start_date->format('d/m/Y')} – {$leave->end_date->format('d/m/Y')}) telah disetujui.",
            url: route('dashboard.operator.duty-schedule.index'),
        );

        if ($conflicts > 0) {
            $this->notifyAdmins(
                title: 'Jadwal perlu pengganti',
                message: "{$conflicts} jadwal bentrok karena cuti {$leave->user->name} disetujui. Pilih operator pengganti.",
                url: route('dashboard.admin.duty-schedules.index'),
            );
        }

        return $conflicts;
    }

    /**
     * @throws ValidationException
     */
    public function reject(LeaveRequest $leave, User $admin, string $note): void
    {
        DB::transaction(function () use ($leave, $admin, $note): void {
            $locked = LeaveRequest::query()->whereKey($leave->id)->lockForUpdate()->firstOrFail();

            $this->guardPending($locked);

            $locked->update([
                'status' => LeaveStatus::Rejected,
                'reviewed_by' => $admin->id,
                'reviewed_at' => now(),
                'review_note' => $note,
            ]);
        });

        AuditLogger::log(
            eventType: 'leave.request.rejected',
            category: 'jadwal',
            actor: $admin,
            request: request(),
            meta: [
                'leave_request_id' => $leave->id,
                'operator_id' => $leave->user_id,
            ],
        );

        DutyCache::forgetWeeksBetween($leave->start_date, $leave->end_date);
        DutyScheduleChanged::dispatch('leave.request.rejected', $leave->start_date->toDateString(), $leave->user_id);

        $this->notifyUser(
            $leave->user_id,
            title: 'Pengajuan '.$leave->type->label().' ditolak',
            message: "Pengajuan {$leave->type->label()} Anda ditolak. Catatan: {$note}",
            url: route('dashboard.operator.duty-schedule.index'),
        );
    }

    /**
     * @throws ValidationException
     */
    private function guardPending(LeaveRequest $leave): void
    {
        if (! $leave->isPending()) {
            throw ValidationException::withMessages([
                'status' => 'Pengajuan ini sudah diproses sebelumnya.',
            ]);
        }
    }

    private function notifyAdmins(string $title, string $message, ?string $url): void
    {
        $adminIds = User::query()
            ->where('role', UserRole::Admin)
            ->where('is_active', true)
            ->pluck('id')
            ->all();

        if ($adminIds === []) {
            return;
        }

        Notification::send(
            User::query()->whereIn('id', $adminIds)->get(),
            new DutyNotification(
                type: 'jadwal_operator',
                data: ['title' => $title, 'message' => $message, 'url' => $url],
                recipientUserIds: $adminIds,
            ),
        );
    }

    private function notifyUser(int $userId, string $title, string $message, ?string $url): void
    {
        $user = User::query()->whereKey($userId)->first();

        if ($user === null) {
            return;
        }

        $user->notify(new DutyNotification(
            type: 'jadwal_operator',
            data: ['title' => $title, 'message' => $message, 'url' => $url],
            recipientUserIds: [$userId],
        ));
    }

    /**
     * Riwayat pengajuan milik satu operator, terbaru di atas.
     *
     * @param  array{status?: string|null, type?: string|null}  $filters
     * @return array{data: list<array<string, mixed>>, meta: array{current_page: int, last_page: int, per_page: int, total: int}}
     */
    public function historyFor(User $user, array $filters = [], int $page = 1, int $perPage = 10): array
    {
        $perPage = max(1, min($perPage, 50));

        $paginator = LeaveRequest::query()
            ->with('reviewer:id,name')
            ->where('user_id', $user->id)
            ->when(filled($filters['status'] ?? null), fn ($query) => $query->where('status', $filters['status']))
            ->when(filled($filters['type'] ?? null), fn ($query) => $query->where('type', $filters['type']))
            ->latest()
            ->orderByDesc('id')
            ->paginate($perPage, ['*'], 'page', max(1, $page));

        $holidayDates = $this->holidayDatesFor($paginator->getCollection());

        $items = $paginator->getCollection()
            ->map(fn (LeaveRequest $leave): array => $this->payload($leave, $this->countWorkDays($leave, $holidayDates)))
            ->values()
            ->all();

        return [
            'data' => $items,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ];
    }

    /**
     * Satu pengajuan milik operator yang sedang login, lengkap untuk dialog detail.
     *
     * @return array<string, mixed>
     */
    public function detailFor(LeaveRequest $leave): array
    {
        $leave->loadMissing('reviewer:id,name');

        return $this->payload(
            $leave,
            $this->countWorkDays($leave, $this->holidayDatesFor(collect([$leave]))),
        );
    }

    /**
     * Metadata lampiran aman untuk frontend tanpa membocorkan path internal disk.
     *
     * @return array{
     *     has_attachment: bool,
     *     attachment_url: string|null,
     *     attachment_download_url: string|null,
     *     attachment_name: string|null,
     *     attachment_mime: string|null,
     *     attachment_size: int|null,
     *     attachment_missing: bool
     * }
     */
    public function attachmentMetadata(LeaveRequest $leave): array
    {
        if (blank($leave->attachment_path)) {
            return [
                'has_attachment' => false,
                'attachment_url' => null,
                'attachment_download_url' => null,
                'attachment_name' => null,
                'attachment_mime' => null,
                'attachment_size' => null,
                'attachment_missing' => false,
            ];
        }

        $path = $leave->validatedAttachmentPath();
        $disk = Storage::disk('local');
        $exists = $path !== null && $disk->exists($path);
        $mime = $exists ? ($disk->mimeType($path) ?: null) : null;
        $size = $exists ? (int) $disk->size($path) : null;

        return [
            'has_attachment' => true,
            'attachment_url' => Route::has('leave-requests.attachment') ? route('leave-requests.attachment', $leave) : null,
            'attachment_download_url' => Route::has('leave-requests.attachment') ? route('leave-requests.attachment', ['leaveRequest' => $leave, 'download' => 1]) : null,
            'attachment_name' => $leave->safeAttachmentFilename($mime),
            'attachment_mime' => $mime,
            'attachment_size' => $size,
            'attachment_missing' => ! $exists,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(LeaveRequest $leave, int $workDays): array
    {
        return array_merge([
            'id' => $leave->id,
            'type' => $leave->type->value,
            'type_label' => $leave->type->label(),
            'start_date' => $leave->start_date->toDateString(),
            'end_date' => $leave->end_date->toDateString(),
            'days' => (int) $leave->start_date->diffInDays($leave->end_date) + 1,
            'work_days' => $workDays,
            'reason' => $leave->reason,
            'status' => $leave->status->value,
            'status_label' => $leave->status->label(),
            'reviewer_name' => $leave->reviewer?->name,
            'reviewed_at' => $leave->reviewed_at?->toIso8601String(),
            'review_note' => $leave->review_note,
            'created_at' => $leave->created_at?->toIso8601String(),
        ], $this->attachmentMetadata($leave));
    }

    /**
     * Tanggal libur pada rentang semua pengajuan di halaman ini, satu query.
     *
     * @param  Collection<int, LeaveRequest>  $leaves
     * @return array<string, true>
     */
    private function holidayDatesFor(Collection $leaves): array
    {
        if ($leaves->isEmpty()) {
            return [];
        }

        $start = $leaves->min(fn (LeaveRequest $leave): string => $leave->start_date->toDateString());
        $end = $leaves->max(fn (LeaveRequest $leave): string => $leave->end_date->toDateString());

        return Holiday::query()
            ->betweenDates(Carbon::parse($start), Carbon::parse($end))
            ->pluck('date')
            ->mapWithKeys(fn (Carbon $date): array => [$date->toDateString() => true])
            ->all();
    }

    /**
     * @param  array<string, true>  $holidayDates
     */
    private function countWorkDays(LeaveRequest $leave, array $holidayDates): int
    {
        $total = 0;

        for ($day = $leave->start_date->copy(); $day->lte($leave->end_date); $day->addDay()) {
            if ($this->dutySchedules->isWorkDay($day) && ! isset($holidayDates[$day->toDateString()])) {
                $total++;
            }
        }

        return $total;
    }

    public function deleteAttachment(LeaveRequest $leave): void
    {
        if (filled($leave->attachment_path)) {
            Storage::disk('local')->delete($leave->attachment_path);
        }
    }
}
