<?php

namespace App\Http\Controllers;

use App\Actions\AutoCloseTickets;
use App\Models\Setting;
use App\Models\Ticket;
use App\Models\User;
use App\Support\ProfanityFilter;
use App\Support\TicketResponsePayload;
use Illuminate\Support\Facades\Storage;

abstract class Controller
{
    /**
     * Properti keluaran teks tiket (judul/isi/catatan tandai) yang sudah disamarkan.
     *
     * Default selalu tampil tersensor. Teks asli hanya tersedia sebagai
     * prop terpisah (`*_original`) untuk pengguna petugas
     * (admin / operator / operator_tim). Database tidak pernah diubah.
     *
     * @return array{
     *     title: string|null,
     *     content: string|null,
     *     flag_note: string|null,
     *     title_original: string|null,
     *     content_original: string|null,
     *     flag_note_original: string|null,
     *     has_profanity: bool
     * }
     */
    protected function profanityTicketProps(Ticket $ticket): array
    {
        $filter = app(ProfanityFilter::class);
        $user = auth()->user();
        $isStaff = $user instanceof User
            && ($user->isAdmin() || $user->isOperator() || $user->isOperatorTim());

        $title = $ticket->title ?? '';
        $content = $ticket->content ?? '';
        $flagNote = $ticket->flag_note ?? '';
        $ratingComment = $ticket->rating_comment ?? '';

        return [
            'title' => $filter->censor($title),
            'content' => $filter->censor($content),
            'flag_note' => $filter->censor($flagNote),
            'rating_comment' => $filter->censor($ratingComment),
            'title_original' => $isStaff ? $title : null,
            'content_original' => $isStaff ? $content : null,
            'flag_note_original' => $isStaff ? $flagNote : null,
            'rating_comment_original' => $isStaff ? $ratingComment : null,
            'has_profanity' => $filter->contains($title)
                || $filter->contains($content)
                || $filter->contains($flagNote)
                || $filter->contains($ratingComment),
        ];
    }

