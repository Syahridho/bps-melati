<?php

namespace App\Services\Social;

use App\Models\InstagramThread;
use App\Models\Ticket;
use App\Models\TicketResponse;
use App\Support\WibDate;
use Illuminate\Support\Carbon;

class InstagramReplyQuoteResolver
{
    /**
     * Selesaikan target kutipan (reply_to_id, reply_to_ticket_id) sesuai aturan Bug 2:
     * 1. Jika diawali @mention, kutip komentar/tanggapan TERAKHIR dari akun yang di-mention
     *    yang waktunya sebelum komentar ini dalam thread yang sama.
     * 2. Jika tidak ada mention atau akun itu belum pernah berkomentar, kutip top-level thread.
     *
     * @return array{reply_to_id: int|null, reply_to_ticket_id: int|null}
     */
    public function resolveForMessage(
        InstagramThread $thread,
        string $text,
        Carbon $occurredAt,
        ?int $excludeTicketId = null,
        ?int $excludeResponseId = null,
    ): array {
        $ownUsername = ltrim(mb_strtolower(trim((string) ($thread->own_username ?? config('services.meta.ig_username', '')))), '@');

        $threadTickets = Ticket::query()
            ->where('source_app', 'social_instagram')
            ->where(function ($q) use ($thread): void {
                $q->where('instagram_thread_id', $thread->id)
                    ->orWhere('ig_root_comment_id', $thread->top_level_comment_id)
                    ->orWhere('ig_comment_id', $thread->top_level_comment_id);
            })
            ->get();

        $topLevelTicket = $threadTickets->firstWhere('ig_comment_id', $thread->top_level_comment_id);

        $threadResponses = TicketResponse::query()
            ->where('is_internal', false)
            ->where('is_system', false)
            ->where(function ($q) use ($thread, $threadTickets): void {
                $q->where('instagram_thread_id', $thread->id);
                if ($threadTickets->isNotEmpty()) {
                    $q->orWhereIn('ticket_id', $threadTickets->pluck('id')->all());
                }
            })
            ->get();

        // Kumpulkan seluruh entri kronologis sebelum $occurredAt.
        $candidates = [];
        foreach ($threadTickets as $t) {
            if ($excludeTicketId !== null && $t->id === $excludeTicketId) {
                continue;
            }
            $at = $t->external_occurred_at ?? $t->created_at;
            if ($at === null || $at->greaterThan($occurredAt)) {
                continue;
            }
            if ($at->equalTo($occurredAt) && $excludeTicketId !== null && $t->id >= $excludeTicketId) {
                continue;
            }
            $author = ltrim(mb_strtolower((string) ($t->instagramUsername() ?? '')), '@');
            if ($author === '') {
                continue;
            }
            $candidates[] = [
                'kind' => 'ticket',
                'id' => $t->id,
                'author' => $author,
                'at' => $at->getTimestamp(),
            ];
        }

        foreach ($threadResponses as $r) {
            if ($excludeResponseId !== null && $r->id === $excludeResponseId) {
                continue;
            }
            $at = $r->sent_at ?? $r->created_at;
            if ($at === null || $at->greaterThan($occurredAt)) {
                continue;
            }
            if ($at->equalTo($occurredAt) && $excludeResponseId !== null && $r->id >= $excludeResponseId) {
                continue;
            }
            $author = ltrim(mb_strtolower((string) ($r->ig_username ?? $ownUsername)), '@');
            if ($author === '') {
                continue;
            }
            $candidates[] = [
                'kind' => 'response',
                'id' => $r->id,
                'author' => $author,
                'at' => $at->getTimestamp(),
            ];
        }

        usort($candidates, fn (array $a, array $b): int => $a['at'] <=> $b['at'] ?: $a['id'] <=> $b['id']);

        if (preg_match('/^@([A-Za-z0-9_.]+)/', trim($text), $matches) === 1) {
            $mentioned = ltrim(mb_strtolower($matches[1]), '@');
            for ($i = count($candidates) - 1; $i >= 0; $i--) {
                if ($candidates[$i]['author'] === $mentioned) {
                    return $candidates[$i]['kind'] === 'response'
                        ? ['reply_to_id' => $candidates[$i]['id'], 'reply_to_ticket_id' => null]
                        : ['reply_to_id' => null, 'reply_to_ticket_id' => $candidates[$i]['id']];
                }
            }
        }

        // Aturan 2: tidak ada mention atau akun belum pernah berkomentar -> kutip top-level thread.
        if ($topLevelTicket !== null && ($excludeTicketId === null || $topLevelTicket->id !== $excludeTicketId)) {
            return ['reply_to_id' => null, 'reply_to_ticket_id' => $topLevelTicket->id];
        }

        return ['reply_to_id' => null, 'reply_to_ticket_id' => null];
    }

    /**
     * Hitung ulang kutipan untuk seluruh item dalam satu thread (idempoten).
     */
    public function reindexThread(InstagramThread $thread): void
    {
        $threadTickets = Ticket::query()
            ->where('source_app', 'social_instagram')
            ->where(function ($q) use ($thread): void {
                $q->where('instagram_thread_id', $thread->id)
                    ->orWhere('ig_root_comment_id', $thread->top_level_comment_id)
                    ->orWhere('ig_comment_id', $thread->top_level_comment_id);
            })
            ->get();

        $topLevelTicketId = $threadTickets->firstWhere('ig_comment_id', $thread->top_level_comment_id)?->id;

        foreach ($threadTickets as $ticket) {
            if ($ticket->instagram_thread_id !== $thread->id) {
                $ticket->forceFill(['instagram_thread_id' => $thread->id])->saveQuietly();
            }

            // Hanya komentar anak (bukan top-level) yang punya kutipan; top-level tidak mengutip dirinya sendiri.
            if ((string) $ticket->ig_comment_id === $thread->top_level_comment_id) {
                continue;
            }
        }

        $responses = TicketResponse::query()
            ->where('is_internal', false)
            ->where('is_system', false)
            ->where(function ($q) use ($thread, $threadTickets): void {
                $q->where('instagram_thread_id', $thread->id);
                if ($threadTickets->isNotEmpty()) {
                    $q->orWhereIn('ticket_id', $threadTickets->pluck('id')->all());
                }
            })
            ->get();

        foreach ($responses as $response) {
            if ($response->instagram_thread_id !== $thread->id) {
                $response->forceFill(['instagram_thread_id' => $thread->id])->saveQuietly();
            }

            // Aturan 3: pertahankan reply_to yang dipilih operator di Melati jika sudah ada.
            if ($response->source !== 'instagram_direct' && $response->user_id !== null && ($response->reply_to_id !== null || $response->reply_to_ticket_id !== null)) {
                continue;
            }

            $at = $response->sent_at ?? $response->created_at ?? now();
            $resolved = $this->resolveForMessage(
                $thread,
                (string) $response->message,
                WibDate::parse($at),
                excludeResponseId: $response->id,
            );

            if ($resolved['reply_to_id'] === null && $resolved['reply_to_ticket_id'] === null && $topLevelTicketId !== null) {
                $resolved['reply_to_ticket_id'] = $topLevelTicketId;
            }

            $response->forceFill([
                'reply_to_id' => $resolved['reply_to_id'],
                'reply_to_ticket_id' => $resolved['reply_to_ticket_id'],
            ])->saveQuietly();
        }
    }
}
