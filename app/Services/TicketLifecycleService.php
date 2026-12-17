<?php

namespace App\Services;

use App\Actions\AutoCloseTickets;
use App\Enums\UserRole;
use App\Events\InboxUpdated;
use App\Events\TicketUpdated;
use App\Models\Ticket;
use App\Models\TicketResponse;
use App\Models\TicketStatusHistory;
use App\Models\User;
use App\Support\SafeBroadcast;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class TicketLifecycleService
{
    public const STATUS_REOPENED = 'dibuka_kembali';

    public const REASON_AUTO_CLOSE = 'auto_close';

    public const REASON_REOPENED_BY_INBOUND = 'reopened_by_inbound_message';

    public const REASON_REPORTER = 'reporter';

    public const REASON_MANUAL = 'manual';

    /**
     * Buka kembali laporan yang sudah Selesai ketika ada pesan masuk baru dari pelapor/thread.
     * Aman terhadap race condition (lockForUpdate), idempoten per trigger_external_id,
     * dan menolak pesan lama yang waktunya <= completed_at.
     */
    public function reopenFromInboundMessage(
        Ticket $ticket,
        ?TicketResponse $inboundResponse = null,
        ?Carbon $occurredAt = null,
        ?string $triggerAuthor = null,
        ?string $triggerExternalId = null,
        bool $isOtherParty = false,
    ): bool {
        if ($isOtherParty && ! config('social_reply.reopen_on_other_party', true)) {
            return false;
        }

        $reopenedTicket = DB::transaction(function () use (
            $ticket,
            $inboundResponse,
            $occurredAt,
            $triggerAuthor,
            $triggerExternalId,
        ): ?Ticket {
            $locked = Ticket::query()->lockForUpdate()->find($ticket->id);

            if ($locked === null || $locked->status !== 'selesai') {
                return null;
            }

            $completedAt = $locked->completed_at ?? $locked->first_completed_at;
            if ($occurredAt !== null && $completedAt !== null && $occurredAt->lessThanOrEqualTo($completedAt)) {
                return null;
            }

            $externalId = trim((string) ($triggerExternalId ?? ''));
            if ($externalId !== '') {
                $alreadyTriggered = TicketStatusHistory::query()
                    ->where('ticket_id', $locked->id)
                    ->where('reason', self::REASON_REOPENED_BY_INBOUND)
                    ->where('trigger_external_id', $externalId)
                    ->exists();

                if ($alreadyTriggered) {
                    return null;
                }
            }

            $now = now();
            $deadline = $locked->sla_waiting_for === AutoCloseTickets::WAITING_FOR_OPERATOR
                ? $locked->sla_deadline_at
                : AutoCloseTickets::computeDeadlineFor($locked, $occurredAt ?? $now);

            $locked->forceFill([
                'status' => self::STATUS_REOPENED,
                'is_read' => false,
                'completed_at' => null,
                'closed_reason' => null,
                'is_expired' => false,
                'expired_at' => null,
                'sla_deadline_at' => $deadline,
                'sla_waiting_for' => $deadline !== null ? AutoCloseTickets::WAITING_FOR_OPERATOR : null,
                'first_completed_at' => $locked->first_completed_at ?? $completedAt,
                'has_been_completed' => true,
                'last_reopened_at' => $now,
                'reopen_count' => ((int) $locked->reopen_count) + 1,
            ])->save();

            TicketStatusHistory::create([
                'ticket_id' => $locked->id,
                'from_status' => 'selesai',
                'to_status' => self::STATUS_REOPENED,
                'reason' => self::REASON_REOPENED_BY_INBOUND,
                'trigger_message_id' => $inboundResponse?->id,
                'trigger_external_id' => $externalId !== '' ? $externalId : null,
                'trigger_author' => $triggerAuthor !== null && trim($triggerAuthor) !== '' ? Str::limit(trim($triggerAuthor), 191, '') : null,
                'created_at' => $now,
            ]);

            return $locked->fresh();
        }, 3);

        if ($reopenedTicket === null) {
            return false;
        }

        app(TicketCacheInvalidator::class)->invalidateTicket($reopenedTicket);

        $authorLabel = $triggerAuthor !== null && trim($triggerAuthor) !== '' ? trim($triggerAuthor) : 'Pelapor';
        $excerpt = $inboundResponse !== null
            ? Str::limit(trim((string) $inboundResponse->message), 120)
            : 'Ada pesan baru dari pelapor.';

        $this->notifyReopened($reopenedTicket, $authorLabel, $excerpt);

        $context = [
            'ticket_id' => $reopenedTicket->id,
            'ticket_number' => $reopenedTicket->ticket_number,
            'reopen_count' => $reopenedTicket->reopen_count,
        ];
        SafeBroadcast::send('TicketUpdated', fn () => TicketUpdated::dispatch($reopenedTicket, $inboundResponse), $context);
        SafeBroadcast::send('InboxUpdated', fn () => InboxUpdated::dispatch($reopenedTicket, $authorLabel), $context);

        return true;
    }

    /**
     * Tutup laporan secara otomatis melalui AutoCloseTickets.
     */
    public function closeAutomatically(Ticket $ticket, int $days): bool
    {
        return app(AutoCloseTickets::class)->closeOne((int) $ticket->id, $days);
    }

    private function notifyReopened(Ticket $ticket, string $authorLabel, string $excerpt): void
    {
        $recipientIds = [];
        if ($ticket->assigned_to !== null) {
            $pic = User::query()
                ->whereKey($ticket->assigned_to)
                ->where('is_active', true)
                ->first();
            if ($pic !== null) {
                $recipientIds[] = (int) $pic->id;
            }
        }

        if ($recipientIds === []) {
            $recipientIds = User::query()
                ->where('role', UserRole::Admin->value)
                ->where('is_active', true)
                ->pluck('id')
                ->map(fn ($id): int => (int) $id)
                ->all();
        }

        if ($recipientIds === []) {
            return;
        }

        $now = now();
        $rows = [];
        foreach ($recipientIds as $userId) {
            $user = User::find($userId);
            $prefix = $user?->isAdmin() ? 'admin' : 'operator';
            $rows[] = [
                'id' => Str::uuid()->toString(),
                'type' => 'laporan_dibuka_kembali',
                'notifiable_type' => User::class,
                'notifiable_id' => $userId,
                'data' => json_encode([
                    'id' => $ticket->id,
                    'ticket_number' => $ticket->ticket_number,
                    'type' => $ticket->classification,
                    'title' => "Laporan {$ticket->ticket_number} dibuka kembali",
                    'message' => "{$authorLabel}: {$excerpt}",
                    'url' => "/dashboard/{$prefix}/incoming-reports/{$ticket->ticket_number}",
                    'actor_name' => $authorLabel,
                ]),
                'read_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        DB::table('notifications')->insert($rows);
    }
}
