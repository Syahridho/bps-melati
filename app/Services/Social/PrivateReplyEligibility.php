<?php

namespace App\Services\Social;

use App\Enums\SocialReplyStatus;
use App\Models\SocialReplyDelivery;
use App\Models\Ticket;
use App\Models\TicketResponse;
use Illuminate\Support\Carbon;

class PrivateReplyEligibility
{
    public const WINDOW_DAYS = 7;

    public function __construct(
        private readonly MetaTokenService $metaTokens,
        private readonly InstagramReplyTargetResolver $igTargetResolver,
    ) {}

    /**
     * @return array{
     *     supported: bool,
     *     eligible: bool,
     *     expired: bool,
     *     already_sent: bool,
     *     permission_ok: bool,
     *     is_development_mode: bool,
     *     remaining_days: int|null,
     *     remaining_label: string|null,
     *     expires_at: string|null,
     *     reason: string|null,
     *     target_external_id: string|null
     * }
     */
    public function forTicket(Ticket $ticket, ?Ticket $targetBubble = null, ?TicketResponse $targetResponse = null): array
    {
        $platform = $ticket->socialPlatform();
        $isDev = $this->metaTokens->isDevelopmentMode();

        if (! in_array($platform, ['facebook', 'instagram'], true)) {
            return [
                'supported' => false,
                'eligible' => false,
                'expired' => false,
                'already_sent' => false,
                'permission_ok' => false,
                'is_development_mode' => $isDev,
                'remaining_days' => null,
                'remaining_label' => null,
                'expires_at' => null,
                'reason' => 'Platform ini tidak mendukung pengiriman DM.',
                'target_external_id' => null,
            ];
        }

        if ($platform === 'instagram' && $ticket->channel_type === 'dm') {
            return $this->forInstagramDmTicket($ticket, $isDev);
        }

        $bubble = $targetBubble ?? $ticket;
        if ($platform === 'instagram' && $targetResponse instanceof TicketResponse && filled($targetResponse->ig_comment_id)) {
            $targetExternalId = trim((string) $targetResponse->ig_comment_id);
        } else {
            $targetExternalId = $platform === 'instagram'
                ? ($this->igTargetResolver->resolve($bubble)['target_id'] ?? $ticket->external_id)
                : $ticket->external_id;
            $targetExternalId = trim((string) $targetExternalId);
        }

        if ($targetExternalId === '') {
            return [
                'supported' => true,
                'eligible' => false,
                'expired' => false,
                'already_sent' => false,
                'permission_ok' => true,
                'is_development_mode' => $isDev,
                'remaining_days' => null,
                'remaining_label' => null,
                'expires_at' => null,
                'reason' => 'ID komentar asal tidak ditemukan untuk mengirim DM.',
                'target_external_id' => null,
            ];
        }

        $dmPerm = $this->metaTokens->dmPermissionFor($platform);
        if (! $dmPerm['granted']) {
            return [
                'supported' => true,
                'eligible' => false,
                'expired' => false,
                'already_sent' => false,
                'permission_ok' => false,
                'is_development_mode' => $isDev,
                'remaining_days' => null,
                'remaining_label' => null,
                'expires_at' => null,
                'reason' => $dmPerm['reason'],
                'target_external_id' => $targetExternalId,
            ];
        }

        $alreadySent = SocialReplyDelivery::query()
            ->where('platform', $platform)
            ->where('target_external_id', $targetExternalId)
            ->where(function ($q): void {
                $q->where('dm_status', SocialReplyStatus::Sent->value)
                    ->orWhereNotNull('dm_message_id');
            })
            ->exists();

        if ($alreadySent) {
            return [
                'supported' => true,
                'eligible' => false,
                'expired' => false,
                'already_sent' => true,
                'permission_ok' => true,
                'is_development_mode' => $isDev,
                'remaining_days' => null,
                'remaining_label' => null,
                'expires_at' => null,
                'reason' => 'Komentar ini sudah pernah menerima balasan DM sebelumnya.',
                'target_external_id' => $targetExternalId,
            ];
        }

        $commentAt = ($targetResponse instanceof TicketResponse ? ($targetResponse->sent_at ?? $targetResponse->created_at) : null)
            ?? $bubble->external_occurred_at
            ?? $ticket->external_occurred_at
            ?? $ticket->created_at;
        $expiresAt = $commentAt instanceof Carbon ? $commentAt->copy()->addDays(self::WINDOW_DAYS) : null;

        if ($expiresAt !== null && $expiresAt->isPast()) {
            return [
                'supported' => true,
                'eligible' => false,
                'expired' => true,
                'already_sent' => false,
                'permission_ok' => true,
                'is_development_mode' => $isDev,
                'remaining_days' => 0,
                'remaining_label' => null,
                'expires_at' => $expiresAt->toIso8601String(),
                'reason' => 'Jendela waktu 7 hari untuk mengirim DM ke komentar ini sudah lewat.',
                'target_external_id' => $targetExternalId,
            ];
        }

        $remainingDays = $expiresAt !== null
            ? max(1, (int) ceil(now()->diffInHours($expiresAt, false) / 24))
            : self::WINDOW_DAYS;

        return [
            'supported' => true,
            'eligible' => true,
            'expired' => false,
            'already_sent' => false,
            'permission_ok' => true,
            'is_development_mode' => $isDev,
            'remaining_days' => $remainingDays,
            'remaining_label' => "DM bisa dikirim {$remainingDays} hari lagi",
            'expires_at' => $expiresAt?->toIso8601String(),
            'reason' => null,
            'target_external_id' => $targetExternalId,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function forInstagramDmTicket(Ticket $ticket, bool $isDev): array
    {
        $igsid = trim((string) $ticket->sender_igsid);
        if ($igsid === '') {
            return [
                'supported' => true,
                'eligible' => false,
                'expired' => false,
                'already_sent' => false,
                'permission_ok' => true,
                'is_development_mode' => $isDev,
                'remaining_days' => null,
                'remaining_label' => null,
                'expires_at' => null,
                'reason' => 'IGSID pengirim tidak ditemukan pada tiket DM ini.',
                'target_external_id' => null,
            ];
        }

        $dmPerm = $this->metaTokens->dmPermissionFor('instagram');
        if (! $dmPerm['granted']) {
            return [
                'supported' => true,
                'eligible' => false,
                'expired' => false,
                'already_sent' => false,
                'permission_ok' => false,
                'is_development_mode' => $isDev,
                'remaining_days' => null,
                'remaining_label' => null,
                'expires_at' => null,
                'reason' => $dmPerm['reason'],
                'target_external_id' => $igsid,
            ];
        }

        $lastInbound = $ticket->responses()
            ->whereNull('user_id')
            ->where('is_system', false)
            ->where('is_echo', false)
            ->orderByDesc('sent_at')
            ->value('sent_at');

        $referenceAt = $lastInbound !== null
            ? Carbon::parse($lastInbound)
            : ($ticket->external_occurred_at ?? $ticket->created_at);

        $expiresAt = $referenceAt instanceof Carbon ? $referenceAt->copy()->addHours(24) : null;
        if ($expiresAt !== null && $expiresAt->isPast()) {
            return [
                'supported' => true,
                'eligible' => false,
                'expired' => true,
                'already_sent' => false,
                'permission_ok' => true,
                'is_development_mode' => $isDev,
                'remaining_days' => 0,
                'remaining_label' => null,
                'expires_at' => $expiresAt->toIso8601String(),
                'reason' => 'Jendela waktu 24 jam sejak pesan terakhir pelapor di DM Instagram sudah lewat.',
                'target_external_id' => $igsid,
            ];
        }

        $hoursRemaining = $expiresAt !== null ? max(1, (int) ceil(now()->diffInMinutes($expiresAt, false) / 60)) : 24;

        return [
            'supported' => true,
            'eligible' => true,
            'expired' => false,
            'already_sent' => false,
            'permission_ok' => true,
            'is_development_mode' => $isDev,
            'remaining_days' => 1,
            'remaining_label' => "DM bisa dikirim {$hoursRemaining} jam lagi",
            'expires_at' => $expiresAt?->toIso8601String(),
            'reason' => null,
            'target_external_id' => $igsid,
        ];
    }
}
