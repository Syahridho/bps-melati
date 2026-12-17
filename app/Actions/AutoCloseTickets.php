<?php

namespace App\Actions;

use App\Enums\UserRole;
use App\Events\TicketUpdated;
use App\Models\Setting;
use App\Models\Ticket;
use App\Models\TicketResponse;
use App\Models\TicketSlaBreach;
use App\Models\TicketStatusHistory;
use App\Models\User;
use App\Notifications\LaporanNotification;
use App\Services\AuditLogger;
use App\Services\TicketCacheInvalidator;
use App\Support\AppSettings;
use App\Support\SafeBroadcast;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Menutup tiket yang sudah dibalas petugas namun tidak dijawab pelapor sampai
 * melewati batas hari sesuai klasifikasi.
 *
 * Aturan yang dijaga di sini:
 *  - Hanya tiket berstatus `respon_awal` / `respon_substantif` yang jadi kandidat;
 *    tiket `baru` (belum pernah ditanggapi petugas) tidak pernah ditutup otomatis.
 *  - Titik awal hitungan = `last_staff_response_at`. Bila pelapor membalas
 *    pada atau setelah waktu tersebut, hitungan berhenti sampai petugas
 *    menanggapi lagi.
 *  - Pengaturan 0 / kosong / tidak valid = auto close dimatikan untuk
 *    klasifikasi tersebut (dilewati, bukan dianggap 1 hari).
 *  - Idempotent: UPDATE dijaga `whereIn('status', ...)`.
 *  - Satu tiket gagal tidak menghentikan tiket lain.
 */
class AutoCloseTickets
{
    public const CLOSED_REASON = 'auto_close';

    public const WAITING_FOR_REPORTER = 'reporter';

    public const WAITING_FOR_OPERATOR = 'operator';

    public const RATING_SOURCE_AUTO = 'auto';

    public const RATING_SOURCE_REPORTER = 'reporter';

    /**
     * Klasifikasi => key pengaturan.
     *
     * @var array<string, string>
     */
    public const SETTING_KEYS = [
        'pengaduan' => 'auto_close_pengaduan_days',
        'aspirasi' => 'auto_close_aspirasi_days',
        'permintaan_informasi' => 'auto_close_permintaan_informasi_days',
    ];

    /**
     * @var array<int, string>
     */
    public const CANDIDATE_STATUSES = ['respon_awal', 'respon_substantif'];

    /**
     * Jalankan penutupan.
     *
     * @param  int|null  $limit  Batasi jumlah tiket yang diproses per eksekusi.
     * @param  bool  $dryRun  Hanya laporkan kandidat, jangan mengubah data.
     */
    public function handle(?int $limit = null, bool $dryRun = false): AutoCloseResult
    {
        $result = AutoCloseResult::empty();
        $stopped = false;

        // 1. Fase menunggu pelapor -> tutup otomatis (closed_reason = auto_close, BUKAN kedaluwarsa).
        $this->expiredCandidateQuery()->chunkById(
            200,
            function ($tickets) use ($result, $limit, $dryRun, &$stopped): bool {
                foreach ($tickets as $ticket) {
                    if ($limit !== null && $result->total() >= $limit) {
                        $stopped = true;

                        return false;
                    }

                    $result->consider($ticket);

                    if ($dryRun) {
                        continue;
                    }

                    try {
                        $days = $ticket->last_staff_response_at !== null && $ticket->sla_deadline_at !== null
                            ? max(1, (int) round($ticket->last_staff_response_at->diffInHours($ticket->sla_deadline_at) / 24))
                            : 1;

                        if ($this->closeOne((int) $ticket->id, $days)) {
                            $result->markClosed((int) $ticket->id);
                        }
                    } catch (Throwable $e) {
                        report($e);

                        Log::error('Gagal memproses kandidat auto close.', [
                            'ticket_id' => $ticket->id,
                            'error' => $e->getMessage(),
                        ]);
                    }
                }

                return true;
            }
        );

        // 2. Fase menunggu operator -> tandai Kedaluwarsa (tiket tetap aktif & bisa dibalas)
        //    dan catat keterlambatan PIC saat itu di `ticket_sla_breaches`.
        $this->operatorBreachCandidateQuery()->chunkById(
            200,
            function ($tickets) use ($result, $limit, $dryRun): bool {
                foreach ($tickets as $ticket) {
                    if ($limit !== null && count($result->expiredCandidates) >= $limit) {
                        return false;
                    }

                    $result->considerExpired($ticket);

                    if ($dryRun) {
                        continue;
                    }

                    try {
                        if ($this->markExpiredOne((int) $ticket->id)) {
                            $result->markExpired((int) $ticket->id);
                        }
                    } catch (Throwable $e) {
                        report($e);

                        Log::error('Gagal menandai tiket kedaluwarsa.', [
                            'ticket_id' => $ticket->id,
                            'error' => $e->getMessage(),
                        ]);
                    }
                }

                return true;
            }
        );

        return $result;
    }

