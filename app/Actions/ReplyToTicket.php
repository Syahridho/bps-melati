<?php

namespace App\Actions;

use App\Enums\EmailStatus;
use App\Enums\SocialReplyStatus;
use App\Enums\UserRole;
use App\Events\InboxUpdated;
use App\Events\TicketResponseCreated;
use App\Events\TicketUpdated;
use App\Exceptions\TicketAlreadyCompletedException;
use App\Exceptions\TicketAlreadyRespondedException;
use App\Jobs\SendSocialPrivateReplyJob;
use App\Jobs\SendSocialReplyJob;
use App\Jobs\SendTicketResponseNotification;
use App\Models\SocialReplyDelivery;
use App\Models\Ticket;
use App\Models\TicketResponse;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\ReplyDeliveryPolicy;
use App\Services\Social\ComposeReplyText;
use App\Services\Social\InstagramReplyTargetResolver;
use App\Support\SafeBroadcast;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Sumber kebenaran untuk menyimpan balasan petugas terhadap sebuah tiket.
 *
 * Urutan guarantee:
 *  1. Lock Redis per tiket  -> request kembar tidak sama-sama menunggu row lock.
 *  2. Transaksi DB + lockForUpdate pada baris tiket -> pemeriksaan & tulis bersifat atomik.
 *  3. Idempotency key (unique index) -> retry / double submit tidak menyimpan dobel.
 *  4. Respon awal "hanya sekali" dijamin unique index generated column, diperiksa
 *     ulang di dalam lock agar pesannya informatif (409) alih-alih 500.
 *  5. Broadcast & notifikasi dijalankan setelah commit.
 */
class ReplyToTicket
{
    public function __construct(private ReplyDeliveryPolicy $deliveryPolicy) {}

    /**
     * Ranking status agar tidak menurunkan status yang sudah lebih tinggi.
     *
     * @var array<string, int>
     */
    private const STATUS_RANK = [
        'baru' => 0,
        'dibuka_kembali' => 0,
        'respon_awal' => 1,
        'respon_substantif' => 2,
        'selesai' => 3,
    ];

