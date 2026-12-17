<?php

namespace App\Http\Controllers\Concerns;

use App\Actions\AutoCloseTickets;
use App\Models\Ticket;

trait BuildsLaporanListPayload
{
    /**
     * Baris tiket untuk daftar Laporan Masuk / Laporan Saya.
     *
     * @return array<string, mixed>
     */
    protected function laporanListTicket(Ticket $ticket): array
    {
        return array_merge([
            'id' => $ticket->id,
            'ticket_number' => $ticket->ticket_number,
            'classification' => $ticket->classification,
            'service_type' => $ticket->service_type,
            'satuan_tugas' => $ticket->satuan_tugas,
            'reporter_name' => $ticket->reporter_name,
            'reporter_email' => $ticket->reporter_email,
            'reporter_wa' => $ticket->reporter_wa,
            'status' => $ticket->status,
            'has_been_completed' => (bool) $ticket->has_been_completed,
            'reopen_count' => (int) ($ticket->reopen_count ?? 0),
            'last_reopened_at' => $ticket->last_reopened_at?->toIso8601String(),
            'is_pengawasan' => (bool) $ticket->is_pengawasan,
            'is_flagged' => (bool) $ticket->is_flagged,
            'flagged_at' => $ticket->flagged_at?->toIso8601String(),
            'flagged_by_name' => $ticket->flaggedBy?->name,
            'flag_note' => $ticket->flag_note,
            'version' => $ticket->version,
            'is_read' => $ticket->is_read,
            'source_app' => $ticket->source_app,
            'channel_type' => $ticket->channel_type ?? 'comment',
            'has_dm_responses' => (bool) ($ticket->has_dm_responses ?? false),
            'channel' => $ticket->channel?->name ?? '-',
            'thread_ticket_count' => $this->resolveThreadTicketCount($ticket),
            'created_at' => $ticket->created_at->toIso8601String(),
            'last_responded_by' => $ticket->relationLoaded('lastResponse')
                ? $ticket->lastResponse?->user?->name
                : null,
            'assigned_to' => $ticket->assigned_to,
            'assigned_to_name' => $ticket->assignedTo?->name,
            'assignment_mode' => $ticket->assignment_mode,
            // Hak klaim dihitung di server (mode aktif + PIC kosong + operator).
            'can_claim' => auth()->user()?->can('claim', $ticket) ?? false,
        ], AutoCloseTickets::slaPayload($ticket), $this->profanityTicketProps($ticket));
    }

    /**
     * Baris tiket untuk daftar Laporan Selesai.
     *
     * @return array<string, mixed>
     */
    protected function completedListTicket(Ticket $ticket): array
    {
        return array_merge([
            'id' => $ticket->id,
            'ticket_number' => $ticket->ticket_number,
            'classification' => $ticket->classification,
            'service_type' => $ticket->service_type,
            'satuan_tugas' => $ticket->satuan_tugas,
            'reporter_name' => $ticket->reporter_name,
            'reporter_email' => $ticket->reporter_email,
            'reporter_wa' => $ticket->reporter_wa,
            'status' => $ticket->status,
            'has_been_completed' => (bool) $ticket->has_been_completed,
            'reopen_count' => (int) ($ticket->reopen_count ?? 0),
            'last_reopened_at' => $ticket->last_reopened_at?->toIso8601String(),
            'is_pengawasan' => (bool) $ticket->is_pengawasan,
            'is_flagged' => (bool) $ticket->is_flagged,
            'flagged_at' => $ticket->flagged_at?->toIso8601String(),
            'flagged_by_name' => $ticket->flaggedBy?->name,
            'flag_note' => $ticket->flag_note,
            'source_app' => $ticket->source_app,
            'channel_type' => $ticket->channel_type ?? 'comment',
            'has_dm_responses' => (bool) ($ticket->has_dm_responses ?? false),
            'channel' => $ticket->channel?->name ?? '-',
            'closed_reason' => $ticket->closed_reason,
            'has_ever_expired' => (bool) ($ticket->has_ever_expired ?? false),
            'completed_at' => $ticket->completed_at?->toIso8601String(),
            'created_at' => $ticket->created_at->toIso8601String(),
            'updated_at' => $ticket->updated_at->toIso8601String(),
        ], AutoCloseTickets::slaPayload($ticket), $this->profanityTicketProps($ticket));
    }

    private function resolveThreadTicketCount(Ticket $ticket): int
    {
        if ($ticket->source_app !== 'social_instagram') {
            return 1;
        }

        if ($ticket->instagram_thread_id !== null) {
            return Ticket::query()
                ->where('instagram_thread_id', $ticket->instagram_thread_id)
                ->count();
        }

        $rootId = $ticket->instagramRootId();
        if ($rootId === null) {
            return 1;
        }

        return Ticket::query()
            ->where('source_app', 'social_instagram')
            ->where(function ($q) use ($rootId): void {
                $q->where('ig_root_comment_id', $rootId)
                    ->orWhere('ig_comment_id', $rootId);
            })
            ->count();
    }
}