    /**
     * Query kandidat tiket menunggu pelapor yang tenggatnya sudah terlewati.
     *
     * @return Builder<Ticket>
     */
    public function expiredCandidateQuery(): Builder
    {
        return Ticket::query()
            ->whereIn('status', self::CANDIDATE_STATUSES)
            ->where('sla_waiting_for', self::WAITING_FOR_REPORTER)
            ->whereNotNull('sla_deadline_at')
            ->where('sla_deadline_at', '<=', now())
            ->whereDoesntHave('responses', function ($query): void {
                $query->where('is_system', false)
                    ->whereNull('user_id')
                    ->whereRaw(
                        'COALESCE(ticket_responses.sent_at, ticket_responses.created_at) >= COALESCE(tickets.last_staff_response_at, tickets.created_at)'
                    );
            });
    }

    /**
     * Query kandidat tiket menunggu operator yang tenggatnya sudah terlewati dan belum ditandai kedaluwarsa.
     *
     * @return Builder<Ticket>
     */
    public function operatorBreachCandidateQuery(): Builder
    {
        return Ticket::query()
            ->where('status', '!=', 'selesai')
            ->where('sla_waiting_for', self::WAITING_FOR_OPERATOR)
            ->where('is_expired', false)
            ->whereNotNull('sla_deadline_at')
            ->where('sla_deadline_at', '<=', now());
    }

    /**
     * Tandai satu tiket sebagai Kedaluwarsa (operator terlambat membalas),
     * catat ke `ticket_sla_breaches`, siarkan Reverb, dan beri notifikasi ke PIC + admin.
     * Idempotent: tidak membuat catatan ganda bila dijalankan ulang.
     */
    public function markExpiredOne(int $ticketId): bool
    {
        $marked = DB::transaction(function () use ($ticketId): bool {
            $ticket = Ticket::query()->lockForUpdate()->find($ticketId);

            if (
                $ticket === null
                || $ticket->status === 'selesai'
                || $ticket->is_expired
                || $ticket->sla_waiting_for !== self::WAITING_FOR_OPERATOR
                || $ticket->sla_deadline_at === null
                || $ticket->sla_deadline_at->isFuture()
            ) {
                return false;
            }

            $expiredAt = now();

            $updated = Ticket::query()
                ->whereKey($ticket->id)
                ->where('is_expired', false)
                ->update([
                    'is_expired' => true,
                    'expired_at' => $expiredAt,
                ]);

            if ($updated !== 1) {
                return false;
            }

            TicketSlaBreach::query()->create([
                'ticket_id' => $ticket->id,
                'pic_user_id' => $ticket->assigned_to,
                'deadline_at' => $ticket->sla_deadline_at,
                'expired_at' => $expiredAt,
                'responded_at' => null,
            ]);

            return true;
        }, 3);

        if (! $marked) {
            return false;
        }

        $ticket = Ticket::query()->find($ticketId);
        if ($ticket !== null) {
            app(TicketCacheInvalidator::class)->invalidateTicket($ticket);
            SafeBroadcast::send(
                'TicketUpdated',
                fn () => TicketUpdated::dispatch($ticket, null),
                ['ticket_id' => $ticket->id, 'reason' => 'sla_expired'],
            );
            $this->notifyExpired($ticket);
        }

        return true;
    }

    private function notifyExpired(Ticket $ticket): void
    {
        $recipientIds = User::query()
            ->where('role', UserRole::Admin->value)
            ->where('is_active', true)
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        if ($ticket->assigned_to !== null) {
            $pic = User::query()->whereKey($ticket->assigned_to)->where('is_active', true)->first();
            if ($pic !== null && ! in_array((int) $pic->id, $recipientIds, true)) {
                $recipientIds[] = (int) $pic->id;
            }
        }

        foreach ($recipientIds as $recipientId) {
            $user = User::query()->find($recipientId);
            if ($user === null) {
                continue;
            }

            $prefix = $user->isAdmin() ? '/dashboard/admin' : '/dashboard/operator';
            $user->notify(new LaporanNotification('tiket_kedaluwarsa', [
                'id' => $ticket->id,
                'ticket_number' => $ticket->ticket_number,
                'type' => 'tiket_kedaluwarsa',
                'title' => "Tiket {$ticket->ticket_number} Kedaluwarsa",
                'message' => 'Batas waktu tanggapan operator terlewati. Tiket masih aktif dan segera membutuhkan balasan.',
                'url' => "{$prefix}/incoming-reports/{$ticket->ticket_number}",
                'actor_name' => null,
            ], [$recipientId]));
        }
    }

