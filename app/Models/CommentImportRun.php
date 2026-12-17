<?php

namespace App\Models;

use App\Support\ImportClassificationSummary;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

class CommentImportRun extends Model
{
    public const LOCK_TIMEOUT_SECONDS = 180;

    public const BACKFILL_STALE_SECONDS = 900;

    public const SUMMARY_CACHE_VERSION_KEY = 'social_import:summary:version';

    /**
     * Urutan resmi sumber impor media sosial (sumber kebenaran tunggal).
     *
     * @var list<string>
     */
    public const PLATFORMS = ['youtube', 'facebook', 'facebook_dm', 'instagram', 'instagram_dm'];

    /**
     * Pemetaan sumber impor ke platform channel sosial (sumber kebenaran tunggal).
     *
     * @var array<string, string>
     */
    public const CHANNEL_PLATFORM_MAP = [
        'youtube' => 'youtube',
        'facebook' => 'facebook',
        'facebook_dm' => 'facebook',
        'instagram' => 'instagram',
        'instagram_dm' => 'instagram',
    ];

    /**
     * Pemetaan platform channel sosial ke slug pada tabel `channels`.
     *
     * @var array<string, string>
     */
    public const CHANNEL_SLUG_MAP = [
        'youtube' => 'sosial-media-youtube',
        'facebook' => 'sosial-media-facebook',
        'instagram' => 'sosial-media-instagram',
    ];

    public static function channelPlatformFor(string $source): ?string
    {
        return self::CHANNEL_PLATFORM_MAP[$source] ?? null;
    }

    public static function channelSlugFor(string $source): ?string
    {
        $platform = self::channelPlatformFor($source);

        return $platform !== null ? (self::CHANNEL_SLUG_MAP[$platform] ?? null) : null;
    }

    public static function resolveChannelFor(string $source, bool $activeOnly = false): ?Channel
    {
        $slug = self::channelSlugFor($source);
        if ($slug === null) {
            return null;
        }

        $query = Channel::query()->where('slug', $slug);
        if ($activeOnly) {
            $query->where('is_active', true);
        }

        return $query->first();
    }

    protected $fillable = [
        'platform',
        'is_backfill',
        'range_preset',
        'since',
        'until',
        'skip_existing',
        'max_comments',
        'media_total',
        'media_processed',
        'status',
        'started_at',
        'finished_at',
        'cancel_requested_at',
        'fetched',
        'created',
        'appended',
        'reopened',
        'echo',
        'skipped',
        'skipped_reasons',
        'pengaduan_count',
        'aspirasi_count',
        'permintaan_informasi_count',
        'thread_reply_count',
        'cursor_state',
        'error_message',
        'triggered_by',
        'trigger_source',
        'user_id',
    ];

