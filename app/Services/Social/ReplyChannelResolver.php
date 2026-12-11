<?php

namespace App\Services\Social;

use App\Enums\SocialReplyStatus;
use App\Models\SocialReplyDelivery;
use App\Models\Ticket;
use App\Models\TicketResponse;
use Illuminate\Support\Carbon;

class ReplyChannelResolver
{
    public const PRIVATE_REPLY_WINDOW_DAYS = 7;

    public const SEND_API_WINDOW_HOURS = 24;

    public function __construct(
        private readonly MetaTokenService $metaTokens,
        private readonly InstagramReplyTargetResolver $igTargetResolver,
    ) {}

    /**
     * Hitung ketersediaan kanal balasan (Komentar, DM, Komentar + DM) per target balasan.
     *
     * @return array{
     *     default_channel: 'comment'|'dm',
     *     target_type: 'comment'|'dm',
     *     is_development_mode: bool,
     *     target_username: string|null,
     *     comment: array{available: bool, reason: string|null, via: string|null},
     *     dm: array{
     *         available: bool,
     *         reason: string|null,
     *         info: string|null,
     *         via: 'private_reply'|'send_api'|null,
     *         remaining_label: string|null,
     *         expires_at: string|null,
     *         target_igsid: string|null,
     *         target_external_id: string|null
     *     },
     *     both: array{available: bool, reason: string|null, via: string|null}
     * }
     */
    public function resolve(Ticket $ticket, ?Ticket $targetBubble = null, ?TicketResponse $targetResponse = null): array
    {
        $platform = $ticket->socialPlatform();
        $isDev = $this->metaTokens->isDevelopmentMode();
        $bubble = $targetBubble ?? $ticket;

        $isDmTarget = ($targetResponse instanceof TicketResponse && $this->isDmResponse($targetResponse))
            || ($targetResponse === null && $bubble->channel_type === 'dm');

        $targetUsername = $targetResponse instanceof TicketResponse && filled($targetResponse->ig_username)
            ? ltrim(trim((string) $targetResponse->ig_username), '@')
            : $bubble->instagramUsername();

        $commentAvailable = $platform !== null && ($ticket->channel_type !== 'dm' || filled($ticket->ig_comment_id));
        $comment = [
            'available' => $commentAvailable,
            'reason' => $commentAvailable ? null : 'Tiket ini berasal dari DM sehingga tidak memiliki komentar publik untuk dibalas.',
            'via' => $commentAvailable ? 'comment' : null,
        ];

        $dm = $this->resolveDmChannel($ticket, $bubble, $targetResponse, $platform, $isDmTarget, $targetUsername);

        $bothAvailable = $comment['available'] && $dm['available'];
        $both = [
            'available' => $bothAvailable,
            'reason' => $bothAvailable ? null : (! $comment['available'] ? $comment['reason'] : $dm['reason']),
            'via' => $bothAvailable ? 'both' : null,
        ];

        return [
            'default_channel' => $isDmTarget ? 'dm' : 'comment',
            'target_type' => $isDmTarget ? 'dm' : 'comment',
            'is_development_mode' => $isDev,
            'target_username' => $targetUsername,
            'comment' => $comment,
            'dm' => $dm,
            'both' => $both,
        ];
    }