    /**
     * Baca nilai hari per klasifikasi dari pengaturan.
     *
     * Nilai kosong, non-angka, atau <= 0 berarti auto close dimatikan untuk
     * klasifikasi tersebut sehingga tidak diproses.
     *
     * @return array<string, int>
     */
    public function resolveWindows(): array
    {
        $windows = [];

        foreach (self::SETTING_KEYS as $classification => $key) {
            $raw = Setting::get($key);

            if ($raw === null || trim((string) $raw) === '') {
                continue;
            }

            if (! ctype_digit(trim((string) $raw))) {
                Log::warning('Pengaturan auto close tidak valid, klasifikasi dilewati.', [
                    'key' => $key,
                    'value' => $raw,
                ]);

                continue;
            }

            $days = (int) $raw;

            if ($days <= 0) {
                continue;
            }

            $windows[$classification] = $days;
        }

        return $windows;
    }

    /**
     * Query kandidat untuk satu klasifikasi.
     *
     * @return Builder<Ticket>
     */
    public function candidateQuery(string $classification, int $days): Builder
    {
        return Ticket::query()
            ->where('classification', $classification)
            ->where('is_pengawasan', false)
            ->whereIn('status', self::CANDIDATE_STATUSES)
            ->whereNotNull('last_staff_response_at')
            ->where('last_staff_response_at', '<=', now()->subDays($days))
            ->whereDoesntHave('responses', function ($query): void {
                $query->where('is_system', false)
                    ->whereNull('user_id')
                    ->whereRaw(
                        'COALESCE(ticket_responses.sent_at, ticket_responses.created_at) >= tickets.last_staff_response_at'
                    );
            });
    }

    public function pengawasanCandidateQuery(int $days): Builder
    {
        return Ticket::query()
            ->where('is_pengawasan', true)
            ->whereIn('status', self::CANDIDATE_STATUSES)
            ->whereNotNull('last_staff_response_at')
            ->where('last_staff_response_at', '<=', now()->subDays($days))
            ->whereDoesntHave('responses', function ($query): void {
                $query->where('is_system', false)
                    ->whereNull('user_id')
                    ->whereRaw(
                        'COALESCE(ticket_responses.sent_at, ticket_responses.created_at) >= tickets.last_staff_response_at'
                    );
            });
    }

