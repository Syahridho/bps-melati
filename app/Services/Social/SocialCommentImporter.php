<?php

namespace App\Services\Social;

use App\Enums\CommentSkipReason;
use App\Enums\EmailStatus;
use App\Events\InboxUpdated;
use App\Events\TicketCreated;
use App\Events\TicketUpdated;
use App\Models\Channel;
use App\Models\CommentImportRun;
use App\Models\InstagramThread;
use App\Models\Setting;
use App\Models\SocialReplyDelivery;
use App\Models\Ticket;
use App\Models\TicketResponse;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\NewReportNotificationService;
use App\Services\TicketAssignmentService;
use App\Services\TicketCacheInvalidator;
use App\Services\TicketLifecycleService;
use App\Support\SafeBroadcast;
use App\Support\WibDate;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class SocialCommentImporter
{
    public function __construct(
        private readonly TicketAssignmentService $assignmentService,
        private readonly NewReportNotificationService $notifier,
    ) {}

    /**
     * @param  list<NormalizedSocialComment>  $comments
     */
    public function import(string $platform, Channel $channel, array $comments, ?Carbon $since = null): int
    {
        return $this->importWithStats($platform, $channel, $comments, $since)['created'];
    }

    public static function lockKey(string $platform): string
    {
        return "social_import:lock:{$platform}";
    }

    /**
     * Jalankan impor penuh untuk satu platform dengan Redis lock dan pencatatan CommentImportRun.
     */
    public function runPlatform(string $platform, ?User $triggeredBy = null, string $triggerSource = 'manual'): CommentImportRun
    {
        $lock = Cache::lock(self::lockKey($platform), CommentImportRun::LOCK_TIMEOUT_SECONDS);
        if (! $lock->get()) {
            throw new \RuntimeException("Impor {$this->platformLabel($platform)} sedang berjalan.");
        }

        $triggerSource = $triggerSource === 'schedule' ? 'schedule' : 'manual';

        $run = CommentImportRun::query()
            ->where('platform', $platform)
            ->where('status', 'running')
            ->latest('id')
            ->first();

        if ($run === null || $run->isStaleRunning()) {
            $run = CommentImportRun::create([
                'platform' => $platform,
                'status' => 'running',
                'started_at' => now(),
                'triggered_by' => $triggeredBy !== null
                    ? 'user:'.$triggeredBy->id
                    : ($triggerSource === 'schedule' ? 'scheduler' : 'cli'),
                'trigger_source' => $triggerSource,
                'user_id' => $triggeredBy?->id,
            ]);
        }

        try {
            $channel = $this->resolveChannel($platform);
            if ($channel === null) {
                throw new \RuntimeException("Channel sosial untuk {$platform} tidak ditemukan.");
            }

            $fetcher = $this->resolveFetcher($platform);
            $cursorKey = "social_import_{$platform}_last_synced_at";
            $since = $this->parseCursor(Setting::get($cursorKey));

            $comments = $fetcher->fetchNewComments($since);
            $stats = $this->importWithStats($platform, $channel, $comments, $since, importRunId: $run->id);

            $threadReplies = (int) ($stats['thread_replies'] ?? 0);

            if ($platform === 'instagram') {
                $threadStats = app(InstagramThreadSyncService::class)->syncOpenThreads();
                $syncedTotal = (int) ($threadStats['own_synced'] ?? 0) + (int) ($threadStats['other_synced'] ?? 0);
                $stats['fetched'] = (int) ($stats['fetched'] ?? 0) + (int) ($threadStats['fetched'] ?? 0);
                $stats['created'] = (int) ($stats['created'] ?? 0) + $syncedTotal;
                $threadReplies += (int) ($threadStats['other_synced'] ?? 0);
                if (($threadStats['own_synced'] ?? 0) > 0) {
                    $reasons = $stats['skipped_reasons'] ?? [];
                    $reasons[CommentSkipReason::OwnReply->value] = ($reasons[CommentSkipReason::OwnReply->value] ?? 0) + $threadStats['own_synced'];
                    $stats['skipped_reasons'] = $reasons;
                    $stats['skipped'] = (int) ($stats['skipped'] ?? 0) + (int) $threadStats['own_synced'];
                }
            }

            $latest = $since;
            foreach ($comments as $comment) {
                if ($latest === null || $comment->occurredAt->greaterThan($latest)) {
                    $latest = $comment->occurredAt;
                }
            }
            Setting::set($cursorKey, ($latest ?? now())->toIso8601String());

            // Proses schedule yang tidak mengambil komentar baru tidak perlu membanjiri tabel riwayat.
            if ($triggerSource === 'schedule' && (int) $stats['fetched'] === 0 && (int) $stats['created'] === 0) {
                $run->delete();
                CommentImportRun::invalidateSummaryCache();

                return $run;
            }

            $classifications = $stats['classifications'] ?? [];

            $run->update([
                'status' => 'success',
                'finished_at' => now(),
                'fetched' => $stats['fetched'],
                'created' => $stats['created'],
                'skipped' => $stats['skipped'],
                'skipped_reasons' => $stats['skipped_reasons'],
                'pengaduan_count' => (int) ($classifications['pengaduan'] ?? 0),
                'aspirasi_count' => (int) ($classifications['aspirasi'] ?? 0),
                'permintaan_informasi_count' => (int) ($classifications['permintaan_informasi'] ?? 0),
                'thread_reply_count' => $threadReplies,
            ]);
            CommentImportRun::invalidateSummaryCache();
        } catch (\Throwable $e) {
            Log::error('Impor komentar sosial gagal.', [
                'platform' => $platform,
                'error' => $e->getMessage(),
            ]);

            $run->update([
                'status' => 'failed',
                'finished_at' => now(),
                'error_message' => Str::limit($e->getMessage(), 1000),
            ]);
            CommentImportRun::invalidateSummaryCache();
        } finally {
            $lock->release();
        }

        return $run->fresh();
    }

    /**
     * @param  list<NormalizedSocialComment>  $comments
     * @return array{
     *     fetched: int,
     *     created: int,
     *     skipped: int,
     *     skipped_reasons: array<string, int>,
     *     classifications: array{pengaduan: int, aspirasi: int, permintaan_informasi: int},
     *     thread_replies: int
     * }
     */
    public function importWithStats(
        string $platform,
        Channel $channel,
        array $comments,
        ?Carbon $since = null,
        ?Carbon $until = null,
        bool $isBackfill = false,
        bool $skipExisting = true,
        ?int $importRunId = null,
    ): array {
        $skippedReasons = [];
        $recordSkip = function (CommentSkipReason $reason) use (&$skippedReasons): void {
            $key = $reason->value;
            $skippedReasons[$key] = ($skippedReasons[$key] ?? 0) + 1;
        };

        $classifications = [
            'pengaduan' => 0,
            'aspirasi' => 0,
            'permintaan_informasi' => 0,
        ];
        $threadReplies = 0;

        $createdTickets = NewReportNotificationService::withoutNotifications(function () use ($platform, $channel, $comments, $since, $until, $isBackfill, $skipExisting, $importRunId, $recordSkip, &$classifications, &$threadReplies): array {
            $createdTickets = [];

            // Proses komentar top-level lebih dulu lalu balasan (urut waktu) agar tiket induk
            // sudah terbentuk sebelum balasan (termasuk balasan akun resmi) dilampirkan.
            usort($comments, static function (NormalizedSocialComment $a, NormalizedSocialComment $b): int {
                $aIsReply = filled($a->parentCommentId) ? 1 : 0;
                $bIsReply = filled($b->parentCommentId) ? 1 : 0;
                if ($aIsReply !== $bIsReply) {
                    return $aIsReply <=> $bIsReply;
                }

                return $a->occurredAt->getTimestamp() <=> $b->occurredAt->getTimestamp();
            });

            foreach ($comments as $comment) {
                if (trim($comment->content) === '') {
                    $recordSkip(CommentSkipReason::TooShort);

                    continue;
                }

                if ($since !== null && $comment->occurredAt->lessThan($since)) {
                    $recordSkip(CommentSkipReason::Duplicate);

                    continue;
                }

                if ($until !== null && $comment->occurredAt->greaterThan($until)) {
                    $recordSkip(CommentSkipReason::Duplicate);

                    continue;
                }

                if ($this->isOwnReply($platform, $comment->externalId)) {
                    Log::info('Komentar sosial dilewati (balasan sendiri).', [
                        'platform' => $platform,
                        'external_id' => $comment->externalId,
                    ]);
                    $recordSkip(CommentSkipReason::OwnReply);

                    continue;
                }

                if ($this->isOwnAccount($platform, $comment)) {
                    if (in_array($platform, ['facebook', 'youtube'], true) && filled($comment->parentCommentId)) {
                        $attachedOfficial = $this->attachOfficialDirectReplyToRoot($platform, $channel, $comment);
                        if ($attachedOfficial === true) {
                            $threadReplies++;

                            continue;
                        }
                        if ($attachedOfficial === false) {
                            $recordSkip(CommentSkipReason::Duplicate);

                            continue;
                        }
                    }

                    $recordSkip(CommentSkipReason::OwnAccount);

                    continue;
                }

                // Dedupe cepat via Redis (TTL 90 hari) dengan kunci sumber "platform:external_id".
                $dedupeKey = 'social_import:dedupe:'.md5($platform.':'.$comment->externalId);
                if ($skipExisting && ! Cache::add($dedupeKey, true, now()->addDays(90))) {
                    // Kunci sudah ada di cache: anggap duplikat, tapi tetap cek DB untuk keamanan.
                    if (Ticket::query()
                        ->where('channel_id', $channel->id)
                        ->where('external_id', $comment->externalId)
                        ->exists()) {
                        $recordSkip(CommentSkipReason::Duplicate);

                        continue;
                    }
                }

                if (Ticket::withTrashed()
                    ->where('channel_id', $channel->id)
                    ->where('external_id', $comment->externalId)
                    ->exists()
                    || ($platform === 'instagram' && TicketResponse::query()->where('ig_comment_id', $comment->externalId)->exists())
                    || TicketResponse::query()->where('idempotency_key', $this->inboundIdempotencyKey($platform, $comment->externalId))->exists()) {
                    $recordSkip(CommentSkipReason::Duplicate);

                    continue;
                }

                // Satu tiket per thread Instagram: komentar balasan (memiliki parentCommentId)
                // langsung dilampirkan sebagai balasan_pelapor pada tiket akar, TANPA filter klasifikasi
                // dan TANPA membuat tiket baru.
                if ($platform === 'instagram' && filled($comment->parentCommentId)) {
                    $attached = app(InstagramThreadSyncService::class)->attachReplyToRoot($channel, $comment, $isBackfill);
                    if ($attached === null) {
                        $recordSkip(CommentSkipReason::Duplicate);
                    } else {
                        $threadReplies++;
                    }

                    continue;
                }

                if (in_array($platform, ['facebook', 'youtube'], true) && filled($comment->parentCommentId)) {
                    $attached = $this->attachNonInstagramReplyToRoot($platform, $channel, $comment, $isBackfill);
                    if ($attached === true) {
                        $threadReplies++;

                        continue;
                    }
                    if ($attached === false) {
                        $recordSkip(CommentSkipReason::Duplicate);

                        continue;
                    }
                    // $attached === null berarti tiket induk tidak ditemukan; lanjut ke alur normal.
                }

                // Penanda komentar yang sudah dinilai (bukan laporan), berbasis version aturan.
                $skipKey = 'social_import:skipped:'.md5($platform.':'.$comment->externalId);
                $rules = app(RuleRepository::class)->rules();
                $rulesVersion = (int) ($rules['version'] ?? 1);
                $skipVersion = Cache::get($skipKey);
                if ($skipVersion !== null && (int) $skipVersion >= $rulesVersion) {
                    $recordSkip(CommentSkipReason::Unclassified);

                    continue;
                }

                // Klasifikasi berbasis aturan sebelum menyimpan.
                $classifier = app(CommentClassifier::class);
                $result = $classifier->classify((string) $comment->content, $rules);
                if (($result['jenis'] ?? null) === null) {
                    $alasan = (string) ($result['alasan'] ?? '');
                    Log::info('Komentar sosial dilewati (bukan laporan).', [
                        'platform' => $platform,
                        'external_id' => $comment->externalId,
                        'alasan' => $alasan,
                    ]);
                    Cache::put($skipKey, $rulesVersion, now()->addDays(90));
                    $recordSkip($this->mapClassifierSkipReason($alasan, $comment->content, $rules));

                    continue;
                }

                try {
                    $ticket = $this->createTicket($platform, $channel, $comment, (string) $result['jenis'], $isBackfill, $importRunId);
                } catch (QueryException $e) {
                    // Race condition: unique index (channel_id, external_id) menang.
                    if ($this->isUniqueViolation($e)) {
                        $recordSkip(CommentSkipReason::Duplicate);

                        continue;
                    }

                    throw $e;
                }

                $ticketClassification = (string) $ticket->classification;
                if (array_key_exists($ticketClassification, $classifications)) {
                    $classifications[$ticketClassification]++;
                }

                $this->cacheTicket($ticket);
                SafeBroadcast::send('TicketCreated', fn () => TicketCreated::dispatch($ticket), [
                    'ticket_id' => $ticket->id,
                    'ticket_number' => $ticket->ticket_number,
                ]);

                AuditLogger::log(
                    eventType: 'social_import.ticket_created',
                    category: 'ticket',
                    actor: null,
                    ticket: $ticket,
                    meta: [
                        'platform' => $platform,
                        'external_id' => $comment->externalId,
                        'channel' => $channel->slug,
                    ],
                );

                $createdTickets[] = $ticket;
            }

            return $createdTickets;
        });

        $createdCount = count($createdTickets);
        $pushSent = 0;
        if ($createdCount > 0 && ! $isBackfill) {
            $pushSent = $this->notifier->notifyBatch($this->platformLabel($platform), $createdTickets);
        }

        Log::info('Ringkasan impor komentar sosial.', [
            'platform' => $platform,
            'channel' => $channel->slug,
            'fetched' => count($comments),
            'created' => $createdCount,
            'push_sent' => $pushSent,
        ]);

        return [
            'fetched' => count($comments),
            'created' => $createdCount,
            'skipped' => array_sum($skippedReasons),
            'skipped_reasons' => $skippedReasons,
            'classifications' => $classifications,
            'thread_replies' => $threadReplies,
        ];
    }

    private function createTicket(string $platform, Channel $channel, NormalizedSocialComment $comment, ?string $classification = null, bool $isBackfill = false, ?int $importRunId = null): Ticket
    {
        $period = $isBackfill ? $comment->occurredAt->format('Y-m') : now()->format('Y-m');
        $classification = $classification ?: (string) config('services.social_import.default_classification', 'pengaduan');
        $generated = Ticket::generateTicketNumber(
            $classification,
            $period
        );

        $platformLabel = $this->platformLabel($platform);

        $igRootId = $platform === 'instagram'
            ? (blank($comment->parentCommentId) ? $comment->externalId : $comment->parentCommentId)
            : null;
        $igThreadId = null;
        if ($platform === 'instagram' && $igRootId !== null) {
            $igThread = InstagramThread::query()->firstOrCreate(
                ['top_level_comment_id' => $igRootId],
                [
                    'media_id' => $comment->externalParentId,
                    'own_username' => ltrim((string) config('services.meta.ig_username', ''), '@') ?: null,
                ]
            );
            $igThreadId = $igThread->id;
        }

        $ticket = $this->assignmentService->createTicket([
            'ticket_number' => $generated['ticket_number'],
            'period' => $period,
            'sequence' => $generated['sequence'],
            'classification' => $classification,
            'title' => Str::limit(trim($comment->content), 100),
            'service_type' => null,
            'satuan_tugas' => null,
            'channel_id' => $channel->id,
            'reporter_name' => $comment->authorName ?: $comment->externalAuthorHandle,
            'reporter_email' => null,
            'reporter_wa' => null,
            'content' => $comment->content,
            'access_code' => Str::random(32),
            'status' => 'baru',
            'is_read' => false,
            'source_app' => 'social_'.$platform,
            'is_backfill' => $isBackfill,
            'import_run_id' => $importRunId,
            'created_by' => null,
            'external_id' => $comment->externalId,
            'external_parent_id' => $comment->externalParentId,
            'media_id' => $comment->externalParentId,
            'external_permalink' => $comment->externalPermalink,
            'external_occurred_at' => WibDate::parse($comment->occurredAt),
            'external_author_handle' => $comment->externalAuthorHandle,
            'ig_comment_id' => $platform === 'instagram' ? $comment->externalId : null,
            'ig_parent_id' => $platform === 'instagram' ? $comment->parentCommentId : null,
            'ig_root_comment_id' => $igRootId,
            'instagram_thread_id' => $igThreadId,
            'ig_username' => $platform === 'instagram' ? $comment->externalAuthorHandle : null,
        ], $isBackfill ? "Impor historis ({$platformLabel})" : "Ditugaskan otomatis (Round Robin, Import {$platformLabel})");

        if ($isBackfill) {
            // Gunakan tanggal komentar asli sebagai tanggal laporan tanpa menyentuh last_staff_response_at
            // agar auto-close tidak menutup massal laporan historis berstatus 'baru'.
            $occurredWib = WibDate::parse($comment->occurredAt);
            $ticket->forceFill([
                'created_at' => $occurredWib,
                'updated_at' => $occurredWib,
            ])->saveQuietly();
        }

        return $ticket;
    }

    private function ensureInstagramRootTicket(Channel $channel, string $rootId, ?string $mediaId): void
    {
        $rootId = trim($rootId);
        if ($rootId === '') {
            return;
        }

        $exists = Ticket::query()
            ->where('channel_id', $channel->id)
            ->where('ig_comment_id', $rootId)
            ->exists();
        if ($exists) {
            return;
        }

        $fetcher = $this->resolveFetcher('instagram');
        $data = $fetcher->fetchComment($rootId);
        if (! is_array($data)) {
            return;
        }

        $content = trim((string) ($data['text'] ?? ''));
        if ($content === '') {
            return;
        }

        $rules = app(RuleRepository::class)->rules();
        $classifier = app(CommentClassifier::class);
        $result = $classifier->classify($content, $rules);
        $classification = $result['jenis'] ?? null;
        if ($classification === null) {
            // Tetap simpan root sebagai laporan agar balasan punya induk,
            // memakai klasifikasi bawaan bila konten root tidak lolos aturan.
            $classification = (string) config('services.social_import.default_classification', 'permintaan_informasi');
        }

        $username = isset($data['username']) ? ltrim(trim((string) $data['username']), '@') : null;

        try {
            $rootComment = new NormalizedSocialComment(
                platform: 'instagram',
                externalId: $rootId,
                externalParentId: $mediaId,
                externalPermalink: null,
                externalAuthorHandle: $username,
                authorName: $username,
                content: $content,
                occurredAt: now(),
                parentCommentId: null,
            );

            $this->createTicket('instagram', $channel, $rootComment, (string) $classification);
        } catch (QueryException $e) {
            if (! $this->isUniqueViolation($e)) {
                throw $e;
            }
        }
    }

    private function platformLabel(string $platform): string
    {
        return match ($platform) {
            'youtube' => 'YouTube',
            'facebook' => 'Facebook',
            'instagram' => 'Instagram',
            default => ucfirst($platform),
        };
    }

    private function cacheTicket(Ticket $ticket): void
    {
        Cache::put("ticket:{$ticket->ticket_number}", [
            'id' => $ticket->id,
            'ticket_number' => $ticket->ticket_number,
            'classification' => $ticket->classification,
            'service_type' => $ticket->service_type,
            'satuan_tugas' => $ticket->satuan_tugas,
            'reporter_name' => $ticket->reporter_name,
            'status' => $ticket->status,
            'created_at' => $ticket->created_at->toIso8601String(),
        ], now()->addHours(24));
    }

    private function isOwnAccount(string $platform, NormalizedSocialComment $comment): bool
    {
        $handle = trim((string) ($comment->externalAuthorHandle ?? ''));
        if ($handle === '') {
            return false;
        }

        return match ($platform) {
            'youtube' => $handle === (string) config('services.youtube.channel_id'),
            'facebook' => $handle === (string) config('services.meta.page_id'),
            'instagram' => $this->matchesInstagramOwnAccount($handle),
            default => false,
        };
    }

    private function matchesInstagramOwnAccount(string $handle): bool
    {
        $normalizedHandle = ltrim(mb_strtolower($handle), '@');
        $igUsername = ltrim(mb_strtolower(trim((string) config('services.meta.ig_username', ''))), '@');
        $igUserId = trim((string) config('services.meta.ig_user_id', ''));

        if ($igUsername !== '' && $normalizedHandle === $igUsername) {
            return true;
        }

        return $igUserId !== '' && $handle === $igUserId;
    }

    private function isOwnReply(string $platform, string $externalId): bool
    {
        return SocialReplyDelivery::query()
            ->where('platform', $platform)
            ->where('platform_reply_id', $externalId)
            ->exists();
    }

    private function isUniqueViolation(QueryException $e): bool
    {
        $message = $e->getMessage();

        return str_contains($message, 'UNIQUE constraint failed')
            || str_contains($message, 'Duplicate entry')
            || str_contains($message, 'duplicate key value');
    }

    private function resolveChannel(string $platform): ?Channel
    {
        return CommentImportRun::resolveChannelFor($platform);
    }

    private function resolveFetcher(string $platform): SocialCommentFetcher
    {
        return match ($platform) {
            'youtube' => app(YoutubeCommentFetcher::class),
            'facebook' => app(FacebookCommentFetcher::class),
            'instagram' => app(InstagramCommentFetcher::class),
            default => throw new \InvalidArgumentException("Platform tidak dikenal: {$platform}"),
        };
    }

    private function parseCursor(?string $value): ?Carbon
    {
        if (blank($value)) {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $rules
     */
    private function mapClassifierSkipReason(string $alasan, string $content, array $rules): CommentSkipReason
    {
        $trimmed = trim($content);
        $minLength = (int) ($rules['min_length'] ?? 10);
        $minWords = (int) ($rules['min_words'] ?? 3);
        $wordCount = count(preg_split('/\s+/u', $trimmed, -1, PREG_SPLIT_NO_EMPTY) ?: []);

        if ($alasan === 'hanya sapaan/pujian' || $alasan === 'hanya emoji/angka/link') {
            return CommentSkipReason::IgnoredOnly;
        }

        if (mb_strlen($trimmed) < $minLength) {
            return CommentSkipReason::TooShort;
        }

        if ($wordCount < $minWords) {
            return CommentSkipReason::TooFewWords;
        }

        return CommentSkipReason::Unclassified;
    }

    private function inboundIdempotencyKey(string $platform, string $externalId): string
    {
        $raw = "social_inbound:{$platform}:{$externalId}";

        return strlen($raw) <= 191 ? $raw : 'social_in:'.sha1($raw);
    }

    /**
     * Lampirkan balasan akun resmi yang dibuat langsung di Facebook/YouTube ke tiket akar.
     *
     * @return bool|null true jika terlampir, false jika duplikat, null jika tiket akar tidak ditemukan
     */
    private function attachOfficialDirectReplyToRoot(
        string $platform,
        Channel $channel,
        NormalizedSocialComment $comment,
    ): ?bool {
        $parentId = trim((string) $comment->parentCommentId);
        if ($parentId === '') {
            return null;
        }

        $rootTicket = Ticket::query()
            ->where('channel_id', $channel->id)
            ->where('external_id', $parentId)
            ->first();

        if ($rootTicket === null) {
            return null;
        }

        $idempotencyKey = $this->inboundIdempotencyKey($platform, $comment->externalId);
        if (TicketResponse::query()->where('idempotency_key', $idempotencyKey)->exists()) {
            return false;
        }

        $hasOfficialReply = $rootTicket->responses()
            ->where('is_internal', false)
            ->where('is_system', false)
            ->where(function ($q) use ($platform): void {
                $q->whereNotNull('user_id')
                    ->orWhere('is_echo', true)
                    ->orWhere('source', "{$platform}_direct");
            })
            ->exists();

        try {
            $response = TicketResponse::create([
                'ticket_id' => $rootTicket->id,
                'user_id' => null,
                'type' => $hasOfficialReply ? 'respon_substantif' : 'respon_awal',
                'is_internal' => false,
                'is_system' => false,
                'is_echo' => true,
                'message' => $comment->content,
                'ig_username' => $comment->authorName ?: $channel->name,
                'source' => "{$platform}_direct",
                'idempotency_key' => $idempotencyKey,
                'email_status' => EmailStatus::Skipped,
                'sent_at' => $comment->occurredAt,
            ]);

            $response->forceFill([
                'created_at' => $comment->occurredAt,
                'updated_at' => $comment->occurredAt,
            ])->saveQuietly();
        } catch (QueryException $e) {
            if ($this->isUniqueViolation($e)) {
                return false;
            }

            throw $e;
        }

        if ($rootTicket->status === 'baru') {
            $rootTicket->update([
                'status' => 'respon_awal',
                'last_staff_response_at' => $comment->occurredAt,
            ]);
        } elseif ($rootTicket->last_staff_response_at === null || $rootTicket->last_staff_response_at->lt($comment->occurredAt)) {
            $rootTicket->update([
                'last_staff_response_at' => $comment->occurredAt,
            ]);
        }

        app(TicketCacheInvalidator::class)->invalidateTicket($rootTicket);

        return true;
    }

    /**
     * Lampirkan balasan komentar Facebook/YouTube ke tiket akar jika ditemukan.
     *
     * @return bool|null true jika terlampir, false jika duplikat, null jika tiket akar tidak ditemukan
     */
    private function attachNonInstagramReplyToRoot(
        string $platform,
        Channel $channel,
        NormalizedSocialComment $comment,
        bool $isBackfill,
    ): ?bool {
        $parentId = trim((string) $comment->parentCommentId);
        if ($parentId === '') {
            return null;
        }

        $rootTicket = Ticket::query()
            ->where('channel_id', $channel->id)
            ->where('external_id', $parentId)
            ->first();

        if ($rootTicket === null) {
            return null;
        }

        $idempotencyKey = $this->inboundIdempotencyKey($platform, $comment->externalId);

        try {
            $response = TicketResponse::create([
                'ticket_id' => $rootTicket->id,
                'user_id' => null,
                'type' => 'balasan_pelapor',
                'is_internal' => false,
                'is_system' => false,
                'message' => $comment->content,
                'ig_username' => $comment->authorName ?: $comment->externalAuthorHandle,
                'source' => $platform,
                'idempotency_key' => $idempotencyKey,
                'email_status' => EmailStatus::Skipped,
                'sent_at' => $comment->occurredAt,
            ]);

            $response->forceFill([
                'created_at' => $comment->occurredAt,
                'updated_at' => $comment->occurredAt,
            ])->saveQuietly();
        } catch (QueryException $e) {
            if ($this->isUniqueViolation($e)) {
                return false;
            }

            throw $e;
        }

        if (! $isBackfill) {
            $rootAuthor = mb_strtolower(trim((string) ($rootTicket->external_author_handle ?: $rootTicket->reporter_name)));
            $senderAuthor = mb_strtolower(trim((string) ($comment->externalAuthorHandle ?: $comment->authorName)));
            $isOtherParty = $senderAuthor !== '' && $rootAuthor !== '' && $senderAuthor !== $rootAuthor;

            $freshRoot = $rootTicket->fresh();
            if ($freshRoot !== null && $freshRoot->status === 'selesai') {
                app(TicketLifecycleService::class)->reopenFromInboundMessage(
                    $freshRoot,
                    $response,
                    $comment->occurredAt,
                    $comment->authorName ?: $comment->externalAuthorHandle,
                    $comment->externalId,
                    $isOtherParty,
                );
            } else {
                $rootTicket->update(['is_read' => false]);
                $rootTicket->touch();
                $fresh = $rootTicket->fresh() ?? $rootTicket;
                app(TicketCacheInvalidator::class)->invalidateTicket($fresh);

                $context = [
                    'ticket_id' => $fresh->id,
                    'ticket_number' => $fresh->ticket_number,
                    'response_id' => $response->id,
                ];
                $senderLabel = $comment->authorName ?: ($comment->externalAuthorHandle ?: 'Pelapor');
                SafeBroadcast::send('TicketUpdated', fn () => TicketUpdated::dispatch($fresh, $response), $context);
                SafeBroadcast::send('InboxUpdated', fn () => InboxUpdated::dispatch($fresh, $senderLabel), $context);
            }
        }

        return true;
    }
}
