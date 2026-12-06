<?php

namespace App\Jobs;

use App\Enums\SocialReplyStatus;
use App\Events\TicketResponseSocialStatusUpdated;
use App\Models\SocialReplyDelivery;
use App\Models\Ticket;
use App\Services\AuditLogger;
use App\Services\Social\Reply\SocialCommentReplierResolver;
use App\Support\SafeBroadcast;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class SendSocialReplyJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $uniqueFor = 120;

    public function __construct(
        public int $deliveryId,
    ) {}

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
        $configured = config('services.social_import.reply.backoff', [30, 120, 300]);

        return array_values(array_map(fn ($v): int => (int) $v, (array) $configured));
    }

    public function handle(SocialCommentReplierResolver $resolver): void
    {
        $lock = Cache::lock("social-reply:lock:{$this->deliveryId}", 30);
        if (! $lock->get()) {
            return;
        }

        try {
            $delivery = SocialReplyDelivery::with(['ticketResponse.ticket', 'ticketResponse.user'])
                ->find($this->deliveryId);

            if ($delivery === null || $delivery->ticketResponse === null || $delivery->ticketResponse->ticket === null) {
                return;
            }

            // Idempoten: jangan pernah mengirim ulang balasan yang sudah terkirim.
            if ($delivery->status === SocialReplyStatus::Sent || filled($delivery->platform_reply_id)) {
                return;
            }

            $response = $delivery->ticketResponse;
            $ticket = $response->ticket;

            if (! config('services.social_import.reply.enabled', true)) {
                $delivery->update([
                    'status' => SocialReplyStatus::Skipped,
                    'last_error_message' => 'Pengiriman balasan media sosial sedang dinonaktifkan.',
                ]);
                $this->broadcast($delivery, $ticket);

                return;
            }

            $delivery->increment('attempts');
            $delivery->refresh();

            $result = $resolver->resolve($delivery->platform)->reply(
                $delivery->target_external_id,
                $response->message,
            );

            if ($result->success) {
                $delivery->update([
                    'status' => SocialReplyStatus::Sent,
                    'platform_reply_id' => $result->platformReplyId,
                    'last_error_code' => null,
                    'last_error_message' => null,
                    'sent_at' => now(),
                ]);

                AuditLogger::log(
                    eventType: 'social_reply.sent',
                    category: 'ticket',
                    actor: $response->user,
                    ticket: $ticket,
                    meta: [
                        'platform' => $delivery->platform,
                        'response_id' => $response->id,
                        'platform_reply_id' => $result->platformReplyId,
                    ],
                );

                $this->broadcast($delivery->fresh(), $ticket);

                return;
            }

            $delivery->update([
                'last_error_code' => $result->errorCode,
                'last_error_message' => Str::limit((string) ($result->errorMessage ?? 'Gagal mengirim balasan.'), 1000),
            ]);

            // Gagal sementara: jadwalkan retry sesuai backoff jika jatah attempts masih ada.
            if ($result->retryable && $this->attempts() < $this->tries()) {
                $backoff = $this->backoff();
                $delay = $backoff[min(max(0, $this->attempts() - 1), count($backoff) - 1)] ?? 60;
                $this->release($delay);

                return;
            }

            // Gagal permanen atau attempts habis: tandai failed dan hentikan retry.
            $delivery->update([
                'status' => SocialReplyStatus::Failed,
            ]);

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