    /**
     * Tutup satu tiket di dalam transaksi + row lock, dengan pengecekan ulang
     * kondisi (pelapor bisa saja baru saja membalas).
     *
     * Status selesai dan rating otomatis (5 bintang, komentar NULL, asal
     * 'auto') disimpan dalam transaksi yang sama: bila salah satu gagal,
     * keduanya dibatalkan.
     */
    public function closeOne(int $ticketId, int $days): bool
    {
        try {
            $systemResponse = null;

            $closed = DB::transaction(function () use ($ticketId, $days, &$systemResponse): bool {
                $ticket = Ticket::query()->lockForUpdate()->find($ticketId);

                if ($ticket === null || ! in_array($ticket->status, self::CANDIDATE_STATUSES, true)) {
                    return false;
                }

                $deadline = $ticket->sla_deadline_at;
                if ($deadline === null && $ticket->last_staff_response_at !== null) {
                    $deadline = $ticket->last_staff_response_at->copy()->addDays($days);
                }

                if ($deadline === null || $deadline->isFuture()) {
                    return false;
                }

                // Cek ulang di dalam lock: kalau pelapor membalas sejak titik
                // awal hitungan, tiket ini tidak lagi layak ditutup.
                if ($ticket->last_staff_response_at !== null) {
                    $hasLaterReporterReply = $ticket->responses()
                        ->where('is_system', false)
                        ->whereNull('user_id')
                        ->whereRaw('COALESCE(sent_at, created_at) >= ?', [$ticket->last_staff_response_at])
                        ->exists();

                    if ($hasLaterReporterReply) {
                        return false;
                    }
                }

                $resolvedDays = max(1, $days);

                $completedAt = now();
                $previousStatus = $ticket->status;

                // Jangan menimpa rating yang sudah diberikan pelapor sebelum
                // tiket ditutup otomatis atau pada siklus sebelumnya.
                $applyRating = $this->shouldApplyAutoRating()
                    && $ticket->rating === null
                    && $ticket->first_completed_at === null;

                $systemResponse = $ticket->responses()->create([
                    'user_id' => null,
                    'type' => 'respon_substantif',
                    'is_system' => true,
                    'message' => self::systemMessage($resolvedDays),
                    'sent_at' => $completedAt,
                ]);

                $updated = Ticket::query()
                    ->whereKey($ticket->id)
                    ->whereIn('status', self::CANDIDATE_STATUSES)
                    ->update([
                        'status' => 'selesai',
                        'completed_at' => $completedAt,
                        'first_completed_at' => $ticket->first_completed_at ?? $completedAt,
                        'has_been_completed' => true,
                        'closed_reason' => self::CLOSED_REASON,
                        'is_expired' => false,
                        'expired_at' => null,
                        'sla_deadline_at' => null,
                        'sla_waiting_for' => null,
                    ]);

                if ($updated !== 1) {
                    return false;
                }

                TicketStatusHistory::query()->create([
                    'ticket_id' => $ticket->id,
                    'from_status' => $previousStatus,
                    'to_status' => 'selesai',
                    'reason' => 'auto_close',
                    'created_at' => $completedAt,
                ]);

                if ($applyRating) {
                    $this->saveAutoRating((int) $ticket->id, $completedAt);
                }

                return true;
            }, 3);

            if ($closed) {
                $ticket = Ticket::query()->find($ticketId);
                $this->recordAutoCloseAudit($ticket);
                app(TicketCacheInvalidator::class)->invalidateTicket($ticket);

                if ($ticket !== null && $systemResponse instanceof TicketResponse) {
                    SafeBroadcast::send(
                        'TicketUpdated',
                        fn () => TicketUpdated::dispatch($ticket, $systemResponse),
                        ['ticket_id' => $ticket->id, 'reason' => 'auto_close'],
                    );
                }
            }

            return $closed;
        } catch (Throwable $e) {
            report($e);

            Log::error('Gagal menutup satu tiket secara otomatis.', [
                'ticket_id' => $ticketId,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Rating otomatis hanya diberikan bila fitur Penilaian Pelapor aktif,
     * kecuali config memaksa rating walau fitur OFF.
     */
    public function shouldApplyAutoRating(): bool
    {
        return AppSettings::ratingEnabled()
            || (bool) config('auto_close.rating_ignores_toggle', false);
    }

    /**
     * Simpan rating 5 otomatis. Kondisi whereNull('rating') melindungi dari
     * balapan dengan rating pelapor yang masuk bersamaan.
     */
    protected function saveAutoRating(int $ticketId, Carbon $ratedAt): void
    {
        $updated = Ticket::query()
            ->whereKey($ticketId)
            ->whereNull('rating')
            ->update([
                'rating' => (int) config('auto_close.rating', 5),
                'rating_comment' => null,
                'rated_at' => $ratedAt,
                'rating_source' => self::RATING_SOURCE_AUTO,
            ]);

        if ($updated !== 1) {
            throw new RuntimeException('Rating otomatis gagal disimpan untuk tiket '.$ticketId.'.');
        }
    }

    /**
     * Catat penutupan otomatis pada audit log, termasuk info rating otomatis.
     * Komentar rating sengaja tidak pernah dicatat.
     */
    protected function recordAutoCloseAudit(?Ticket $ticket): void
    {
        if ($ticket === null) {
            return;
        }

        $ratingApplied = $ticket->rating_source === self::RATING_SOURCE_AUTO;

        AuditLogger::log(
            eventType: 'ticket.auto_closed',
            category: 'ticket',
            ticket: $ticket,
            meta: [
                'closed_reason' => self::CLOSED_REASON,
                'auto_rating_applied' => $ratingApplied,
                'rating' => $ratingApplied ? $ticket->rating : null,
                'rating_source' => $ratingApplied ? self::RATING_SOURCE_AUTO : null,
            ],
            severity: 'notice',
        );
    }

    /**
     * Hitung tenggat baru saat petugas membalas tiket (atau saat backfill),
     * berdasarkan pengaturan saat ini. Return null bila batas hari = 0 / nonaktif.
     */
    public static function computeDeadlineFor(Ticket $ticket, ?Carbon $from = null): ?Carbon
    {
        if ($from === null) {
            return null;
        }

        $days = null;
        if ($ticket->is_pengawasan) {
            $raw = trim((string) Setting::get('kadar_pengawasan_hari', '30'));
            if ($raw !== '' && ctype_digit($raw) && (int) $raw > 0) {
                $days = (int) $raw;
            }
        } else {
            $days = self::windows()[$ticket->classification] ?? null;
        }

        if ($days === null || $days <= 0) {
            return null;
        }

        return $from->copy()->addDays($days);
    }

    /**
     * Tenggat auto close aktif untuk satu tiket (diambil dari `sla_deadline_at`
     * yang sudah dibekukan saat balasan petugas), atau null bila hitung mundur
     * tidak berjalan / tiket sudah selesai.
     */
    public static function deadlineFor(Ticket $ticket): ?Carbon
    {
        if ($ticket->status === 'selesai') {
            return null;
        }

        if ($ticket->sla_deadline_at !== null) {
            return $ticket->sla_deadline_at->copy();
        }

        return null;
    }

    /**
     * Payload ringkas SLA / Kedaluwarsa untuk dipakai konsisten di tabel, detail, rekap, dan API.
     *
     * @return array{
     *     is_expired: bool,
     *     expired_at: string|null,
     *     sla_deadline_at: string|null,
     *     sla_remaining_seconds: int|null,
     *     sla_remaining_label: string|null
     * }
     */
    public static function slaPayload(Ticket $ticket): array
    {
        $tz = 'Asia/Jakarta';
        $isExpired = $ticket->isExpiredTicket();
        $expiredAt = $isExpired
            ? $ticket->expired_at?->copy()->timezone($tz)->toIso8601String()
            : null;
        $waitingFor = $ticket->status === 'selesai' ? null : $ticket->sla_waiting_for;
        $waitingLabel = match ($waitingFor) {
            self::WAITING_FOR_REPORTER => 'Menunggu pelapor',
            self::WAITING_FOR_OPERATOR => 'Menunggu operator',
            default => null,
        };
        $deadline = self::deadlineFor($ticket);

        if ($deadline === null) {
            return [
                'is_expired' => $isExpired,
                'expired_at' => $expiredAt,
                'sla_waiting_for' => $waitingFor,
                'sla_waiting_label' => $waitingLabel,
                'sla_deadline_at' => null,
                'sla_remaining_seconds' => null,
                'sla_remaining_label' => null,
            ];
        }

        $remainingSeconds = (int) now()->diffInSeconds($deadline, false);

        return [
            'is_expired' => $isExpired,
            'expired_at' => $expiredAt,
            'sla_waiting_for' => $waitingFor,
            'sla_waiting_label' => $waitingLabel,
            'sla_deadline_at' => $deadline->copy()->timezone($tz)->toIso8601String(),
            'sla_remaining_seconds' => max(0, $remainingSeconds),
            'sla_remaining_label' => self::formatRemaining($remainingSeconds),
        ];
    }

    public static function formatRemaining(int $seconds): string
    {
        if ($seconds <= 0) {
            return 'Lewat batas';
        }

        $days = intdiv($seconds, 86400);
        $hours = intdiv($seconds % 86400, 3600);
        $minutes = intdiv($seconds % 3600, 60);

        if ($days > 0) {
            return $hours > 0 ? "{$days} hari {$hours} jam" : "{$days} hari";
        }

        if ($hours > 0) {
            return $minutes > 0 ? "{$hours} jam {$minutes} menit" : "{$hours} jam";
        }

        return $minutes > 0 ? "{$minutes} menit" : '< 1 menit';
    }

    /**
     * @return array<string, int>
     */
    private static function windows(): array
    {
        $windows = [];

        foreach (self::SETTING_KEYS as $classification => $key) {
            $raw = trim((string) Setting::get($key));

            if ($raw === '' || ! ctype_digit($raw) || (int) $raw <= 0) {
                continue;
            }

            $windows[$classification] = (int) $raw;
        }

        return $windows;
    }

    /**
     * Teks entri sistem yang ditambahkan ke riwayat tanggapan.
     */
    public static function systemMessage(int $days): string
    {
        return "Laporan ditutup otomatis karena tidak ada balasan dari pelapor selama {$days} hari.";
    }
}