    /**
     * @param  array<string, mixed>  $payload
     * @param  list<UploadedFile>  $attachments
     */
    public function handle(Ticket $ticket, User $actor, array $payload, array $attachments = []): ReplyResult
    {
        $type = (string) $payload['type'];
        $message = (string) $payload['message'];
        $sourceResponseId = isset($payload['source_response_id']) ? (int) $payload['source_response_id'] : null;
        $replyToId = isset($payload['reply_to_id']) && $payload['reply_to_id'] !== '' ? (int) $payload['reply_to_id'] : null;
        $replyToTicketId = isset($payload['reply_to_ticket_id']) && $payload['reply_to_ticket_id'] !== '' ? (int) $payload['reply_to_ticket_id'] : null;
        $forceInternal = (bool) ($payload['force_internal'] ?? false);
        $sendToSocial = array_key_exists('send_to_social', $payload) ? (bool) $payload['send_to_social'] : true;
        $replyChannel = in_array((string) ($payload['reply_channel'] ?? 'comment'), ['comment', 'dm', 'both'], true)
            ? (string) ($payload['reply_channel'] ?? 'comment')
            : 'comment';
        $extraTags = is_array($payload['extra_tags'] ?? null) ? $payload['extra_tags'] : [];
        $idempotencyKey = $this->normalizeKey($payload['idempotency_key'] ?? null);
        $expectedVersion = isset($payload['expected_version']) && $payload['expected_version'] !== ''
            ? (int) $payload['expected_version']
            : null;

        // Layer 1: lock Redis agar request kembar tidak berlomba masuk ke row lock.
        return Cache::lock("ticket:{$ticket->id}:reply", 10)->block(5, function () use ($ticket, $actor, $type, $message, $sourceResponseId, $replyToId, $replyToTicketId, $forceInternal, $sendToSocial, $replyChannel, $extraTags, $idempotencyKey, $expectedVersion, $attachments): ReplyResult {
            // Replay idempoten: key yang sama sudah pernah berhasil disimpan.
            $replayed = $this->findByKey($ticket->id, $idempotencyKey);

            if ($replayed !== null) {
                Log::info('Replay idempotency balasan tiket, tidak menyimpan ulang.', [
                    'ticket_id' => $ticket->id,
                    'response_id' => $replayed->id,
                ]);

                return new ReplyResult($replayed, true);
            }

            try {
                return DB::transaction(function () use ($ticket, $actor, $type, $message, $sourceResponseId, $replyToId, $replyToTicketId, $forceInternal, $sendToSocial, $replyChannel, $extraTags, $idempotencyKey, $expectedVersion, $attachments): ReplyResult {
                    // Kunci baris tiket: semua penulis lain untuk tiket ini ikut antre.
                    $locked = Ticket::whereKey($ticket->id)->lockForUpdate()->firstOrFail();

                    // Pemeriksaan ulang idempotency di dalam lock (memperkecil jendela race).
                    $replayed = $this->findByKey($locked->id, $idempotencyKey);

                    if ($replayed !== null) {
                        return new ReplyResult($replayed, true);
                    }

                    if ($locked->status === 'selesai') {
                        throw new TicketAlreadyCompletedException;
                    }

                    // Pertahanan berlapis: jalur mana pun yang memanggil action ini
                    // tetap tunduk pada aturan balas & tujuan pengiriman yang sama.
                    $delivery = $this->deliveryPolicy->decide($actor, $locked);

                    if ($delivery === ReplyDeliveryPolicy::FORBIDDEN) {
                        $picName = $locked->assignedTo?->name;
                        $denyMessage = $picName
                            ? "Laporan ini ditangani oleh {$picName}. Hanya PIC atau admin yang berhak membalas."
                            : 'Anda tidak berhak membalas tiket ini.';

                        throw new AuthorizationException($denyMessage);
                    }

                    // Hanya balasan yang boleh dikirim ke pelapor yang punya
                    // antrean email/sosial; sisanya murni catatan internal.
                    $isInternal = $delivery === ReplyDeliveryPolicy::INTERNAL || $forceInternal;

                    // "Respon awal hanya sekali" — dicek di dalam lock agar pesan 409-nya informatif.
                    if ($type === 'respon_awal') {
                        $this->guardResponAwal($locked, $actor);
                    }

                    $initialEmailStatus = $isInternal || blank($locked->reporter_email)
                        ? EmailStatus::Skipped
                        : EmailStatus::Pending;

                    $finalMessage = (string) $message;
                    $targetUsername = null;
                    if (! $isInternal && $locked->socialPlatform() === 'instagram') {
                        $igResolver = app(InstagramReplyTargetResolver::class);
                        $bubble = $locked;
                        if ($replyToTicketId !== null && $replyToTicketId !== $locked->id) {
                            $candidateTicket = Ticket::find($replyToTicketId);
                            if ($candidateTicket !== null
                                && $candidateTicket->socialPlatform() === 'instagram'
                                && (string) $candidateTicket->external_parent_id === (string) $locked->external_parent_id) {
                                $bubble = $candidateTicket;
                            }
                        }

                        $replyToResp = $replyToId !== null ? TicketResponse::find($replyToId) : null;
                        $respHandle = ($replyToResp !== null && $replyToResp->user_id === null)
                            ? ltrim(trim((string) $replyToResp->ig_username), '@')
                            : '';

                        $candidateUsername = $respHandle !== '' ? $respHandle : $bubble->instagramUsername();
                        if ($candidateUsername !== null && ! $igResolver->isOwnAccount($candidateUsername)) {
                            $targetUsername = ltrim(trim($candidateUsername), '@');
                        }

                        if ($sendToSocial && $replyChannel !== 'dm' && $locked->channel_type !== 'dm' && config('services.social_import.reply.enabled', true)) {
                            $normalizedExtra = $igResolver->normalizeExtraTags($bubble, $extraTags);
                            $finalMessage = app(ComposeReplyText::class)->compose($finalMessage, $targetUsername, $normalizedExtra);
                        }
                    }

                    $response = TicketResponse::create([
                        'ticket_id' => $locked->id,
                        'source_response_id' => $sourceResponseId,
                        'reply_to_id' => $replyToId,
                        'reply_to_ticket_id' => $replyToTicketId,
                        'target_username' => $targetUsername,
                        'user_id' => $actor->id,
                        'type' => $type,
                        'is_internal' => $isInternal,
                        'message' => $finalMessage,
                        'idempotency_key' => $idempotencyKey,
                        'sent_at' => now(),
                        'email_status' => $initialEmailStatus,
                    ]);

                    foreach ($attachments as $file) {
                        $path = $file->store("response_attachments/{$response->id}", 'public');

                        $response->attachments()->create([
                            'path' => $path,
                            'original_name' => $file->getClientOriginalName(),
                            'mime_type' => $file->getClientMimeType(),
                            'size' => $file->getSize(),
                        ]);
                    }

                    // Status hanya boleh maju. expected_version dicatat untuk observabilitas
                    // namun tidak memblokir: balasan berurutan antar petugas itu normal.
                    $updates = [];
                    $newRank = self::STATUS_RANK[$type] ?? 0;
                    $currentRank = self::STATUS_RANK[$locked->status] ?? 0;

                    if ($newRank > $currentRank) {
                        $updates['status'] = $type;
                    }

                    if (! $isInternal) {
                        $respondedAt = $response->sent_at ?? now();
                        $deadline = AutoCloseTickets::computeDeadlineFor($locked, $respondedAt);
                        $updates['last_staff_response_at'] = $respondedAt;
                        $updates['sla_deadline_at'] = $deadline;
                        $updates['sla_waiting_for'] = $deadline !== null ? AutoCloseTickets::WAITING_FOR_REPORTER : null;
                        $updates['is_expired'] = false;
                        $updates['expired_at'] = null;
                    }

                    if ($expectedVersion !== null && $expectedVersion !== $locked->version) {
                        Log::info('Balasan diterima dengan versi tiket yang sudah usang.', [
                            'ticket_id' => $locked->id,
                            'expected_version' => $expectedVersion,
                            'actual_version' => $locked->version,
                        ]);
                    }

                    $updates['version'] = $locked->version + 1;
                    $locked->update($updates);

                    return new ReplyResult($response->load(['user', 'attachments']), false);
                }, 3);
            } catch (Throwable $e) {
                // Race pada unique index (idempotency_key / respon_awal) = ada request kembar.
                if ($this->isUniqueViolation($e)) {
                    return $this->replayOrRethrow($ticket, $idempotencyKey, $type, $e);
                }

                throw $e;
            }
        });
    }