    protected function casts(): array
    {
        return [
            'is_backfill' => 'boolean',
            'since' => 'datetime',
            'until' => 'datetime',
            'skip_existing' => 'boolean',
            'max_comments' => 'integer',
            'media_total' => 'integer',
            'media_processed' => 'integer',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'cancel_requested_at' => 'datetime',
            'fetched' => 'integer',
            'created' => 'integer',
            'appended' => 'integer',
            'reopened' => 'integer',
            'echo' => 'integer',
            'skipped' => 'integer',
            'skipped_reasons' => 'array',
            'pengaduan_count' => 'integer',
            'aspirasi_count' => 'integer',
            'permintaan_informasi_count' => 'integer',
            'thread_reply_count' => 'integer',
            'cursor_state' => 'array',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function tickets(): HasMany
    {
        return $this->hasMany(Ticket::class, 'import_run_id');
    }

    public function isStaleRunning(): bool
    {
        if (! in_array($this->status, ['running', 'queued'], true)) {
            return false;
        }

        $reference = $this->is_backfill
            ? ($this->updated_at ?? $this->started_at ?? $this->created_at)
            : ($this->started_at ?? $this->created_at);
        if ($reference === null) {
            return true;
        }

        $timeout = $this->is_backfill ? self::BACKFILL_STALE_SECONDS : self::LOCK_TIMEOUT_SECONDS;

        return $reference->diffInSeconds(now()) >= $timeout;
    }

    public function isCancelRequested(): bool
    {
        return $this->cancel_requested_at !== null || $this->status === 'cancelled';
    }

    public function canResume(): bool
    {
        return $this->is_backfill
            && $this->status === 'failed'
            && is_array($this->cursor_state)
            && is_array($this->cursor_state['items'] ?? null)
            && count($this->cursor_state['items']) > 0;
    }

    /**
     * @return array<string, mixed>
     */
    public function classificationSummary(): array
    {
        return ImportClassificationSummary::build(
            fetched: (int) $this->fetched,
            pengaduan: (int) $this->pengaduan_count,
            aspirasi: (int) $this->aspirasi_count,
            permintaanInformasi: (int) $this->permintaan_informasi_count,
            threadReplies: (int) $this->thread_reply_count,
            skipped: (int) $this->skipped,
            created: (int) $this->created,
        );
    }

    public function resolvedTriggerSource(): string
    {
        if ($this->trigger_source === 'schedule' || in_array($this->triggered_by, ['scheduler', 'cli'], true)) {
            return 'schedule';
        }

        return 'manual';
    }

    public function resolvedTriggeredByName(): string
    {
        if ($this->resolvedTriggerSource() === 'schedule') {
            return 'Otomatis (jadwal)';
        }

        return $this->user?->name ?? 'Sistem';
    }

    public static function invalidateSummaryCache(): void
    {
        Cache::forever(self::SUMMARY_CACHE_VERSION_KEY, (string) hrtime(true));
    }

    /**
     * Agregasi sebaran klasifikasi gabungan dengan satu query SQL (tanpa N+1).
     *
     * @return array<string, mixed>
     */
    public static function aggregateSummary(string $period = '7d', string $platform = 'all', string $source = 'all'): array
    {
        $period = in_array($period, ['today', '7d', '30d', 'all'], true) ? $period : '7d';
        $platform = in_array($platform, array_merge(['all'], self::PLATFORMS), true) ? $platform : 'all';
        $source = in_array($source, ['all', 'manual', 'schedule'], true) ? $source : 'all';

        $version = (string) Cache::rememberForever(
            self::SUMMARY_CACHE_VERSION_KEY,
            static fn (): string => (string) now()->getTimestampMs(),
        );

        $cacheKey = "social_import:summary:{$period}:{$platform}:{$source}:{$version}";

        return Cache::remember($cacheKey, 300, static function () use ($period, $platform, $source): array {
            $tz = 'Asia/Jakarta';
            $now = Carbon::now($tz);

            $since = match ($period) {
                'today' => $now->copy()->startOfDay()->utc(),
                '7d' => $now->copy()->subDays(6)->startOfDay()->utc(),
                '30d' => $now->copy()->subDays(29)->startOfDay()->utc(),
                default => null,
            };

            $row = self::query()
                ->whereIn('status', ['success', 'cancelled'])
                ->when($platform !== 'all', fn ($q) => $q->where('platform', $platform))
                ->when($source !== 'all', fn ($q) => $q->where('trigger_source', $source))
                ->when($since !== null, fn ($q) => $q->whereRaw('COALESCE(started_at, created_at) >= ?', [$since]))
                ->selectRaw('
                    COUNT(*) as runs_count,
                    COALESCE(SUM(fetched), 0) as total_fetched,
                    COALESCE(SUM(created), 0) as total_created,
                    COALESCE(SUM(skipped), 0) as total_skipped,
                    COALESCE(SUM(pengaduan_count), 0) as total_pengaduan,
                    COALESCE(SUM(aspirasi_count), 0) as total_aspirasi,
                    COALESCE(SUM(permintaan_informasi_count), 0) as total_permintaan,
                    COALESCE(SUM(thread_reply_count), 0) as total_thread_replies
                ')
                ->first();

            $fetched = (int) ($row?->total_fetched ?? 0);
            $created = (int) ($row?->total_created ?? 0);
            $skipped = (int) ($row?->total_skipped ?? 0);
            $pengaduan = (int) ($row?->total_pengaduan ?? 0);
            $aspirasi = (int) ($row?->total_aspirasi ?? 0);
            $permintaan = (int) ($row?->total_permintaan ?? 0);
            $threadReplies = (int) ($row?->total_thread_replies ?? 0);

            return [
                'period' => $period,
                'platform' => $platform,
                'source' => $source,
                'runs_count' => (int) ($row?->runs_count ?? 0),
                'fetched' => $fetched,
                'created' => $created,
                'skipped' => $skipped,
                'summary' => ImportClassificationSummary::build(
                    fetched: $fetched,
                    pengaduan: $pengaduan,
                    aspirasi: $aspirasi,
                    permintaanInformasi: $permintaan,
                    threadReplies: $threadReplies,
                    skipped: $skipped,
                    created: $created,
                ),
            ];
        });
    }

    /**
     * Pangkas riwayat impor lama sesuai retensi sambil mempertahankan run terbaru per platform.
     */
    public static function pruneOldRuns(?int $retentionDays = null): int
    {
        $days = max(7, $retentionDays ?? (int) config('services.social_import.history_retention_days', 90));
        $cutoff = now()->subDays($days);

        $latestIds = self::query()
            ->selectRaw('MAX(id) as max_id')
            ->groupBy('platform')
            ->pluck('max_id')
            ->filter()
            ->all();

        $deleted = self::query()
            ->where('created_at', '<', $cutoff)
            ->when($latestIds !== [], fn ($q) => $q->whereNotIn('id', $latestIds))
            ->delete();

        if ($deleted > 0) {
            self::invalidateSummaryCache();
        }

        return $deleted;
    }

    /**
     * Format ringkas status platform untuk respons API & props Inertia.
     *
     * @return array<string, mixed>
     */
    public static function statusPayloadFor(string $platform): array
    {
        $latest = self::with('user:id,name')
            ->where('platform', $platform)
            ->latest('id')
            ->first();

        if ($latest === null) {
            return [
                'id' => null,
                'platform' => $platform,
                'status' => 'idle',
                'is_backfill' => false,
                'range_preset' => 'latest',
                'since' => null,
                'until' => null,
                'media_total' => 0,
                'media_processed' => 0,
                'started_at' => null,
                'finished_at' => null,
                'fetched' => 0,
                'created' => 0,
                'skipped' => 0,
                'skipped_reasons' => [],
                'trigger_source' => 'manual',
                'triggered_by_name' => null,
                'classification_summary' => ImportClassificationSummary::build(0, 0, 0, 0, 0, 0, 0),
                'error_message' => null,
                'can_cancel' => false,
                'can_resume' => false,
            ];
        }

        // Jangan biarkan status running/queued menggantung selamanya bila worker mati.
        if ($latest->isStaleRunning()) {
            $defaultTimeoutMessage = (int) $latest->fetched === 0
                ? 'Proses impor tidak diproses dalam 3 menit (timeout). Pastikan queue worker / Horizon sedang berjalan.'
                : 'Proses impor terhenti sebelum selesai (timeout).';

            $latest->update([
                'status' => 'failed',
                'finished_at' => now(),
                'error_message' => $latest->error_message ?: $defaultTimeoutMessage,
            ]);
        }

        return [
            'id' => $latest->id,
            'platform' => $platform,
            'status' => self::normalizeStatus($latest->status),
            'is_backfill' => (bool) $latest->is_backfill,
            'range_preset' => $latest->range_preset ?? 'latest',
            'since' => $latest->since?->toIso8601String(),
            'until' => $latest->until?->toIso8601String(),
            'media_total' => (int) $latest->media_total,
            'media_processed' => (int) $latest->media_processed,
            'started_at' => $latest->started_at?->toIso8601String(),
            'finished_at' => $latest->finished_at?->toIso8601String(),
            'fetched' => (int) $latest->fetched,
            'created' => (int) $latest->created,
            'appended' => (int) ($latest->appended ?? 0),
            'reopened' => (int) ($latest->reopened ?? 0),
            'echo' => (int) ($latest->echo ?? 0),
            'skipped' => (int) $latest->skipped,
            'skipped_reasons' => (array) ($latest->skipped_reasons ?? []),
            'trigger_source' => $latest->resolvedTriggerSource(),
            'triggered_by_name' => $latest->resolvedTriggeredByName(),
            'classification_summary' => $latest->classificationSummary(),
            'error_message' => $latest->error_message,
            'can_cancel' => in_array($latest->status, ['queued', 'running'], true) && $latest->cancel_requested_at === null,
            'can_resume' => $latest->canResume(),
        ];
    }

    public static function normalizeStatus(?string $status): string
    {
        return match ($status) {
            'completed' => 'success',
            null, '' => 'idle',
            default => $status,
        };
    }

    /**
     * @return array<string, mixed>
     */
    public function toHistoryItem(): array
    {
        return [
            'id' => $this->id,
            'platform' => $this->platform,
            'status' => self::normalizeStatus($this->status),
            'is_backfill' => (bool) $this->is_backfill,
            'range_preset' => $this->range_preset ?? 'latest',
            'since' => $this->since?->toIso8601String(),
            'until' => $this->until?->toIso8601String(),
            'fetched' => (int) $this->fetched,
            'created' => (int) $this->created,
            'appended' => (int) ($this->appended ?? 0),
            'reopened' => (int) ($this->reopened ?? 0),
            'echo' => (int) ($this->echo ?? 0),
            'skipped' => (int) $this->skipped,
            'skipped_reasons' => (array) ($this->skipped_reasons ?? []),
            'media_total' => (int) $this->media_total,
            'media_processed' => (int) $this->media_processed,
            'started_at' => $this->started_at?->toIso8601String(),
            'finished_at' => $this->finished_at?->toIso8601String(),
            'trigger_source' => $this->resolvedTriggerSource(),
            'triggered_by_name' => $this->resolvedTriggeredByName(),
            'classification_summary' => $this->classificationSummary(),
            'error_message' => $this->error_message,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function recentHistory(int $limit = 15): array
    {
        return self::with('user:id,name')
            ->latest('id')
            ->limit($limit)
            ->get()
            ->map(fn (self $run): array => $run->toHistoryItem())
            ->values()
            ->all();
    }

    /**
     * Riwayat impor terpaginasi untuk modal (tanpa N+1).
     *
     * @return array<string, mixed>
     */
    public static function paginatedHistory(
        string $platform = 'all',
        string $source = 'all',
        string $status = 'all',
        int $perPage = 10,
    ): array {
        $platform = in_array($platform, array_merge(['all'], self::PLATFORMS), true) ? $platform : 'all';
        $source = in_array($source, ['all', 'manual', 'schedule'], true) ? $source : 'all';
        $status = in_array($status, ['all', 'success', 'failed', 'running', 'cancelled'], true) ? $status : 'all';
        $perPage = max(5, min(25, $perPage));

        $paginator = self::with('user:id,name')
            ->when($platform !== 'all', fn ($q) => $q->where('platform', $platform))
            ->when($source !== 'all', fn ($q) => $q->where('trigger_source', $source))
            ->when($status !== 'all', function ($q) use ($status): void {
                if ($status === 'running') {
                    $q->whereIn('status', ['running', 'queued']);
                } else {
                    $q->where('status', $status);
                }
            })
            ->latest('id')
            ->paginate($perPage);

        return [
            'data' => $paginator->getCollection()->map(fn (self $run): array => $run->toHistoryItem())->values()->all(),
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'per_page' => $paginator->perPage(),
            'total' => $paginator->total(),
            'from' => $paginator->firstItem(),
            'to' => $paginator->lastItem(),
        ];
    }
}
