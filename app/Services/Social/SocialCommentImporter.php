<?php

namespace App\Services\Social;

use App\Enums\CommentSkipReason;
use App\Events\TicketCreated;
use App\Models\Channel;
use App\Models\CommentImportRun;
use App\Models\Setting;
use App\Models\SocialReplyDelivery;
use App\Models\Ticket;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\NewReportNotificationService;
use App\Services\TicketAssignmentService;
use App\Support\SafeBroadcast;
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
    public function runPlatform(string $platform, ?User $triggeredBy = null): CommentImportRun
    {
        $lock = Cache::lock(self::lockKey($platform), CommentImportRun::LOCK_TIMEOUT_SECONDS);
        if (! $lock->get()) {
            throw new \RuntimeException("Impor {$this->platformLabel($platform)} sedang berjalan.");
        }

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
                'triggered_by' => $triggeredBy !== null ? 'user:'.$triggeredBy->id : 'cli',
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
            $stats = $this->importWithStats($platform, $channel, $comments, $since);

            $latest = $since;
            foreach ($comments as $comment) {
                if ($latest === null || $comment->occurredAt->greaterThan($latest)) {
                    $latest = $comment->occurredAt;
                }
            }
            Setting::set($cursorKey, ($latest ?? now())->toIso8601String());

            $run->update([
                'status' => 'success',
                'finished_at' => now(),
                'fetched' => $stats['fetched'],
                'created' => $stats['created'],
                'skipped' => $stats['skipped'],
                'skipped_reasons' => $stats['skipped_reasons'],
            ]);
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
        } finally {
            $lock->release();
        }

        return $run->fresh();
    }

    /**
     * @param  list<NormalizedSocialComment>  $comments
     * @return array{fetched: int, created: int, skipped: int, skipped_reasons: array<string, int>}
     */
    public function importWithStats(string $platform, Channel $channel, array $comments, ?Carbon $since = null): array
    {
        $skippedReasons = [];
        $recordSkip = function (CommentSkipReason $reason) use (&$skippedReasons): void {
            $key = $reason->value;
            $skippedReasons[$key] = ($skippedReasons[$key] ?? 0) + 1;
        };

        $createdTickets = NewReportNotificationService::withoutNotifications(function () use ($platform, $channel, $comments, $since, $recordSkip): array {
            $createdTickets = [];

            foreach ($comments as $comment) {
                if (trim($comment->content) === '') {
                    $recordSkip(CommentSkipReason::TooShort);

                    continue;
                }

                if ($since !== null && $comment->occurredAt->lessThanOrEqualTo($since)) {
                    $recordSkip(CommentSkipReason::Duplicate);

                    continue;
                }

                if ($this->isOwnAccount($platform, $comment)) {
                    $recordSkip(CommentSkipReason::OwnAccount);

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

                // Dedupe cepat via Redis (TTL 90 hari) dengan kunci sumber "platform:external_id".
                $dedupeKey = 'social_import:dedupe:'.md5($platform.':'.$comment->externalId);
                if (! Cache::add($dedupeKey, true, now()->addDays(90))) {
                    // Kunci sudah ada di cache: anggap duplikat, tapi tetap cek DB untuk keamanan.
                    if (Ticket::query()
                        ->where('channel_id', $channel->id)
                        ->where('external_id', $comment->externalId)
                        ->exists()) {
                        $recordSkip(CommentSkipReason::Duplicate);

                        continue;
                    }
                }

                if (Ticket::query()
                    ->where('channel_id', $channel->id)
                    ->where('external_id', $comment->externalId)
                    ->exists()) {
                    $recordSkip(CommentSkipReason::Duplicate);

                    continue;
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
                    $ticket = $this->createTicket($platform, $channel, $comment, (string) $result['jenis']);
                } catch (QueryException $e) {
                    // Race condition: unique index (channel_id, external_id) menang.
                    if ($this->isUniqueViolation($e)) {
                        $recordSkip(CommentSkipReason::Duplicate);

                        continue;
                    }

                    throw $e;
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
        $pushSent = $createdCount > 0
            ? $this->notifier->notifyBatch($this->platformLabel($platform), $createdTickets)
            : 0;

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
        ];
    }

    private function createTicket(string $platform, Channel $channel, NormalizedSocialComment $comment, ?string $classification = null): Ticket
    {
        $period = now()->format('Y-m');
        $classification = $classification ?: (string) config('services.social_import.default_classification', 'pengaduan');
        $generated = Ticket::generateTicketNumber(
            $classification,
            $period
        );

        $platformLabel = $this->platformLabel($platform);

        return $this->assignmentService->createTicket([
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
            'created_by' => null,
            'external_id' => $comment->externalId,
            'external_parent_id' => $comment->externalParentId,
            'external_permalink' => $comment->externalPermalink,
            'external_occurred_at' => $comment->occurredAt,
            'external_author_handle' => $comment->externalAuthorHandle,
        ], "Ditugaskan otomatis (Round Robin, Import {$platformLabel})");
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
        $slug = match ($platform) {
            'youtube' => 'sosial-media-youtube',
            'facebook' => 'sosial-media-facebook',
            'instagram' => 'sosial-media-instagram',
            default => null,
        };

        if ($slug === null) {
            return null;
        }

        return Channel::where('slug', $slug)->first();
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
}
