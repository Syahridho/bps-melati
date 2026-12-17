<?php

namespace App\Jobs;

use App\Enums\SocialReplyStatus;
use App\Events\TicketResponseSocialStatusUpdated;
use App\Models\SocialReplyDelivery;
use App\Models\Ticket;
use App\Rules\MeaningfulPublicReplyText;
use App\Services\AuditLogger;
use App\Services\Social\ComposeReplyText;
use App\Services\Social\InstagramReplyTargetResolver;
use App\Services\Social\MetaTokenService;
use App\Services\Social\QueueHealthService;
use App\Services\Social\Reply\ReplyResult;
use App\Services\Social\Reply\SocialCommentReplierResolver;
use App\Services\Social\ReplyTextGuard;
use App\Services\Social\SocialMessageSplitter;
use App\Support\SafeBroadcast;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class SendSocialReplyJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $uniqueFor = 120;

    /** Batas waktu job; harus lebih kecil dari batas worker (default 60 detik). */
    public int $timeout;

    /** Pastikan failed() dipanggil saat job dihentikan karena timeout. */
    public bool $failOnTimeout = true;

    public function __construct(
        public int $deliveryId,
    ) {
        $this->timeout = max(10, (int) config('services.social_import.reply.job_timeout', 45));
    }

    public function uniqueId(): string
    {
        return 'social-reply:'.$this->deliveryId;
    }

    public function tries(): int
    {
        return max(1, (int) config('services.social_import.reply.tries', 4));
    }

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        $configured = config('services.social_import.reply.backoff', [10, 60, 300]);

        return array_values(array_map(fn ($v): int => (int) $v, (array) $configured));
    }

    public function handle(SocialCommentReplierResolver $resolver, ?QueueHealthService $health = null): void
    {
        // Bukti nyata bahwa worker hidup, bukan hanya scheduler.
        ($health ?? app(QueueHealthService::class))->touchHeartbeat();

        $lock = Cache::lock("social-reply:lock:{$this->deliveryId}", 30);

        if (! $lock->get()) {
            if ($this->job !== null) {
                $this->release(10);
            }

            return;
        }

        try {
            $delivery = SocialReplyDelivery::with(['ticketResponse.ticket', 'ticketResponse.user', 'ticketResponse.replyTo', 'replyToTicket'])
                ->find($this->deliveryId);

            if ($delivery === null || $delivery->ticketResponse === null || $delivery->ticketResponse->ticket === null) {
                return;
            }

            // Idempoten: jangan pernah mengirim ulang balasan yang sudah terkirim.
            if ($delivery->status === SocialReplyStatus::Sent || $delivery->effectiveReplyId() !== null) {
                return;
            }

            $response = $delivery->ticketResponse;
            if (MeaningfulPublicReplyText::isInvalid((string) $response->message)) {
                $delivery->update([
                    'status' => SocialReplyStatus::Failed,
                    'last_error_code' => 'invalid_reply_text',
                    'last_error_message' => MeaningfulPublicReplyText::ERROR_MESSAGE,
                    'error_code' => 'invalid_reply_text',
                    'error_message' => MeaningfulPublicReplyText::ERROR_MESSAGE,
                ]);
                $this->broadcast($delivery->fresh(), $response->ticket);

                return;
            }

            $response = $delivery->ticketResponse;
            $ticket = $response->ticket;

            if ($response->is_internal) {
                $delivery->update([
                    'status' => SocialReplyStatus::Skipped,
                    'last_error_message' => 'Tanggapan internal tidak dikirim ke media sosial.',
                ]);

                return;
            }

            if (! config('services.social_import.reply.enabled', true)) {
                $delivery->update([
                    'status' => SocialReplyStatus::Skipped,
                    'last_error_message' => 'Pengiriman balasan media sosial sedang dinonaktifkan.',
                ]);
                $this->broadcast($delivery, $ticket);

                return;
            }

            // Klaim atomik: hanya satu worker yang boleh mengubah menunggu -> mengirim.
            $claimed = SocialReplyDelivery::query()
                ->whereKey($delivery->id)
                ->where('status', SocialReplyStatus::Pending->value)
                ->whereNull('platform_reply_id')
                ->update([
                    'status' => SocialReplyStatus::Sending->value,
                    'queued_at' => DB::raw('COALESCE(queued_at, created_at)'),
                    'last_attempt_at' => now(),
                    'attempts' => DB::raw('attempts + 1'),
                ]);

            if ($claimed === 0) {
                return;
            }

            $delivery->refresh();
            $bubble = $delivery->replyToTicket ?? $ticket;
            $target = app(InstagramReplyTargetResolver::class)->resolve($bubble);

            if ($delivery->platform === 'instagram' && blank($target['target_id'])) {
                $this->failPermanently($delivery, $ticket, 'missing_target', 'ID komentar Instagram tidak ditemukan pada bubble ini.');

                return;
            }

            $extraTags = is_array($delivery->extra_tags) ? $delivery->extra_tags : [];
            $tagMode = null;
            $tagErrorCode = null;
            $tagErrorMessage = null;

            if ($delivery->platform === 'facebook') {
                [$result, $tagMode, $tagErrorCode, $tagErrorMessage, $guardError] = $this->sendFacebookReplyWithTagStrategy(
                    $resolver,
                    $delivery,
                    $ticket,
                    (string) $response->message,
                    (string) ($target['target_id'] ?? $delivery->target_external_id),
                );

                if ($guardError !== null) {
                    $this->failPermanently($delivery, $ticket, 'invalid_text', $guardError);

                    return;
                }
            } else {
                $replyToResponse = $response->replyTo;
                $replyToRespUsername = ($replyToResponse !== null && $replyToResponse->user_id === null)
                    ? ltrim(trim((string) $replyToResponse->ig_username), '@')
                    : '';
                $resolvedTag = $delivery->tag_username
                    ?: ($replyToRespUsername !== '' ? $replyToRespUsername : $target['tag_username']);

                $composed = app(ComposeReplyText::class)->compose(
                    (string) $response->message,
                    $resolvedTag,
                    $extraTags,
                );

                $guardError = app(ReplyTextGuard::class)->error(
                    (string) $response->message,
                    $delivery->platform,
                    true,
                    $resolvedTag,
                    $extraTags,
                );

                if ($guardError !== null) {
                    $this->failPermanently($delivery, $ticket, 'invalid_text', $guardError);

                    return;
                }

                $delivery->update([
                    'target_external_id' => (string) ($target['target_id'] ?? $delivery->target_external_id),
                    'tag_username' => $resolvedTag,
                ]);

                $targetCommentId = (string) ($target['target_id'] ?? $delivery->target_external_id);
                $maxCommentChars = (int) config('social_reply.instagram.max_length', 2200);
                $chunks = $delivery->platform === 'instagram'
                    ? SocialMessageSplitter::splitByChars($composed, $maxCommentChars)
                    : [$composed];

                $replier = $resolver->resolve($delivery->platform);
                $result = null;
                foreach ($chunks as $chunk) {
                    $result = $replier->reply($targetCommentId, $chunk);
                    if (! $result->success) {
                        break;
                    }
                }
            }

            if ($result->success) {
                $replyId = (string) $result->platformReplyId;
                $delivery->update([
                    'status' => SocialReplyStatus::Sent,
                    'platform_reply_id' => $replyId,
                    'ig_reply_id' => $delivery->platform === 'instagram' ? $replyId : null,
                    'tag_mode' => $delivery->platform === 'facebook' ? $tagMode : null,
                    'tag_error_code' => $delivery->platform === 'facebook' ? $tagErrorCode : null,
                    'tag_error_message' => $delivery->platform === 'facebook' ? $tagErrorMessage : null,
                    'last_error_code' => null,
                    'last_error_message' => null,
                    'error_code' => null,
                    'error_message' => null,
                    'sent_at' => now(),
                ]);

                if ($delivery->platform === 'instagram' && $replyId !== '') {
                    $response->forceFill([
                        'ig_comment_id' => $response->ig_comment_id ?? $replyId,
                        'instagram_thread_id' => $response->instagram_thread_id ?? $ticket->instagram_thread_id,
                    ])->saveQuietly();
                }

                AuditLogger::log(
                    eventType: 'social_reply.sent',
                    category: 'ticket',
                    actor: $response->user,
                    ticket: $ticket,
                    meta: [
                        'platform' => $delivery->platform,
                        'response_id' => $response->id,
                        'platform_reply_id' => $result->platformReplyId,
                        'target_external_id' => $target['target_id'] ?? $delivery->target_external_id,
                    ],
                );

                $this->broadcast($delivery->fresh(), $ticket);

                return;
            }

            $safeMessage = Str::limit((string) ($result->errorMessage ?? 'Gagal mengirim balasan.'), 1000);
            $errorCode = (string) ($result->errorCode ?? '');

            if ($errorCode === '190') {
                app(MetaTokenService::class)->markInvalid('190', 'Token akses Meta ditolak saat mengirim balasan Instagram.');
            }

            $delivery->update([
                'last_error_code' => $result->errorCode,
                'last_error_message' => $safeMessage,
                'error_code' => $result->errorCode,
                'error_message' => $safeMessage,
            ]);

            if ($result->retryable && $this->attempts() < $this->tries()) {
                $backoff = $this->backoff();
                $delay = $backoff[min(max(0, $this->attempts() - 1), count($backoff) - 1)] ?? 60;

                $delivery->update([
                    'status' => SocialReplyStatus::Pending,
                    'queued_at' => now()->addSeconds($delay),
                ]);

                if ($this->job !== null) {
                    $this->release($delay);

                    return;
                }
            }

            $delivery->update(['status' => SocialReplyStatus::Failed]);

            AuditLogger::log(
                eventType: 'social_reply.failed',
                category: 'ticket',
                actor: $response->user,
                ticket: $ticket,
                meta: [
                    'platform' => $delivery->platform,
                    'response_id' => $response->id,
                    'error_code' => $result->errorCode,
                    'retryable' => $result->retryable,
                ],
                severity: 'warning',
            );

            $this->broadcast($delivery->fresh(), $ticket);
        } finally {
            $lock->release();
        }
    }

    /**
     * Dipanggil worker ketika job melebihi batas waktu / kehabisan percobaan.
     * Alasan disimpan tanpa detail exception agar tidak ada token di database.
     */
    public function failed(?Throwable $exception): void
    {
        $delivery = SocialReplyDelivery::with(['ticketResponse.ticket'])->find($this->deliveryId);

        if ($delivery === null) {
            return;
        }

        if ($delivery->status === SocialReplyStatus::Sent || $delivery->effectiveReplyId() !== null) {
            return;
        }

        $delivery->update([
            'status' => SocialReplyStatus::Failed,
            'last_error_code' => 'worker_timeout',
            'last_error_message' => 'Pengiriman dihentikan sebelum selesai (worker timeout/berhenti). Silakan kirim ulang.',
            'error_code' => 'worker_timeout',
            'error_message' => 'Pengiriman dihentikan sebelum selesai (worker timeout/berhenti). Silakan kirim ulang.',
        ]);

        $ticket = $delivery->ticketResponse?->ticket;

        if ($ticket !== null) {
            AuditLogger::log(
                eventType: 'social_reply.failed',
                category: 'ticket',
                actor: $delivery->ticketResponse?->user,
                ticket: $ticket,
                meta: [
                    'platform' => $delivery->platform,
                    'response_id' => $delivery->ticket_response_id,
                    'error_code' => 'worker_timeout',
                ],
                severity: 'warning',
            );

            $this->broadcast($delivery->fresh(), $ticket);
        }
    }

    private function failPermanently(SocialReplyDelivery $delivery, Ticket $ticket, string $code, string $message): void
    {
        $safeMessage = Str::limit($message, 1000);

        $delivery->update([
            'status' => SocialReplyStatus::Failed,
            'last_error_code' => $code,
            'last_error_message' => $safeMessage,
            'error_code' => $code,
            'error_message' => $safeMessage,
        ]);

        AuditLogger::log(
            eventType: 'social_reply.failed',
            category: 'ticket',
            actor: $delivery->ticketResponse?->user,
            ticket: $ticket,
            meta: [
                'platform' => $delivery->platform,
                'response_id' => $delivery->ticket_response_id,
                'error_code' => $code,
            ],
            severity: 'warning',
        );

        $this->broadcast($delivery->fresh(), $ticket);
    }

    /**
     * Strategi tag bertingkat untuk komentar Facebook:
     * 1. real (@[id]) bila ID pengguna tersedia dan diterima Graph API
     * 2. text_only (@Nama) bila tag asli ditolak atau ID tidak tersedia
     * 3. none (tanpa tag) bila keduanya tidak tersedia / tag tidak diminta
     *
     * @return array{0: ReplyResult, 1: string, 2: string|null, 3: string|null, 4: string|null}
     */
    private function sendFacebookReplyWithTagStrategy(
        SocialCommentReplierResolver $resolver,
        SocialReplyDelivery $delivery,
        Ticket $ticket,
        string $rawMessage,
        string $targetId,
    ): array {
        $guard = app(ReplyTextGuard::class);
        $composer = app(ComposeReplyText::class);
        $replier = $resolver->resolve('facebook');

        $delivery->update([
            'target_external_id' => $targetId,
        ]);

        if (! $delivery->tag_requested) {
            $guardError = $guard->error($rawMessage, 'facebook', true);
            if ($guardError !== null) {
                return [ReplyResult::fail($guardError, 'invalid_text', false), 'none', null, null, $guardError];
            }

            return [$replier->reply($targetId, trim($rawMessage)), 'none', null, null, null];
        }

        $authorId = $composer->sanitizeFacebookUserId($ticket->external_author_handle);
        if ($authorId !== null && $authorId === trim((string) config('services.meta.page_id', ''))) {
            $authorId = null;
        }
        $authorName = $composer->sanitizeFacebookName($ticket->reporter_name);

        if ($authorId !== null) {
            $realTagPrefix = '@['.$authorId.']';
            $guardError = $guard->error($rawMessage, 'facebook', true, $realTagPrefix);
            if ($guardError !== null) {
                return [ReplyResult::fail($guardError, 'invalid_text', false), 'none', 'invalid_text', $guardError, $guardError];
            }

            $realMessage = $composer->composeFacebookRealTag($rawMessage, $authorId, $authorName);
            $realResult = $replier->reply($targetId, $realMessage);
            if ($realResult->success) {
                return [$realResult, 'real', null, null, null];
            }

            $canFallback = ! $realResult->retryable
                && ! in_array((string) $realResult->errorCode, [
                    '190',
                    'missing_token',
                    'missing_page_token',
                    'missing_external_id',
                    'empty_reply_id',
                    '803',
                ], true);

            if (! $canFallback) {
                return [$realResult, 'none', $realResult->errorCode, $realResult->errorMessage, null];
            }

            $fallbackCode = $realResult->errorCode;
            $fallbackReason = Str::limit((string) ($realResult->errorMessage ?: 'Tag akun ditolak oleh Graph API; dikirim sebagai teks biasa.'), 500);

            if ($authorName !== null) {
                $textMessage = $composer->composeFacebookTextTag($rawMessage, $authorName);
                $textGuardError = $guard->error($rawMessage, 'facebook', true, '@'.$authorName);
                if ($textGuardError !== null) {
                    return [ReplyResult::fail($textGuardError, 'invalid_text', false), 'none', $fallbackCode, $textGuardError, $textGuardError];
                }

                return [$replier->reply($targetId, $textMessage), 'text_only', $fallbackCode, $fallbackReason, null];
            }

            return [$replier->reply($targetId, trim($rawMessage)), 'none', $fallbackCode, $fallbackReason, null];
        }

        if ($authorName !== null) {
            $textGuardError = $guard->error($rawMessage, 'facebook', true, '@'.$authorName);
            if ($textGuardError !== null) {
                return [ReplyResult::fail($textGuardError, 'invalid_text', false), 'none', 'invalid_text', $textGuardError, $textGuardError];
            }

            $textMessage = $composer->composeFacebookTextTag($rawMessage, $authorName);

            return [
                $replier->reply($targetId, $textMessage),
                'text_only',
                'missing_author_id',
                'ID pengguna Facebook pelapor tidak tersedia; dikirim sebagai teks biasa.',
                null,
            ];
        }

        $plainGuardError = $guard->error($rawMessage, 'facebook', true);
        if ($plainGuardError !== null) {
            return [ReplyResult::fail($plainGuardError, 'invalid_text', false), 'none', 'invalid_text', $plainGuardError, $plainGuardError];
        }

        return [
            $replier->reply($targetId, trim($rawMessage)),
            'none',
            'missing_author_data',
            'ID dan nama pelapor tidak tersedia; dikirim tanpa tag.',
            null,
        ];
    }

    private function broadcast(SocialReplyDelivery $delivery, Ticket $ticket): void
    {
        SafeBroadcast::send(
            'TicketResponseSocialStatusUpdated',
            fn () => TicketResponseSocialStatusUpdated::dispatch($delivery, $ticket),
            [
                'ticket_id' => $ticket->id,
                'response_id' => $delivery->ticket_response_id,
                'delivery_id' => $delivery->id,
            ],
        );
    }
}