    protected function ticketPayload(Ticket $ticket): array
    {
        $classificationDays = match ($ticket->classification) {
            'pengaduan' => (int) Setting::get('auto_close_pengaduan_days', '3'),
            'aspirasi' => (int) Setting::get('auto_close_aspirasi_days', '1'),
            'permintaan_informasi' => (int) Setting::get('auto_close_permintaan_informasi_days', '5'),
            default => 3,
        };

        $profanity = $this->profanityTicketProps($ticket);
        $filter = app(ProfanityFilter::class);
        $user = auth()->user();
        $isStaff = $user instanceof User
            && ($user->isAdmin() || $user->isOperator() || $user->isOperatorTim());

        $title = $ticket->title ?? '';
        $content = $ticket->content ?? '';
        $ratingComment = $ticket->rating_comment ?? '';

        $responsesPayload = $ticket->responses
            ->when(! $isStaff, fn ($collection) => $collection->reject(fn ($response): bool => (bool) $response->is_internal))
            ->map(
                fn ($response) => TicketResponsePayload::from($response, $ticket, $filter, $isStaff)
            )
            ->values()
            ->all();

        $hasAnyProfanity = $filter->contains($title)
            || $filter->contains($content)
            || $filter->contains($ratingComment)
            || collect($responsesPayload)->contains('has_profanity', true);

        $routePrefix = $user instanceof User
            ? ($user->isAdmin() ? 'dashboard.admin' : ($user->isOperatorTim() ? 'dashboard.operator-tim' : 'dashboard.operator'))
            : 'dashboard.operator';

        $ticket->loadMissing(['parentTicket', 'childTickets']);

        $dmWindowExpiresAt = $ticket->dm_window_expires_at
            ?? ($ticket->last_inbound_dm_at ? Ticket::computeDmWindowExpiresAt($ticket->last_inbound_dm_at) : null);

        $creationReason = $ticket->responses
            ->first(fn ($r): bool => (bool) $r->is_system && str_starts_with((string) $r->message, 'Tiket baru dibuat:'))
            ?->message;

        return array_merge([
            'id' => $ticket->id,
            'ticket_number' => $ticket->ticket_number,
            'period' => $ticket->period,
            'sequence' => $ticket->sequence,
            'classification' => $ticket->classification,
            'service_type' => $ticket->service_type,
            'satuan_tugas' => $ticket->satuan_tugas,
            'reporter_name' => $ticket->reporter_name,
            'reporter_email' => $ticket->reporter_email,
            'reporter_wa' => $ticket->reporter_wa,
            'status' => $ticket->status,
            'version' => $ticket->version,
            'is_read' => $ticket->is_read,
            'source_app' => $ticket->source_app,
            'channel_type' => $ticket->channel_type ?? 'comment',
            'sender_igsid' => $ticket->sender_igsid,
            'last_inbound_dm_at' => $ticket->last_inbound_dm_at?->toIso8601String(),
            'dm_window_expires_at' => $dmWindowExpiresAt?->toIso8601String(),
            'creation_reason' => $creationReason,
            'parent_ticket' => $ticket->parentTicket ? [
                'id' => $ticket->parentTicket->id,
                'ticket_number' => $ticket->parentTicket->ticket_number,
                'status' => $ticket->parentTicket->status,
                'url' => route("{$routePrefix}.incoming-reports.show", ['ticketNumber' => $ticket->parentTicket->ticket_number]),
            ] : null,
            'child_tickets' => $ticket->childTickets->map(fn (Ticket $child): array => [
                'id' => $child->id,
                'ticket_number' => $child->ticket_number,
                'status' => $child->status,
                'url' => route("{$routePrefix}.incoming-reports.show", ['ticketNumber' => $child->ticket_number]),
            ])->values()->all(),
            'channel' => $ticket->channel?->name ?? '-',
            'external_permalink' => $ticket->external_permalink,
            'created_by_name' => $ticket->creator?->name,
            'assigned_to' => $ticket->assigned_to,
            'assigned_to_name' => $ticket->assignedTo?->name,
            'assigned_at' => $ticket->assigned_at?->toIso8601String(),
            'assignment_mode' => $ticket->assignment_mode,
            'is_orphaned' => $ticket->isOrphaned(),
            'completed_at' => $ticket->completed_at?->toIso8601String(),
            'first_completed_at' => $ticket->first_completed_at?->toIso8601String(),
            'last_reopened_at' => $ticket->last_reopened_at?->toIso8601String(),
            'reopen_count' => (int) ($ticket->reopen_count ?? 0),
            'has_been_completed' => (bool) $ticket->has_been_completed,
            'closed_reason' => $ticket->closed_reason,
            ...AutoCloseTickets::slaPayload($ticket),
            'rating' => $ticket->rating,
            'rating_comment' => $ticket->rating_comment,
            'rated_at' => $ticket->rated_at?->toIso8601String(),
            'rating_source' => $ticket->rating_source,
            'is_pengawasan' => (bool) $ticket->is_pengawasan,
            'pengawasan_at' => $ticket->pengawasan_at?->toIso8601String(),
            'pengawasan_by_name' => $ticket->pengawasanBy?->name,
            'is_flagged' => (bool) $ticket->is_flagged,
            'flagged_at' => $ticket->flagged_at?->toIso8601String(),
            'flagged_by_name' => $ticket->flaggedBy?->name,
            'flag_note' => $ticket->flag_note,
            'kadar_pengawasan_days' => (int) Setting::get('kadar_pengawasan_hari', '30'),
            'classification_default_days' => $classificationDays,
            'auto_close_at' => AutoCloseTickets::deadlineFor($ticket)?->toIso8601String(),
            'created_at' => $ticket->created_at->toIso8601String(),
            'updated_at' => $ticket->updated_at->toIso8601String(),
            'attachments' => $ticket->attachments->map(fn ($attachment) => [
                'id' => $attachment->id,
                'original_name' => $attachment->original_name,
                'mime_type' => $attachment->mime_type,
                'size' => $attachment->size,
                'url' => Storage::url($attachment->path),
            ]),
            'responses' => $responsesPayload,
            'status_histories' => $ticket->statusHistories()
                ->get()
                ->map(fn ($history): array => [
                    'id' => $history->id,
                    'from_status' => $history->from_status,
                    'to_status' => $history->to_status,
                    'reason' => $history->reason,
                    'trigger_author' => $history->trigger_author,
                    'occurred_at' => $history->created_at?->toIso8601String(),
                ])
                ->values()
                ->all(),
            'has_any_profanity' => $hasAnyProfanity,
        ], $profanity);
    }
}
