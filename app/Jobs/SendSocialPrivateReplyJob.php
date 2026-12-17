<?php

namespace App\Jobs;

use App\Enums\SocialReplyStatus;
use App\Events\TicketResponseSocialStatusUpdated;
use App\Models\SocialReplyDelivery;
use App\Models\Ticket;
use App\Rules\MeaningfulPublicReplyText;
use App\Services\AuditLogger;
use App\Services\Social\QueueHealthService;
use App\Services\Social\Reply\MetaPrivateReplyService;
use App\Services\Social\ReplyChannelResolver;
use App\Services\Social\SocialMessageSplitter;
use App\Support\SafeBroadcast;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class SendSocialPrivateReplyJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public const WINDOW_DAYS = 7;

    public int $uniqueFor = 120;

    public int $timeout;

    public bool $failOnTimeout = true;

    public function __construct(
        public int $deliveryId,
    ) {
        $this->timeout = max(10, (int) config('services.social_import.reply.job_timeout', 45));
    }

    public function uniqueId(): string
    {
        return 'social-dm:'.$this->deliveryId;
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

    public function handle(MetaPrivateReplyService $privateReplyService, ?QueueHealthService $health = null): void
    {
        ($health ?? app(QueueHealthService::class))->touchHeartbeat();

        $lock = Cache::lock("social-dm:lock:{$this->deliveryId}", 30);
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

            if ($delivery->dm_status === SocialReplyStatus::Sent || filled($delivery->dm_message_id)) {
                return;
            }

            $response = $delivery->ticketResponse;
            $ticket = $response->ticket;

            if ($response->is_internal) {
                $delivery->update([
                    'dm_status' => SocialReplyStatus::Skipped,
                    'dm_error_message' => 'Tanggapan internal tidak dikirim lewat DM.',
                ]);

                return;
            }

            if (MeaningfulPublicReplyText::isInvalid((string) $response->message)) {
                $this->failPermanently($delivery, $ticket, 'invalid_reply_text', MeaningfulPublicReplyText::ERROR_MESSAGE);

                return;
            }

            if (! in_array($delivery->platform, ['facebook', 'instagram'], true)) {
                $this->failPermanently($delivery, $ticket, 'unsupported_platform', 'Platform ini tidak mendukung pengiriman DM.');

                return;
            }

            $bubble = $delivery->replyToTicket ?? $ticket;
            $replyToResponse = $response->replyTo;

            $resolvedChannels = app(ReplyChannelResolver::class)->resolve($ticket, $bubble, $replyToResponse);
            $dmPlan = $resolvedChannels['dm'];

            $via = $dmPlan['via'] ?? ($ticket->channel_type === 'dm' ? 'send_api' : 'private_reply');
            $within24h = (bool) ($dmPlan['within_24h'] ?? false);
            $fallbackIgsid = $delivery->platform === 'facebook'
                ? trim((string) ($dmPlan['target_igsid'] ?? $ticket->psid ?? ''))
                : trim((string) ($dmPlan['target_igsid'] ?? $ticket->sender_igsid ?? ''));
            $targetExternalId = $via === 'send_api'
                ? ($fallbackIgsid !== '' ? $fallbackIgsid : trim((string) $delivery->target_external_id))
                : trim((string) ($dmPlan['target_external_id'] ?? $delivery->target_external_id));

            if ($targetExternalId === '') {
                $this->failPermanently(
                    $delivery,
                    $ticket,
                    'missing_external_id',
                    $via === 'send_api'
                        ? ($delivery->platform === 'facebook' ? 'PSID pengirim tidak ditemukan untuk mengirim DM Facebook.' : 'IGSID pengirim tidak ditemukan untuk mengirim DM.')
                        : 'ID komentar asal tidak ditemukan untuk mengirim DM.',
                );

                return;
            }

            // Lock per target untuk mencegah pengiriman bersamaan yang sama.
            $targetLock = Cache::lock("social-dm:target:{$delivery->platform}:{$via}:{$targetExternalId}", 30);
            if (! $targetLock->get()) {
                if ($this->job !== null) {
                    $this->release(10);
                }

                return;
            }

            try {
                $claimed = SocialReplyDelivery::query()
                    ->whereKey($delivery->id)
                    ->where('dm_status', SocialReplyStatus::Pending->value)
                    ->whereNull('dm_message_id')
                    ->update([
                        'dm_status' => SocialReplyStatus::Sending->value,
                        'dm_attempts' => DB::raw('dm_attempts + 1'),
                    ]);

                if ($claimed === 0) {
                    return;
                }

                $delivery->refresh();
                $delivery->update(['target_external_id' => $targetExternalId]);

                // Pastikan teks yang dikirim adalah isi balasan admin, bukan label UI.
                $dmText = trim((string) $response->message);
                $dmChunks = SocialMessageSplitter::splitByBytes($dmText, 1000);
                $result = null;

                foreach ($dmChunks as $index => $chunk) {
                    $useSendApiForChunk = $via === 'send_api' || ($index > 0 && $fallbackIgsid !== '');
                    $recipientForChunk = $useSendApiForChunk && $fallbackIgsid !== '' ? $fallbackIgsid : $targetExternalId;

                    $result = $useSendApiForChunk
                        ? $privateReplyService->sendDirectMessage($recipientForChunk, $chunk, $within24h, $delivery->platform)
                        : $privateReplyService->sendPrivateReply($delivery->platform, $targetExternalId, $chunk);

                    // Fallback otomatis: jika private reply ditolak permanen dan IGSID/PSID tersedia, coba Send API.
                    if (
                        ! $useSendApiForChunk
                        && ! ($result->success && filled($result->messageId))
                        && ! $result->retryable
                        && in_array($delivery->platform, ['instagram', 'facebook'], true)
                        && $fallbackIgsid !== ''
                    ) {
                        $fallbackResult = $privateReplyService->sendDirectMessage($fallbackIgsid, $chunk, $within24h, $delivery->platform);
                        if ($fallbackResult->success && filled($fallbackResult->messageId)) {
                            $result = $fallbackResult;
                        }
                    }

                    if (! ($result->success && filled($result->messageId))) {
                        break;
                    }
                }

                if ($result->success && filled($result->messageId)) {
                    $delivery->update([
                        'dm_status' => SocialReplyStatus::Sent,
                        'dm_message_id' => $result->messageId,
                        'dm_recipient_id' => $result->recipientId,
                        'dm_error_code' => null,
                        'dm_error_subcode' => null,
                        'dm_error_message' => null,
                        'dm_sent_at' => now(),
                    ]);

                    if (blank($response->external_message_id)) {
                        $response->forceFill(['external_message_id' => $result->messageId])->saveQuietly();
                    }

                    if ($delivery->platform === 'instagram' && filled($result->recipientId)) {
                        if (blank($ticket->sender_igsid)) {
                            $ticket->forceFill(['sender_igsid' => $result->recipientId])->saveQuietly();
                        }
                        if ($bubble->id !== $ticket->id && blank($bubble->sender_igsid)) {
                            $bubble->forceFill(['sender_igsid' => $result->recipientId])->saveQuietly();
                        }
                    }

                    AuditLogger::log(
                        eventType: 'social_dm.sent',
                        category: 'ticket',
                        actor: $response->user,
                        ticket: $ticket,
                        meta: [
                            'platform' => $delivery->platform,
                            'response_id' => $response->id,
                            'dm_message_id' => $result->messageId,
                            'target_external_id' => $targetExternalId,
                        ],
                    );

                    $this->broadcast($delivery->fresh(), $ticket);

                    return;
                }

                $safeMessage = Str::limit((string) ($result->errorMessage ?? 'Gagal mengirim DM.'), 1000);
                $delivery->update([
                    'dm_error_code' => $result->errorCode,
                    'dm_error_subcode' => $result->errorSubcode,
                    'dm_error_message' => $safeMessage,
                ]);

                if ($result->retryable && $this->attempts() < $this->tries()) {
                    $backoff = $this->backoff();
                    $delay = $backoff[min(max(0, $this->attempts() - 1), count($backoff) - 1)] ?? 60;
                    $delivery->update(['dm_status' => SocialReplyStatus::Pending]);

                    if ($this->job !== null) {
                        $this->release($delay);

                        return;
                    }
                }

                $delivery->update(['dm_status' => SocialReplyStatus::Failed]);

                AuditLogger::log(
                    eventType: 'social_dm.failed',
                    category: 'ticket',
                    actor: $response->user,
                    ticket: $ticket,
                    meta: [
                        'platform' => $delivery->platform,
                        'response_id' => $response->id,
                        'dm_error_code' => $result->errorCode,
                        'dm_error_subcode' => $result->errorSubcode,
                        'dm_error_message' => $safeMessage,
                    ],
                );

                $this->broadcast($delivery->fresh(), $ticket);
            } finally {
                $targetLock->release();
            }
        } finally {
            $lock->release();
        }
    }

    public function failed(Throwable $e): void
    {
        $delivery = SocialReplyDelivery::with('ticketResponse.ticket')->find($this->deliveryId);
        if ($delivery === null) {
            return;
        }

        if ($delivery->dm_status === SocialReplyStatus::Sent || filled($delivery->dm_message_id)) {
            return;
        }

        $delivery->update([
            'dm_status' => SocialReplyStatus::Failed,
            'dm_error_code' => $delivery->dm_error_code ?? 'job_failed',
            'dm_error_message' => Str::limit($e->getMessage() ?: 'Pengiriman DM gagal.', 1000),
        ]);

        if ($delivery->ticketResponse?->ticket !== null) {
            $this->broadcast($delivery->fresh(), $delivery->ticketResponse->ticket);
        }
    }

    private function failPermanently(
        SocialReplyDelivery $delivery,
        Ticket $ticket,
        string $code,
        string $message,
        ?int $subcode = null,
    ): void {
        $delivery->update([
            'dm_status' => SocialReplyStatus::Failed,
            'dm_error_code' => $code,
            'dm_error_subcode' => $subcode,
            'dm_error_message' => Str::limit($message, 1000),
        ]);

        $this->broadcast($delivery->fresh(), $ticket);
    }

    private function broadcast(SocialReplyDelivery $delivery, Ticket $ticket): void
    {
        SafeBroadcast::send(
            'TicketResponseSocialStatusUpdated',
            fn () => TicketResponseSocialStatusUpdated::dispatch($delivery, $ticket),
            ['ticket_id' => $ticket->id, 'delivery_id' => $delivery->id],
        );
    }
}