    /**
     * Efek samping yang harus berjalan setelah transaksi benar-benar commit.
     */
    /**
     * @param  list<string>  $extraTags
     */
    public function afterCommit(
        Ticket $ticket,
        TicketResponse $response,
        User $actor,
        bool $sendToSocial = true,
        ?int $replyToTicketId = null,
        array $extraTags = [],
        string $replyChannel = 'comment',
        bool $tagReporter = false,
    ): void {
        $ticket = $ticket->fresh(['channel']) ?? $ticket;
        $response->loadMissing(['user', 'attachments']);

        $isInternal = (bool) $response->is_internal;
        $replyChannel = in_array($replyChannel, ['comment', 'dm', 'both'], true) ? $replyChannel : 'comment';

        AuditLogger::log(
            eventType: 'ticket.replied',
            category: 'ticket',
            actor: $actor,
            ticket: $ticket,
            meta: [
                'response_id' => $response->id,
                'response_type' => $response->type,
                'status' => $ticket->status,
                // Hanya mode pengiriman, tanpa isi pesan.
                'delivery_mode' => $isInternal ? 'internal' : 'deliver',
            ],
        );

        Cache::put("response:{$response->id}", [
            'id' => $response->id,
            'ticket_id' => $ticket->id,
            'type' => $response->type,
            'message' => $response->message,
            'user' => $actor->name,
            'sent_at' => $response->sent_at?->toIso8601String(),
        ], now()->addHours(24));

        // Tanggapan internal tidak pernah menyentuh pelapor: tidak ada email,
        // tidak ada balasan media sosial, dan tidak ada siaran ke kanal publik.
        if (! $isInternal) {
            // Notifikasi ke pelapor: antrean terpisah, idempoten, tidak membatalkan balasan.
            SendTicketResponseNotification::dispatch($response)->afterCommit();
        }

        // Kirim balasan ke media sosial asal tiket bila opsi aktif dan tiket berasal dari sosmed.
        $socialPlatform = $ticket->socialPlatform();
        if (! $isInternal && $sendToSocial && $socialPlatform !== null && filled($ticket->external_id) && config('services.social_import.reply.enabled', true)) {
            // Bubble yang dibalas ditentukan server dari tiket, bukan dari username
            // atau ID tujuan yang dikirim klien. Harus berada di thread yang sama.
            $bubble = $ticket;
            if ($socialPlatform === 'instagram' && $replyToTicketId !== null && $replyToTicketId !== $ticket->id) {
                $candidate = Ticket::find($replyToTicketId);
                if ($candidate !== null
                    && $candidate->socialPlatform() === 'instagram'
                    && (string) $candidate->external_parent_id === (string) $ticket->external_parent_id) {
                    $bubble = $candidate;
                }
            }

            $resolver = app(InstagramReplyTargetResolver::class);
            $extraTags = $socialPlatform === 'instagram'
                ? $resolver->normalizeExtraTags($bubble, $extraTags)
                : [];
            $replyToResponse = ($socialPlatform === 'instagram' && $response->reply_to_id !== null)
                ? TicketResponse::find($response->reply_to_id)
                : null;
            $responseUsername = ($replyToResponse instanceof TicketResponse && $replyToResponse->user_id === null)
                ? ltrim(trim((string) $replyToResponse->ig_username), '@')
                : '';

            if ($replyToResponse instanceof TicketResponse && $replyToResponse->user_id === null && $responseUsername === '') {
                Log::warning('Username target balasan Instagram tidak ditemukan; fallback ke pelapor utama.', [
                    'ticket_id' => $ticket->id,
                    'reply_to_id' => $replyToResponse->id,
                ]);
            }

            $username = $socialPlatform === 'instagram'
                ? ($responseUsername !== '' ? $responseUsername : $bubble->instagramUsername())
                : null;
            $tagUsername = $username !== null && ! $resolver->isOwnAccount($username) ? $username : null;

            $isDmTicket = in_array($socialPlatform, ['instagram', 'facebook'], true) && $ticket->channel_type === 'dm';
            $sendComment = $isDmTicket ? false : in_array($replyChannel, ['comment', 'both'], true);
            $sendDm = in_array($replyChannel, ['dm', 'both'], true) && in_array($socialPlatform, ['facebook', 'instagram'], true);
            $effectiveChannel = $sendDm ? ($sendComment ? 'both' : 'dm') : 'comment';

            $delivery = SocialReplyDelivery::firstOrCreate(
                [
                    'ticket_response_id' => $response->id,
                    'platform' => $socialPlatform,
                ],
                [
                    'reply_channel' => $effectiveChannel,
                    'status' => $sendComment ? SocialReplyStatus::Pending : SocialReplyStatus::Skipped,
                    'dm_status' => $sendDm ? SocialReplyStatus::Pending : null,
                    'idempotency_key' => 'social:'.$response->id.':'.$socialPlatform,
                    'reply_to_ticket_id' => ($socialPlatform === 'instagram' && ! $isDmTicket) ? $bubble->id : null,
                    'tag_username' => $isDmTicket ? null : $tagUsername,
                    'extra_tags' => ($extraTags !== [] && ! $isDmTicket) ? $extraTags : null,
                    'tag_requested' => $socialPlatform === 'facebook' && $sendComment ? $tagReporter : false,
                    'target_external_id' => (string) ($isDmTicket
                        ? ($socialPlatform === 'facebook'
                            ? ($ticket->psid ?: $ticket->external_id)
                            : ($ticket->sender_igsid ?: $ticket->external_id))
                        : ($socialPlatform === 'instagram'
                            ? ($bubble->instagramTargetCommentId() ?? $ticket->external_id)
                            : $ticket->external_id)),
                    'attempts' => 0,
                    'dm_attempts' => 0,
                    'queued_at' => now(),
                ],
            );

            if ($sendComment) {
                SendSocialReplyJob::dispatch($delivery->id)->afterCommit();
            }
            if ($sendDm) {
                SendSocialPrivateReplyJob::dispatch($delivery->id)->afterCommit();
            }
        }

        // Broadcast ke kanal publik ticket (halaman /check pelapor) dan kanal staff.
        // Balasan sudah tersimpan dan tidak boleh gagal gara-gara broadcaster.
        $context = ['ticket_id' => $ticket->id, 'ticket_number' => $ticket->ticket_number, 'response_id' => $response->id];

        // Tanggapan internal tidak boleh dikirim ke kanal publik pelapor (/check).
        SafeBroadcast::send(
            'TicketUpdated',
            fn () => TicketUpdated::dispatch($ticket, $isInternal ? null : $response),
            $context,
        );
        SafeBroadcast::send('TicketResponseCreated', fn () => TicketResponseCreated::dispatch($ticket, $response, $actor), $context);
        SafeBroadcast::send('InboxUpdated', fn () => InboxUpdated::dispatch($ticket, $actor->name, $actor), $context);

        // Notifikasi laporan_selesai jika status tiket menjadi selesai.
        if ($ticket->status === 'selesai') {
            $recipients = User::query()
                ->where('is_active', true)
                ->whereIn('role', [UserRole::Admin, UserRole::Operator, UserRole::OperatorTim])
                ->pluck('id')
                ->map(fn ($id): int => (int) $id)
                ->all();

            // Tambahkan pembuat tiket (created_by) jika operator dan belum termasuk.
            if ($ticket->created_by && ! in_array((int) $ticket->created_by, $recipients, true)) {
                $recipients[] = (int) $ticket->created_by;
            }

            foreach ($recipients as $recipientId) {
                DB::table('notifications')->insert([
                    'id' => Str::uuid()->toString(),
                    'type' => 'laporan_selesai',
                    'notifiable_type' => User::class,
                    'notifiable_id' => $recipientId,
                    'data' => json_encode([
                        'id' => $ticket->id,
                        'ticket_number' => $ticket->ticket_number,
                        'type' => $ticket->classification,
                        'title' => 'Laporan selesai',
                        'message' => Str::limit((string) $ticket->title ?? (string) $ticket->content, 100),
                        'url' => '/dashboard/admin/completed-reports/'.$ticket->ticket_number,
                        'actor_name' => null,
                    ]),
                    'read_at' => null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }

    private function findByKey(int $ticketId, ?string $idempotencyKey): ?TicketResponse
    {
        if ($idempotencyKey === null) {
            return null;
        }

        return TicketResponse::with('user')
            ->where('ticket_id', $ticketId)
            ->withIdempotencyKey($idempotencyKey)
            ->first();
    }

    /**
     * Tolak bila Respon Awal untuk tiket ini sudah pernah tercatat.
     */
    private function guardResponAwal(Ticket $locked, ?User $actor = null): void
    {
        $firstResponse = TicketResponse::with('user')
            ->where('ticket_id', $locked->id)
            ->where('type', 'respon_awal')
            ->first();

        if ($firstResponse === null) {
            return;
        }

        Log::warning('Konflik balasan: Respon Awal sudah ada.', [
            'ticket_id' => $locked->id,
            'existing_response_id' => $firstResponse->id,
            'actor_id' => $actor?->id,
        ]);

        throw TicketAlreadyRespondedException::for(
            $firstResponse,
            $firstResponse->user?->name,
            ($firstResponse->sent_at ?? $firstResponse->created_at)?->toIso8601String(),
        );
    }

    private function normalizeKey(mixed $key): ?string
    {
        if (! is_string($key)) {
            return null;
        }

        $key = trim($key);

        return Str::isUuid($key) ? Str::lower($key) : null;
    }

    private function isUniqueViolation(Throwable $e): bool
    {
        return Str::contains($e->getMessage(), [
            'Duplicate entry',
            'duplicate key value',
            '1062',
        ]);
    }

    /**
     * Request kembar yang kalah race: kembalikan respons yang sudah tersimpan,
     * atau lempar 409 bila yang bentrok adalah Respon Awal.
     */
    private function replayOrRethrow(Ticket $ticket, ?string $idempotencyKey, string $type, Throwable $original): ReplyResult
    {
        $replayed = $this->findByKey($ticket->id, $idempotencyKey);

        if ($replayed !== null) {
            Log::info('Replay idempotency balasan tiket via unique index.', [
                'ticket_id' => $ticket->id,
                'response_id' => $replayed->id,
            ]);

            return new ReplyResult($replayed, true);
        }

        if ($type === 'respon_awal') {
            $this->guardResponAwal($ticket);
        }

        throw $original;
    }
}
