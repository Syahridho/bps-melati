<?php

namespace App\Services\Social;

use App\Enums\SocialReplyStatus;
use App\Models\Channel;
use App\Models\Ticket;
use App\Models\TicketResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

class ResolveFacebookDmTicket
{
    /**
     * Tentukan apakah DM Messenger masuk dari pelapor (PSID) harus ditempelkan
     * ke tiket aktif atau membuat tiket baru.
     *
     * Hanya melihat tiket Messenger (channel_type = 'dm', source_app = 'social_facebook')
     * agar komentar publik Facebook tidak pernah tercampur dengan DM.
     *
     * @return array{
     *     action: 'create'|'append',
     *     target: Ticket|null,
     *     parent_ticket: Ticket|null,
     *     reason: string,
     *     reason_label: string
     * }
     */
    public function resolve(
        Channel $channel,
        string $psid,
        Carbon $occurredAt,
        ?string $mid = null,
    ): array {
        $latest = Ticket::query()
            ->where('channel_id', $channel->id)
            ->where('source_app', 'social_facebook')
            ->where('channel_type', 'dm')
            ->where('psid', $psid)
            ->latest('id')
            ->lockForUpdate()
            ->first();

        if ($latest === null) {
            return $this->decide(
                action: 'create',
                target: null,
                parentTicket: null,
                reason: 'no_previous_ticket',
                reasonLabel: 'Tiket baru dibuat: DM Messenger pertama dari pelapor',
                psid: $psid,
                mid: $mid,
                candidate: null,
                lastInboundAt: null,
                occurredAt: $occurredAt,
            );
        }

        $lastInboundAt = $this->resolveLastInboundDmAt($latest);

        if ($latest->status === 'selesai') {
            return $this->decide(
                action: 'create',
                target: null,
                parentTicket: $latest,
                reason: 'previous_ticket_completed',
                reasonLabel: 'Tiket baru dibuat: tiket Messenger sebelumnya sudah selesai',
                psid: $psid,
                mid: $mid,
                candidate: $latest,
                lastInboundAt: $lastInboundAt,
                occurredAt: $occurredAt,
            );
        }

        $thresholdHours = max(1, (int) config('services.meta.facebook_new_ticket_after_hours', 24));
        if ($lastInboundAt !== null && $lastInboundAt->copy()->addHours($thresholdHours)->lt($occurredAt)) {
            return $this->decide(
                action: 'create',
                target: null,
                parentTicket: $latest,
                reason: 'dm_window_expired',
                reasonLabel: "Tiket baru dibuat: jendela {$thresholdHours} jam berakhir",
                psid: $psid,
                mid: $mid,
                candidate: $latest,
                lastInboundAt: $lastInboundAt,
                occurredAt: $occurredAt,
            );
        }

        $newAfterSubstantive = (bool) config('services.meta.facebook_new_ticket_after_substantive_reply', true);
        if ($newAfterSubstantive && $this->hasDeliveredSubstantiveReplyBefore($latest, $occurredAt)) {
            return $this->decide(
                action: 'create',
                target: null,
                parentTicket: $latest,
                reason: 'after_substantive_reply',
                reasonLabel: 'Tiket baru dibuat: pelapor mengirim DM setelah Respon Substantif',
                psid: $psid,
                mid: $mid,
                candidate: $latest,
                lastInboundAt: $lastInboundAt,
                occurredAt: $occurredAt,
            );
        }

        return $this->decide(
            action: 'append',
            target: $latest,
            parentTicket: null,
            reason: 'within_active_window',
            reasonLabel: 'DM Messenger ditempelkan ke tiket aktif',
            psid: $psid,
            mid: $mid,
            candidate: $latest,
            lastInboundAt: $lastInboundAt,
            occurredAt: $occurredAt,
        );
    }

    private function hasDeliveredSubstantiveReplyBefore(Ticket $ticket, Carbon $occurredAt): bool
    {
        $replies = TicketResponse::query()
            ->with('socialDelivery')
            ->where('ticket_id', $ticket->id)
            ->where('type', 'respon_substantif')
            ->where('is_internal', false)
            ->where('is_system', false)
            ->where('is_echo', false)
            ->whereNotNull('user_id')
            ->orderByDesc('sent_at')
            ->orderByDesc('id')
            ->get();

        foreach ($replies as $reply) {
            $repliedAt = $reply->sent_at ?? $reply->created_at;
            if (! $repliedAt instanceof Carbon || $repliedAt->gte($occurredAt)) {
                continue;
            }

            $delivery = $reply->socialDelivery;
            if ($delivery === null) {
                return true;
            }

            $channel = (string) ($delivery->reply_channel ?? 'dm');
            $commentStatus = $delivery->status instanceof SocialReplyStatus ? $delivery->status->value : (string) $delivery->status;
            $dmStatus = $delivery->dm_status instanceof SocialReplyStatus ? $delivery->dm_status->value : (string) ($delivery->dm_status ?? '');

            $delivered = match ($channel) {
                'dm' => $dmStatus !== SocialReplyStatus::Failed->value,
                'both' => $commentStatus !== SocialReplyStatus::Failed->value || $dmStatus !== SocialReplyStatus::Failed->value,
                default => $commentStatus !== SocialReplyStatus::Failed->value,
            };

            if ($delivered) {
                return true;
            }
        }

        return false;
    }

    private function resolveLastInboundDmAt(Ticket $ticket): ?Carbon
    {
        if ($ticket->last_inbound_dm_at instanceof Carbon) {
            return $ticket->last_inbound_dm_at;
        }

        $latestResp = TicketResponse::query()
            ->where('ticket_id', $ticket->id)
            ->whereNull('user_id')
            ->where('is_system', false)
            ->where('is_echo', false)
            ->where('channel_type', 'dm')
            ->orderByDesc('sent_at')
            ->orderByDesc('id')
            ->value('sent_at');

        if ($latestResp !== null) {
            return Carbon::parse($latestResp);
        }

        return $ticket->external_occurred_at ?? $ticket->created_at;
    }

    /**
     * @return array{
     *     action: 'create'|'append',
     *     target: Ticket|null,
     *     parent_ticket: Ticket|null,
     *     reason: string,
     *     reason_label: string
     * }
     */
    private function decide(
        string $action,
        ?Ticket $target,
        ?Ticket $parentTicket,
        string $reason,
        string $reasonLabel,
        string $psid,
        ?string $mid,
        ?Ticket $candidate,
        ?Carbon $lastInboundAt,
        Carbon $occurredAt,
    ): array {
        $hoursDiff = $lastInboundAt !== null
            ? round($lastInboundAt->diffInMinutes($occurredAt, false) / 60, 2)
            : null;

        Log::info('[FB-DM-RESOLVER] Keputusan tiket Facebook DM.', [
            'psid' => $psid,
            'mid' => $mid,
            'candidate_ticket_id' => $candidate?->id,
            'candidate_ticket_number' => $candidate?->ticket_number,
            'candidate_status' => $candidate?->status,
            'last_inbound_dm_at' => $lastInboundAt?->toIso8601String(),
            'occurred_at' => $occurredAt->toIso8601String(),
            'hours_diff' => $hoursDiff,
            'decision' => $action,
            'reason' => $reason,
            'reason_label' => $reasonLabel,
        ]);

        return [
            'action' => $action,
            'target' => $target,
            'parent_ticket' => $parentTicket,
            'reason' => $reason,
            'reason_label' => $reasonLabel,
        ];
    }
}
