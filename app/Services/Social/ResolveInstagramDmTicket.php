<?php

namespace App\Services\Social;

use App\Enums\SocialReplyStatus;
use App\Models\Channel;
use App\Models\Ticket;
use App\Models\TicketResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

class ResolveInstagramDmTicket
{
    /**
     * Tentukan apakah DM masuk dari pelapor harus ditempelkan ke tiket aktif
     * atau membuat tiket baru.
     *
     * Urutan keputusan:
     * 1. Tidak ada tiket sebelumnya -> create
     * 2. Tiket sebelumnya sudah selesai/ditutup -> create
     * 3. DM masuk terakhir > N jam (INSTAGRAM_NEW_TICKET_AFTER_HOURS) -> create
     * 4. Aturan Respon Substantif aktif dan tiket sudah menerima balasan Respon Substantif terkirim
     *    sebelum waktu DM masuk -> create
     * 5. Selain itu -> append
     *
     * Harus dipanggil di dalam DB::transaction() + lock per pengirim.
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
        string $senderIgsid,
        ?string $username,
        Carbon $occurredAt,
        ?string $mid = null,
    ): array {
        $latest = Ticket::query()
            ->where('channel_id', $channel->id)
            ->where('source_app', 'social_instagram')
            ->where(function ($q) use ($senderIgsid, $username): void {
                $q->where('sender_igsid', $senderIgsid);

                if ($username !== null && $username !== '') {
                    $normalized = ltrim(mb_strtolower($username), '@');
                    $q->orWhereRaw('LOWER(TRIM(LEADING "@" FROM COALESCE(external_author_handle, ""))) = ?', [$normalized])
                        ->orWhereRaw('LOWER(TRIM(LEADING "@" FROM COALESCE(ig_username, ""))) = ?', [$normalized]);
                }
            })
            ->orderByRaw("CASE WHEN channel_type = 'dm' THEN 0 ELSE 1 END ASC")
            ->latest('id')
            ->lockForUpdate()
            ->first();

        if ($latest === null) {
            return $this->decide(
                action: 'create',
                target: null,
                parentTicket: null,
                reason: 'no_previous_ticket',
                reasonLabel: 'Tiket baru dibuat: DM pertama dari pelapor',
                igsid: $senderIgsid,
                mid: $mid,
                candidate: null,
                lastInboundAt: null,
                occurredAt: $occurredAt,
            );
        }

        $lastInboundAt = $this->resolveLastInboundDmAt($latest);

        // 2. Tiket sebelumnya sudah selesai/ditutup -> tiket baru.
        if ($latest->status === 'selesai') {
            return $this->decide(
                action: 'create',
                target: null,
                parentTicket: $latest,
                reason: 'previous_ticket_completed',
                reasonLabel: 'Tiket baru dibuat: tiket sebelumnya sudah selesai',
                igsid: $senderIgsid,
                mid: $mid,
                candidate: $latest,
                lastInboundAt: $lastInboundAt,
                occurredAt: $occurredAt,
            );
        }

        // 3. DM masuk terakhir pada tiket kandidat > N jam -> tiket baru.
        $thresholdHours = max(1, (int) config('services.meta.new_ticket_after_hours', 24));
        if ($lastInboundAt !== null && $lastInboundAt->copy()->addHours($thresholdHours)->lt($occurredAt)) {
            return $this->decide(
                action: 'create',
                target: null,
                parentTicket: $latest,
                reason: 'dm_window_expired',
                reasonLabel: "Tiket baru dibuat: jendela {$thresholdHours} jam berakhir",
                igsid: $senderIgsid,
                mid: $mid,
                candidate: $latest,
                lastInboundAt: $lastInboundAt,
                occurredAt: $occurredAt,
            );
        }

        // 4. Aturan Respon Substantif (jika aktif): bila tiket kandidat sudah menerima balasan
        //    Respon Substantif yang terkirim sebelum DM baru ini, buat tiket baru.
        $newAfterSubstantive = (bool) config('services.meta.new_ticket_after_substantive_reply', true);
        if ($newAfterSubstantive && $this->hasDeliveredSubstantiveReplyBefore($latest, $occurredAt)) {
            return $this->decide(
                action: 'create',
                target: null,
                parentTicket: $latest,
                reason: 'after_substantive_reply',
                reasonLabel: 'Tiket baru dibuat: pelapor mengirim DM setelah Respon Substantif',
                igsid: $senderIgsid,
                mid: $mid,
                candidate: $latest,
                lastInboundAt: $lastInboundAt,
                occurredAt: $occurredAt,
            );
        }

        // 5. Jika tiket kandidat berasal dari komentar & belum punya DM masuk sama sekali:
        //    tempelkan sebagai DM pertama (dan appendToExistingTicket akan mengisi last_inbound_dm_at).
        $reason = $lastInboundAt === null ? 'first_dm_on_comment_ticket' : 'within_active_window';

        return $this->decide(
            action: 'append',
            target: $latest,
            parentTicket: null,
            reason: $reason,
            reasonLabel: 'DM ditempelkan ke tiket aktif',
            igsid: $senderIgsid,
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

            $channel = (string) ($delivery->reply_channel ?? 'comment');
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

        if ($ticket->channel_type === 'dm') {
            return $ticket->external_occurred_at ?? $ticket->created_at;
        }

        return null;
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
        string $igsid,
        ?string $mid,
        ?Ticket $candidate,
        ?Carbon $lastInboundAt,
        Carbon $occurredAt,
    ): array {
        $hoursDiff = $lastInboundAt !== null
            ? round($lastInboundAt->diffInMinutes($occurredAt, false) / 60, 2)
            : null;

        Log::channel('instagram')->info('[IG-DM-RESOLVER] Keputusan tiket DM Instagram.', [
            'igsid' => $igsid,
            'mid' => $mid,
            'candidate_ticket_id' => $candidate?->id,
            'candidate_ticket_number' => $candidate?->ticket_number,
            'candidate_status' => $candidate?->status,
            'candidate_channel_type' => $candidate?->channel_type,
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
