<?php

namespace App\Models;

use App\Actions\AutoCloseTickets;
use App\Services\TicketCacheInvalidator;
use App\Services\TicketNumberGenerator;
use App\Support\ChannelFilter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

class Ticket extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'ticket_number',
        'period',
        'sequence',
        'classification',
        'title',
        'service_type',
        'satuan_tugas',
        'channel_id',
        'external_id',
        'external_parent_id',
        'external_permalink',
        'external_occurred_at',
        'external_author_handle',
        'sender_igsid',
        'psid',
        'media_id',
        'ig_comment_id',
        'ig_parent_id',
        'ig_root_comment_id',
        'instagram_thread_id',
        'merged_into_id',
        'parent_ticket_id',
        'ig_username',
        'ig_deleted_at',
        'reporter_name',
        'reporter_email',
        'reporter_wa',
        'content',
        'access_code',
        'status',
        'version',
        'is_read',
        'source_app',
        'channel_type',
        'is_backfill',
        'import_run_id',
        'created_by',
        'assigned_to',
        'assigned_at',
        'assignment_mode',
        'completed_at',
        'first_completed_at',
        'last_reopened_at',
        'reopen_count',
        'has_been_completed',
        'closed_reason',
        'is_expired',
        'expired_at',
        'last_staff_response_at',
        'sla_deadline_at',
        'sla_waiting_for',
        'last_inbound_dm_at',
        'dm_window_expires_at',
        'is_pengawasan',
        'pengawasan_at',
        'pengawasan_by',
        'is_flagged',
        'flagged_at',
        'flagged_by',
        'flag_note',
        'rating',
        'rating_comment',
        'rated_at',
        'rating_source',
    ];

    protected function casts(): array
    {
        return [
            'external_occurred_at' => 'datetime',
            'last_inbound_dm_at' => 'datetime',
            'dm_window_expires_at' => 'datetime',
            'is_read' => 'boolean',
            'is_backfill' => 'boolean',
            'is_pengawasan' => 'boolean',
            'completed_at' => 'datetime',
            'first_completed_at' => 'datetime',
            'last_reopened_at' => 'datetime',
            'reopen_count' => 'integer',
            'has_been_completed' => 'boolean',
            'assigned_at' => 'datetime',
            'pengawasan_at' => 'datetime',
            'last_staff_response_at' => 'datetime',
            'sla_deadline_at' => 'datetime',
            'is_expired' => 'boolean',
            'expired_at' => 'datetime',
            'sequence' => 'integer',
            'version' => 'integer',
            'is_flagged' => 'boolean',
            'flagged_at' => 'datetime',
            'rating' => 'integer',
            'rated_at' => 'datetime',
            'ig_deleted_at' => 'datetime',
            'import_run_id' => 'integer',
        ];
    }

    public function channel(): BelongsTo
    {
        return $this->belongsTo(Channel::class);
    }

    public function importRun(): BelongsTo
    {
        return $this->belongsTo(CommentImportRun::class, 'import_run_id');
    }

    public function instagramThread(): BelongsTo
    {
        return $this->belongsTo(InstagramThread::class, 'instagram_thread_id');
    }

    public function mergedInto(): BelongsTo
    {
        return $this->belongsTo(self::class, 'merged_into_id')->withTrashed();
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by')->withTrashed();
    }

    public function assignedTo(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to')->withTrashed();
    }

    public function assignee(): BelongsTo
    {
        return $this->assignedTo();
    }

    public function assignmentLogs(): HasMany
    {
        return $this->hasMany(TicketAssignmentLog::class)->latest('id');
    }

    /**
     * Tiket dianggap tanpa PIC aktif bila belum punya PIC, atau PIC-nya
     * sudah nonaktif/tidak tersedia/dihapus. Hanya relevan untuk mode claim
     * dan round robin; tiket mode free memang tanpa PIC.
     */
    public function isOrphaned(): bool
    {
        if (! in_array($this->assignment_mode, ['claim', 'round_robin'], true)) {
            return false;
        }

        if ($this->assigned_to === null) {
            return true;
        }

        $pic = $this->assignedTo;

        return $pic === null
            || $pic->trashed()
            || ! $pic->is_active
            || ! $pic->is_available;
    }

    public function pengawasanBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'pengawasan_by')->withTrashed();
    }

    public function flaggedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'flagged_by')->withTrashed();
    }

    public function parentTicket(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_ticket_id');
    }

    public function childTickets(): HasMany
    {
        return $this->hasMany(self::class, 'parent_ticket_id')->orderBy('id');
    }

    public static function computeDmWindowExpiresAt(Carbon $inboundAt): Carbon
    {
        $useHumanAgent = (bool) config('services.meta.use_human_agent_tag', true);

        return $useHumanAgent
            ? $inboundAt->copy()->addDays(7)
            : $inboundAt->copy()->addHours(24);
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(TicketAttachment::class);
    }

    public function responses(): HasMany
    {
        return $this->hasMany(TicketResponse::class);
    }

    public function statusHistories(): HasMany
    {
        return $this->hasMany(TicketStatusHistory::class)->orderBy('created_at')->orderBy('id');
    }

    /**
     * Respons terakhir pada tiket ini (terlama -> terbaru), dipakai untuk
     * label "dibalas oleh X" di halaman daftar.
     */
    public function lastResponse(): HasOne
    {
        return $this->hasOne(TicketResponse::class)->latestOfMany('id');
    }

    /**
     * Batasi daftar ke kanal terpilih. Induk yang dipilih otomatis mencakup
     * seluruh sub-kanalnya, dan id hasil ekspansi selalu unik.
     *
     * @param  array<int, int|string>  $channelIds
     */
    public function scopeFilterByChannels(Builder $query, array $channelIds): Builder
    {
        $ids = ChannelFilter::expand($channelIds);

        if ($ids === []) {
            return $query;
        }

        return $query->whereIn('channel_id', $ids);
    }

    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        if ($user->isAdmin() || $user->isOperator()) {
            return $query;
        }

        if ($user->isOperatorTim()) {
            return $query->where('created_by', $user->id);
        }

        return $query->whereRaw('1 = 0');
    }

    /**
     * Auto-close active tickets whose last response from admin/operator exceeded the configured auto-close days.
     *
     * Wrapper tipis atas {@see AutoCloseTickets} supaya tidak ada dua implementasi.
     */
    public static function autoCloseExpiredTickets(): int
    {
        return app(AutoCloseTickets::class)->handle()->closedCount();
    }

    /**
     * Single ticket auto-close check helper.
     *
     * Memakai action yang sama agar aturan (status kandidat, balasan pelapor
     * menghentikan hitungan, closed_reason) selalu konsisten.
     */
    public function checkAndAutoClose(): bool
    {
        if ($this->status === 'selesai' || $this->sla_deadline_at === null) {
            return false;
        }

        if ($this->sla_waiting_for !== AutoCloseTickets::WAITING_FOR_REPORTER) {
            return false;
        }

        if ($this->sla_deadline_at->isFuture()) {
            return false;
        }

        $days = $this->last_staff_response_at !== null
            ? max(1, (int) round($this->last_staff_response_at->diffInHours($this->sla_deadline_at) / 24))
            : 1;

        return app(AutoCloseTickets::class)->closeOne((int) $this->getKey(), $days);
    }

    public function isExpiredTicket(): bool
    {
        return (bool) $this->is_expired;
    }

    public function slaBreaches(): HasMany
    {
        return $this->hasMany(TicketSlaBreach::class);
    }

    protected static function booted(): void
    {
        // Cache invalidation is centralized in AppServiceProvider via TicketCacheInvalidator.
        static::updating(function (self $ticket): void {
            // Penilaian pertama dikunci: rating yang sudah terisi tidak boleh ditimpa atau direset.
            if ($ticket->getOriginal('rating') !== null) {
                foreach (['rating', 'rating_comment', 'rated_at', 'rating_source'] as $col) {
                    if ($ticket->isDirty($col)) {
                        $ticket->setAttribute($col, $ticket->getOriginal($col));
                    }
                }
            }
            // Bila status Kadar Pengawasan atau last_staff_response_at diubah langsung saat hitung mundur aktif,
            // sesuaikan tenggat agar tetap konsisten.
            if ($ticket->status !== 'selesai' && $ticket->last_staff_response_at !== null && ! $ticket->isDirty('sla_deadline_at')) {
                if ($ticket->isDirty('last_staff_response_at')) {
                    $deadline = AutoCloseTickets::computeDeadlineFor($ticket, $ticket->last_staff_response_at);
                    $ticket->sla_deadline_at = $deadline;
                    $ticket->sla_waiting_for = $deadline !== null ? AutoCloseTickets::WAITING_FOR_REPORTER : null;
                } elseif ($ticket->isDirty('is_pengawasan') && $ticket->sla_deadline_at !== null) {
                    $ticket->sla_deadline_at = AutoCloseTickets::computeDeadlineFor($ticket, $ticket->last_staff_response_at);
                }
            }
        });
    }

    /**
     * Mendapatkan prefix tiket berdasarkan klasifikasi.
     *
     * @return array{prefix: string, code: string}
     */
    public static function classificationMeta(string $classification): array
    {
        return match ($classification) {
            'pengaduan' => ['prefix' => 'L', 'code' => '1400'],
            'aspirasi' => ['prefix' => 'A', 'code' => '1400'],
            'permintaan_informasi' => ['prefix' => 'I', 'code' => '1400'],
            default => ['prefix' => 'X', 'code' => '0000'],
        };
    }

    /**
     * Kata sebutan jenis laporan dalam huruf kecil untuk konteks kalimat:
     * pengaduan | aspirasi | permintaan informasi | laporan (fallback).
     */
    public function classificationNoun(): string
    {
        return self::classificationNounFor($this->classification);
    }

    /**
     * Kata sebutan jenis laporan dengan huruf kapital di awal untuk awal kalimat.
     */
    public function classificationNounTitle(): string
    {
        return ucfirst($this->classificationNoun());
    }

    /**
     * Pemetaan nilai klasifikasi ke kata sebutan kalimat dengan fallback aman ke 'laporan'.
     */
    public static function classificationNounFor(?string $classification): string
    {
        return match ($classification) {
            'pengaduan' => 'pengaduan',
            'aspirasi' => 'aspirasi',
            'permintaan_informasi' => 'permintaan informasi',
            default => 'laporan',
        };
    }

    /**
     * Nama kanal publik (broadcast) untuk sebuah nomor tiket.
     *
     * Nomor tiket selalu memuat `/` (mis. `L-1400/102026/EE18`), sedangkan
     * protokol Pusher/Reverb hanya mengizinkan `[A-Za-z0-9_\-=,.@]` pada nama
     * kanal — memakai nomor mentah akan ditolak broadcaster dengan
     * "Invalid channel name". Karakter lain karena itu diganti `-`; nomor tiket
     * selalu berstruktur tetap sehingga hasil penggantian tetap unik.
     *
     * Padanan frontend ada di `resources/js/lib/incoming-reports-utils.ts`.
     */
    public static function publicChannelName(string $ticketNumber): string
    {
        return 'ticket.'.preg_replace('/[^A-Za-z0-9_\-=,.@]/', '-', $ticketNumber);
    }

    /**
     * Generate nomor tiket. Format: P-1400/MMYYYY/AA01
     * P = Prefix klasifikasi, MM = bulan, YYYY = tahun, AA = 2 huruf acak, 01 = nomor urut (AA100 jika >= 100)
     *
     * Delegasi ke {@see TicketNumberGenerator} supaya jalur
     * publik dan Input Data berbagi satu sumber kebenaran pembuatan nomor.
     */
    public static function generateTicketNumber(string $classification, string $period): array
    {
        return app(TicketNumberGenerator::class)->generate($classification, $period);
    }

    /**
     * Tiket aktif yang kolom PIC-nya benar-benar NULL (belum ditugaskan).
     */
    public function scopeWithoutPic(Builder $query): Builder
    {
        return $query->where('status', '!=', 'selesai')
            ->whereNull('assigned_to');
    }

    /**
     * Alias scope lama: tiket yang PIC-nya tidak aktif/tidak valid.
     */
    public function scopeWithInactivePic(Builder $query): Builder
    {
        return $this->scopeWithoutActivePic($query);
    }

    /**
     * Tiket aktif pada mode claim/round robin yang tidak memiliki PIC aktif.
     *
     * "Tidak memiliki PIC aktif" berarti assigned_to NULL, atau PIC-nya
     * hilang/tidak ditemukan, nonaktif, tidak tersedia, atau sudah dihapus.
     * Didefinisikan lewat satu `whereDoesntHave` agar badge dan daftar
     * memakai kondisi identik dan konsisten (termasuk operator yang sudah
     * dihapus keras / ID tidak valid).
     */
    public function scopeWithoutActivePic(Builder $query): Builder
    {
        return $query->where('status', '!=', 'selesai')
            ->whereIn('assignment_mode', ['claim', 'round_robin'])
            ->where(function (Builder $query): void {
                $query->whereNull('assigned_to')
                    ->orWhereDoesntHave('assignedTo', function (Builder $userQuery): void {
                        $userQuery->where('is_active', true)
                            ->where('is_available', true)
                            ->whereNull('deleted_at');
                    });
            });
    }

    /**
     * Laporan aktif yang belum punya PIC dan boleh dibagi massal oleh admin.
     *
     * Laporan Input Data (source_app = admin) dikecualikan karena PIC-nya
     * selalu pembuat tiket; laporan selesai juga tidak perlu dibagi.
     * Mode penugasan tiket sengaja TIDAK difilter agar laporan lama dari mode
     * Keroyokan / Ambil Tiket yang masih tanpa PIC ikut terbagi.
     */
    public function scopeEligibleForRedistribution(Builder $query): Builder
    {
        return $query->whereNull('assigned_to')
            ->where('status', '!=', 'selesai')
            ->where('source_app', '!=', 'admin');
    }

    /**
     * Tiket yang memiliki minimal satu catatan internal yang belum dikirim ke pelapor.
     * Konsisten dengan `TicketResponsePayload::deliveryState()` (`is_internal = true` dan `deliveredResponse === null`).
     */
    public function scopeWithUnsentInternalResponse(Builder $query): Builder
    {
        return $query->whereHas('responses', function (Builder $responseQuery): void {
            $responseQuery->where('is_internal', true)
                ->whereDoesntHave('deliveredResponse');
        });
    }

    /**
     * Filter tiket yang pernah mengalami keterlambatan SLA (tercatat di `ticket_sla_breaches`).
     */
    public function scopeEverExpired(Builder $query): Builder
    {
        return $query->whereExists(function ($sub): void {
            $sub->selectRaw('1')
                ->from('ticket_sla_breaches')
                ->whereColumn('ticket_sla_breaches.ticket_id', 'tickets.id');
        });
    }

    public function scopeApplyTabFilter(Builder $query, string $tab): Builder
    {
        return match ($tab) {
            'tanpa_pic' => $query->withoutActivePic(),
            'tanpa_pic_kosong' => $query->withoutPic(),
            'belum_dibaca' => $query->where('is_read', false),
            'pengaduan' => $query->where('classification', 'pengaduan'),
            'aspirasi' => $query->where('classification', 'aspirasi'),
            'permintaan', 'permintaan_informasi' => $query->where('classification', 'permintaan_informasi'),
            'respon_awal' => $query->where('status', 'respon_awal'),
            'respon_substantif' => $query->where('status', 'respon_substantif'),
            'berkadar_pengawasan' => $query->where('is_pengawasan', true),
            'ditandai' => $query->where('is_flagged', true),
            'internal_unsent' => $query->withUnsentInternalResponse(),
            'kedaluwarsa' => $query->where('is_expired', true),
            'selesai' => $query->where('status', 'selesai'),
            default => $query,
        };
    }

    /**
     * Filter tiket berdasarkan tanggal selesai inklusif (awal s/d akhir hari),
     * dengan fallback ke `updated_at` bila `completed_at` masih NULL pada data lama.
     */
    public function scopeCompletedBetween(Builder $query, string $fromDate, string $toDate): Builder
    {
        $start = $fromDate.' 00:00:00';
        $end = $toDate.' 23:59:59';

        return $query->where(function (Builder $dateQuery) use ($start, $end): void {
            $dateQuery->whereBetween('completed_at', [$start, $end])
                ->orWhere(function (Builder $fallbackQuery) use ($start, $end): void {
                    $fallbackQuery->whereNull('completed_at')
                        ->whereBetween('updated_at', [$start, $end]);
                });
        });
    }

    /**
     * Urutkan laporan selesai dari waktu selesai terbaru, dengan fallback `updated_at`
     * untuk data lama dan tie-breaker `id DESC` agar urutan stabil.
     */
    public function scopeOrderByCompletedDesc(Builder $query): Builder
    {
        return $query->orderByRaw('COALESCE(completed_at, first_completed_at, updated_at) DESC')
            ->orderByDesc('id');
    }

    public static function accessCodeRequired(): bool
    {
        return (bool) config('ticket.require_access_code', true);
    }

    public function accessCodeMatches(?string $code): bool
    {
        // Kode akses bersifat opsional: bila tidak dikirim, aksi tetap diizinkan.
        // Bila dikirim, harus cocok dengan kode yang tersimpan.
        if (blank($code)) {
            return true;
        }

        return filled($this->access_code)
            && hash_equals((string) $this->access_code, (string) $code);
    }

    /**
     * Nama platform media sosial bila tiket berasal dari impor komentar (instagram|facebook|youtube).
     */
    /**
     * ID root thread Instagram untuk bubble ini.
     */
    public function instagramRootId(): ?string
    {
        $root = trim((string) ($this->ig_root_comment_id ?? ''));
        if ($root !== '') {
            return $root;
        }

        $parent = trim((string) ($this->ig_parent_id ?? ''));
        if ($parent !== '') {
            return $parent;
        }

        $comment = trim((string) ($this->ig_comment_id ?? $this->external_id ?? ''));

        return $comment !== '' ? $comment : null;
    }

    /**
     * ID media (postingan) asal komentar Instagram.
     */
    public function instagramMediaId(): ?string
    {
        $media = trim((string) ($this->media_id ?? $this->external_parent_id ?? ''));

        return $media !== '' ? $media : null;
    }

    /**
     * ID komentar Instagram yang menjadi tujuan kirim untuk bubble ini:
     * induk komentar bila balasan, atau komentar itu sendiri untuk top-level.
     */
    public function instagramTargetCommentId(): ?string
    {
        $parent = trim((string) ($this->ig_parent_id ?? ''));
        if ($parent !== '') {
            return $parent;
        }

        $comment = trim((string) ($this->ig_comment_id ?? $this->external_id ?? ''));

        return $comment !== '' ? $comment : null;
    }

    public function instagramUsername(): ?string
    {
        $username = ltrim(trim((string) ($this->ig_username ?? $this->external_author_handle ?? '')), '@');

        return $username !== '' ? $username : null;
    }

    public function socialPlatform(): ?string
    {
        if (filled($this->source_app) && str_starts_with((string) $this->source_app, 'social_')) {
            $platform = substr((string) $this->source_app, 7);
            if (in_array($platform, ['instagram', 'facebook', 'youtube'], true)) {
                return $platform;
            }
        }

        $slug = $this->channel?->slug;

        return match ($slug) {
            'sosial-media-instagram' => 'instagram',
            'sosial-media-facebook' => 'facebook',
            'sosial-media-youtube' => 'youtube',
            default => null,
        };
    }
}
