<?php

namespace App\Jobs;

use App\Enums\SocialReplyStatus;
use App\Events\TicketResponseSocialStatusUpdated;
use App\Models\SocialReplyDelivery;
use App\Models\Ticket;
use App\Services\AuditLogger;
use App\Services\Social\QueueHealthService;
use App\Services\Social\Reply\SocialCommentReplierResolver;
use App\Support\SafeBroadcast;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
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
            // Job lain sedang memegang lock; jangan diamkan status selamanya.
            if ($this->job !== null) {
                $this->release(10);
            }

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

            $delivery->update([
                'status' => SocialReplyStatus::Sending,
                'queued_at' => $delivery->queued_at ?? $delivery->created_at ?? now(),
                'last_attempt_at' => now(),
                'attempts' => $delivery->attempts + 1,
            ]);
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

            $safeMessage = Str::limit((string) ($result->errorMessage ?? 'Gagal mengirim balasan.'), 1000);

            $delivery->update([
                'last_error_code' => $result->errorCode,
                'last_error_message' => $safeMessage,
            ]);

            // Gagal sementara: jadwalkan retry sesuai backoff jika jatah attempts masih ada.
            if ($result->retryable && $this->attempts() < $this->tries()) {
                $backoff = $this->backoff();
                $delay = $backoff[min(max(0, $this->attempts() - 1), count($backoff) - 1)] ?? 60;

                // queued_at di masa depan menandai "dijadwalkan ulang", bukan macet.
                $delivery->update([
                    'status' => SocialReplyStatus::Pending,
                    'queued_at' => now()->addSeconds($delay),
                ]);

                if ($this->job !== null) {
                    $this->release($delay);

                    return;
                }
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

        if ($delivery->status === SocialReplyStatus::Sent || filled($delivery->platform_reply_id)) {
            return;
        }

        $delivery->update([
            'status' => SocialReplyStatus::Failed,
            'last_error_code' => 'worker_timeout',
            'last_error_message' => 'Pengiriman dihentikan sebelum selesai (worker timeout/berhenti). Silakan kirim ulang.',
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