    /**
     * @return array{
     *     available: bool,
     *     reason: string|null,
     *     info: string|null,
     *     via: 'private_reply'|'send_api'|null,
     *     remaining_label: string|null,
     *     expires_at: string|null,
     *     target_igsid: string|null,
     *     target_external_id: string|null
     * }
     */
    private function resolveDmChannel(
        Ticket $ticket,
        Ticket $bubble,
        ?TicketResponse $targetResponse,
        ?string $platform,
        bool $isDmTarget,
        ?string $targetUsername,
    ): array {
        if (! in_array($platform, ['facebook', 'instagram'], true)) {
            return $this->unavailableDm('Platform ini tidak mendukung pengiriman DM.');
        }

        $dmPerm = $this->metaTokens->dmPermissionFor($platform);
        if (! $dmPerm['granted']) {
            return $this->unavailableDm((string) ($dmPerm['reason'] ?? 'Izin pengiriman DM belum terpenuhi.'));
        }

        $targetIgsid = $this->resolveTargetIgsid($ticket, $bubble, $targetResponse, $targetUsername);
        $lastInboundDmAt = $this->resolveLastInboundDmAt($ticket, $targetIgsid);
        $dm24hExpiresAt = $lastInboundDmAt?->copy()->addHours(self::SEND_API_WINDOW_HOURS);
        $dm24hActive = $targetIgsid !== '' && $dm24hExpiresAt !== null && $dm24hExpiresAt->isFuture();

        if ($isDmTarget) {
            if ($dm24hActive && $dm24hExpiresAt !== null) {
                $hoursRemaining = max(1, (int) ceil(now()->diffInMinutes($dm24hExpiresAt, false) / 60));

                return [
                    'available' => true,
                    'reason' => null,
                    'info' => null,
                    'via' => 'send_api',
                    'remaining_label' => "DM bisa dikirim {$hoursRemaining} jam lagi",
                    'expires_at' => $dm24hExpiresAt->toIso8601String(),
                    'target_igsid' => $targetIgsid,
                    'target_external_id' => $targetIgsid,
                ];
            }

            return $this->unavailableDm('Jendela 24 jam sudah berakhir. Pelapor perlu mengirim DM lagi.');
        }

        // Target = komentar: cek Private Reply (7 hari, sekali pakai), lalu fallback ke Send API jika ada DM < 24 jam.
        $targetExternalId = $this->resolveCommentTargetId($ticket, $bubble, $targetResponse, $platform);
        if ($targetExternalId === '') {
            if ($dm24hActive && $dm24hExpiresAt !== null) {
                $hoursRemaining = max(1, (int) ceil(now()->diffInMinutes($dm24hExpiresAt, false) / 60));

                return [
                    'available' => true,
                    'reason' => null,
                    'info' => 'DM akan dikirim sebagai balasan percakapan karena pelapor mengirim DM dalam 24 jam terakhir.',
                    'via' => 'send_api',
                    'remaining_label' => "DM bisa dikirim {$hoursRemaining} jam lagi",
                    'expires_at' => $dm24hExpiresAt->toIso8601String(),
                    'target_igsid' => $targetIgsid,
                    'target_external_id' => $targetIgsid,
                ];
            }

            return $this->unavailableDm('ID komentar asal tidak ditemukan untuk mengirim DM.');
        }

        $alreadySent = SocialReplyDelivery::query()
            ->where('platform', $platform)
            ->where('target_external_id', $targetExternalId)
            ->where(function ($q): void {
                $q->where('dm_status', SocialReplyStatus::Sent->value)
                    ->orWhereNotNull('dm_message_id');
            })
            ->exists();

        $commentAt = ($targetResponse instanceof TicketResponse ? ($targetResponse->sent_at ?? $targetResponse->created_at) : null)
            ?? $bubble->external_occurred_at
            ?? $ticket->external_occurred_at
            ?? $ticket->created_at;
        $prExpiresAt = $commentAt instanceof Carbon ? $commentAt->copy()->addDays(self::PRIVATE_REPLY_WINDOW_DAYS) : null;
        $prExpired = $prExpiresAt !== null && $prExpiresAt->isPast();

        if (! $alreadySent && ! $prExpired) {
            $remainingDays = $prExpiresAt !== null
                ? max(1, (int) ceil(now()->diffInHours($prExpiresAt, false) / 24))
                : self::PRIVATE_REPLY_WINDOW_DAYS;

            return [
                'available' => true,
                'reason' => null,
                'info' => null,
                'via' => 'private_reply',
                'remaining_label' => "DM bisa dikirim {$remainingDays} hari lagi",
                'expires_at' => $prExpiresAt?->toIso8601String(),
                'target_igsid' => $targetIgsid !== '' ? $targetIgsid : null,
                'target_external_id' => $targetExternalId,
            ];
        }

        if ($dm24hActive && $dm24hExpiresAt !== null && $lastInboundDmAt !== null) {
            $hoursAgo = max(0, (int) floor($lastInboundDmAt->diffInMinutes(now()) / 60));
            $agoLabel = $hoursAgo < 1 ? 'baru saja' : "{$hoursAgo} jam lalu";
            $hoursRemaining = max(1, (int) ceil(now()->diffInMinutes($dm24hExpiresAt, false) / 60));
            $info = $alreadySent
                ? "Private reply sudah terpakai. DM akan dikirim sebagai balasan percakapan karena pelapor mengirim DM {$agoLabel}."
                : "Jendela private reply 7 hari sudah lewat. DM akan dikirim sebagai balasan percakapan karena pelapor mengirim DM {$agoLabel}.";

            return [
                'available' => true,
                'reason' => null,
                'info' => $info,
                'via' => 'send_api',
                'remaining_label' => "DM bisa dikirim {$hoursRemaining} jam lagi",
                'expires_at' => $dm24hExpiresAt->toIso8601String(),
                'target_igsid' => $targetIgsid,
                'target_external_id' => $targetIgsid,
            ];
        }

        $reason = $alreadySent
            ? 'Private reply untuk komentar ini sudah terpakai, dan belum ada DM masuk dari pelapor dalam 24 jam terakhir.'
            : 'Jendela waktu 7 hari untuk mengirim private reply sudah lewat, dan belum ada DM masuk dari pelapor dalam 24 jam terakhir.';

        return $this->unavailableDm($reason, $targetExternalId);
    }

    /**
     * @return array{
     *     available: bool,
     *     reason: string,
     *     info: null,
     *     via: null,
     *     remaining_label: null,
     *     expires_at: null,
     *     target_igsid: null,
     *     target_external_id: string|null
     * }
     */
    private function unavailableDm(string $reason, ?string $targetExternalId = null): array
    {
        return [
            'available' => false,
            'reason' => $reason,
            'info' => null,
            'via' => null,
            'remaining_label' => null,
            'expires_at' => null,
            'target_igsid' => null,
            'target_external_id' => $targetExternalId,
        ];
    }

    private function isDmResponse(TicketResponse $response): bool
    {
        return $response->channel_type === 'dm'
            || $response->source === 'instagram_dm'
            || $response->source === 'instagram_dm_direct';
    }

    private function resolveCommentTargetId(Ticket $ticket, Ticket $bubble, ?TicketResponse $targetResponse, string $platform): string
    {
        if ($platform === 'instagram' && $targetResponse instanceof TicketResponse && filled($targetResponse->ig_comment_id)) {
            return trim((string) $targetResponse->ig_comment_id);
        }

        if ($platform === 'instagram') {
            return trim((string) ($this->igTargetResolver->resolve($bubble)['target_id'] ?? $ticket->external_id));
        }

        return trim((string) $ticket->external_id);
    }

    private function resolveTargetIgsid(Ticket $ticket, Ticket $bubble, ?TicketResponse $targetResponse, ?string $targetUsername): string
    {
        $candidates = [
            $targetResponse?->sender_igsid,
            $bubble->sender_igsid,
            $ticket->sender_igsid,
        ];

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && trim($candidate) !== '') {
                return trim($candidate);
            }
        }

        if ($targetUsername !== null && $targetUsername !== '') {
            $normalized = ltrim(mb_strtolower($targetUsername), '@');
            $fromResponse = TicketResponse::query()
                ->whereNotNull('sender_igsid')
                ->whereRaw('LOWER(TRIM(LEADING "@" FROM COALESCE(ig_username, ""))) = ?', [$normalized])
                ->latest('id')
                ->value('sender_igsid');
            if (is_string($fromResponse) && trim($fromResponse) !== '') {
                return trim($fromResponse);
            }
        }

        return '';
    }

    private function resolveLastInboundDmAt(Ticket $ticket, string $targetIgsid): ?Carbon
    {
        $query = TicketResponse::query()
            ->whereNull('user_id')
            ->where('is_system', false)
            ->where('is_echo', false)
            ->where('channel_type', 'dm');

        if ($targetIgsid !== '') {
            $query->where(function ($q) use ($ticket, $targetIgsid): void {
                $q->where('sender_igsid', $targetIgsid)
                    ->orWhere('ticket_id', $ticket->id);
            });
        } else {
            $query->where('ticket_id', $ticket->id);
        }

        $latest = $query->orderByDesc('sent_at')->orderByDesc('id')->value('sent_at');
        if ($latest !== null) {
            return Carbon::parse($latest);
        }

        if ($ticket->channel_type === 'dm') {
            return $ticket->external_occurred_at ?? $ticket->created_at;
        }

        return null;
    }
}
