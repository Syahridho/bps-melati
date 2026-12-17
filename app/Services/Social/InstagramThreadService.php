<?php

namespace App\Services\Social;

use App\Models\Ticket;
use App\Models\TicketResponse;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class InstagramThreadService
{
    public function __construct(private readonly InstagramReplyTargetResolver $resolver) {}

    /**
     * @return array{
     *     media_id: string|null,
     *     own_username: string|null,
     *     max_extra_tags: int,
     *     bubbles: list<array<string, mixed>>,
     *     related_tickets: list<array<string, mixed>>,
     *     last_official_reply: array<string, mixed>|null
     * }|null
     */
    public function forTicket(Ticket $ticket, string $routePrefix = 'dashboard.admin'): ?array
    {
        if ($ticket->socialPlatform() !== 'instagram') {
            return null;
        }

        $mediaId = (string) ($ticket->instagramMediaId() ?? '');
        $rootId = (string) ($ticket->instagramRootId() ?? '');
        if ($rootId === '' && $ticket->instagram_thread_id === null) {
            return null;
        }

        $matched = $this->threadTickets($ticket, $rootId);
        $threadResponses = $this->threadResponses($ticket, $matched);
        $byCommentId = $matched->keyBy(fn (Ticket $item): string => (string) ($item->ig_comment_id ?? $item->external_id ?? ''));
        $byUsername = $matched
            ->filter(fn (Ticket $item): bool => $item->instagramUsername() !== null)
            ->keyBy(fn (Ticket $item): string => mb_strtolower((string) $item->instagramUsername()));

        $currentReporter = mb_strtolower((string) ($ticket->instagramUsername() ?? ''));

        $bubbles = $matched
            ->map(function (Ticket $bubble) use ($ticket, $byCommentId, $threadResponses, $byUsername, $currentReporter, $routePrefix): array {
                $username = $bubble->instagramUsername();
                $normalizedUsername = $username !== null ? mb_strtolower($username) : '';
                $isOwn = $username !== null && $this->resolver->isOwnAccount($username);
                $isCurrentReporter = $normalizedUsername !== '' && $currentReporter !== '' && $normalizedUsername === $currentReporter;
                $isOtherParty = ! $isOwn && ! $isCurrentReporter;

                $replyTo = $this->resolveQuote($bubble, $byCommentId, $threadResponses);
                [$targetUsername, $targetTicketNumber, $targetTicketUrl] = $this->resolveTargetTicket(
                    (string) $bubble->content,
                    $ticket,
                    $byUsername,
                    $routePrefix
                );

                return [
                    'id' => $bubble->id,
                    'ticket_number' => $bubble->ticket_number,
                    'comment_id' => $bubble->ig_comment_id ?? $bubble->external_id,
                    'parent_id' => $bubble->ig_parent_id,
                    'username' => $username,
                    'content' => $bubble->content,
                    'created_at' => ($bubble->external_occurred_at ?? $bubble->created_at)?->toIso8601String(),
                    'is_own' => $isOwn,
                    'is_current' => $bubble->id === $ticket->id,
                    'is_current_reporter' => $isCurrentReporter,
                    'is_other_party' => $isOtherParty,
                    'target_username' => $targetUsername,
                    'target_ticket_number' => $targetTicketNumber,
                    'target_ticket_url' => $targetTicketUrl,
                    'ig_deleted_at' => $bubble->ig_deleted_at?->toIso8601String(),
                    'reply_to' => $replyTo,
                ];
            })
            ->values()
            ->all();

        $ticket->loadMissing(['parentTicket', 'childTickets']);
        $linkedTickets = collect();
        if ($ticket->parentTicket !== null) {
            $linkedTickets->push($ticket->parentTicket);
        }
        $linkedTickets = $linkedTickets->concat($ticket->childTickets);

        $relatedTickets = $matched
            ->concat($linkedTickets)
            ->filter(fn (Ticket $item): bool => $item->id !== $ticket->id)
            ->unique(fn (Ticket $item): string => $item->ticket_number)
            ->map(fn (Ticket $item): array => [
                'id' => $item->id,
                'ticket_number' => $item->ticket_number,
                'reporter_name' => $item->reporter_name,
                'username' => $item->instagramUsername(),
                'status' => $item->status,
                'url' => route("{$routePrefix}.incoming-reports.show", ['ticketNumber' => $item->ticket_number]),
            ])
            ->values()
            ->all();

        $lastOfficial = $threadResponses
            ->filter(fn (TicketResponse $r): bool => ! $r->is_internal && ! $r->is_system)
            ->sortByDesc(fn (TicketResponse $r): int => ($r->sent_at ?? $r->created_at)?->getTimestamp() ?? 0)
            ->first();

        $lastOfficialReply = $lastOfficial instanceof TicketResponse ? [
            'author' => $lastOfficial->source === 'instagram_direct'
                ? '@'.ltrim((string) ($lastOfficial->ig_username ?? config('services.meta.ig_username', 'Instagram')), '@')
                : ($lastOfficial->user?->name ?? 'Petugas'),
            'message_excerpt' => Str::limit(trim((string) $lastOfficial->message), 100),
            'sent_at' => ($lastOfficial->sent_at ?? $lastOfficial->created_at)?->toIso8601String(),
        ] : null;

        return [
            'media_id' => $mediaId !== '' ? $mediaId : null,
            'own_username' => config('services.meta.ig_username'),
            'max_extra_tags' => max(0, (int) config('social_reply.instagram.max_extra_tags', 3)),
            'bubbles' => $bubbles,
            'related_tickets' => $relatedTickets,
            'last_official_reply' => $lastOfficialReply,
        ];
    }

    /**
     * Muat seluruh TicketResponse dalam thread (termasuk yang dikirim dari tiket lain di thread yang sama)
     * plus catatan internal milik tiket yang sedang dibuka.
     *
     * @param  Collection<int, Ticket>|null  $threadTickets
     * @return Collection<int, TicketResponse>
     */
    public function threadResponses(Ticket $ticket, ?Collection $threadTickets = null): Collection
    {
        if ($ticket->socialPlatform() !== 'instagram') {
            return $ticket->responses;
        }

        $rootId = (string) ($ticket->instagramRootId() ?? '');
        $threadTickets ??= $this->threadTickets($ticket, $rootId);
        $ticketIds = $threadTickets->pluck('id')->push($ticket->id)->unique()->values()->all();

        return TicketResponse::query()
            ->with(['user', 'attachments', 'socialDelivery', 'deliveredResponse.user', 'deliveredResponse.socialDelivery', 'replyTo.user', 'replyToTicket', 'ticket'])
            ->where(function ($query) use ($ticket, $ticketIds): void {
                $query->where('ticket_id', $ticket->id)
                    ->orWhere(function ($sub) use ($ticket, $ticketIds): void {
                        $sub->where('is_internal', false)
                            ->where('is_system', false)
                            ->where(function ($inner) use ($ticket, $ticketIds): void {
                                if ($ticket->instagram_thread_id !== null) {
                                    $inner->where('instagram_thread_id', $ticket->instagram_thread_id);
                                }
                                $inner->orWhereIn('ticket_id', $ticketIds);
                            });
                    });
            })
            ->orderByRaw('COALESCE(sent_at, created_at) asc')
            ->orderBy('id')
            ->get();
    }

    /**
     * @return Collection<int, Ticket>
     */
    private function threadTickets(Ticket $ticket, string $rootId): Collection
    {
        return Ticket::query()
            ->where('source_app', 'social_instagram')
            ->where(function ($query) use ($ticket, $rootId): void {
                if ($ticket->instagram_thread_id !== null) {
                    $query->where('instagram_thread_id', $ticket->instagram_thread_id);
                }
                if ($rootId !== '') {
                    $query->orWhere('ig_root_comment_id', $rootId)
                        ->orWhere('ig_comment_id', $rootId);
                }
            })
            ->orderByRaw('COALESCE(external_occurred_at, created_at) asc')
            ->orderBy('id')
            ->limit(200)
            ->get();
    }

    /**
     * @param  Collection<string, Ticket>  $byCommentId
     * @param  Collection<int, TicketResponse>  $threadResponses
     * @return array<string, mixed>|null
     */
    private function resolveQuote(Ticket $bubble, Collection $byCommentId, Collection $threadResponses): ?array
    {
        $content = trim((string) $bubble->content);
        $bubbleAt = $bubble->external_occurred_at ?? $bubble->created_at;
        $ownUsername = ltrim(mb_strtolower(trim((string) config('services.meta.ig_username', ''))), '@');

        // Aturan Bug 2: jika diawali @mention, kutip komentar/tanggapan terakhir dari akun tersebut sebelum waktu ini.
        if (preg_match('/^@([A-Za-z0-9_.]+)/', $content, $matches) === 1 && $bubbleAt !== null) {
            $mentioned = mb_strtolower($matches[1]);
            $candidates = [];

            foreach ($byCommentId as $item) {
                if ($item->id === $bubble->id) {
                    continue;
                }
                $at = $item->external_occurred_at ?? $item->created_at;
                if ($at === null || $at->greaterThan($bubbleAt)) {
                    continue;
                }
                if (mb_strtolower((string) ($item->instagramUsername() ?? '')) === $mentioned) {
                    $candidates[] = [
                        'at' => $at->getTimestamp(),
                        'id' => $item->id,
                        'quote' => [
                            'kind' => 'ticket',
                            'id' => $item->id,
                            'author_name' => '@'.$item->instagramUsername(),
                            'excerpt' => Str::limit(trim((string) $item->content), 120),
                            'anchor_id' => 'timeline-ig-'.$item->id,
                        ],
                    ];
                }
            }

            foreach ($threadResponses as $resp) {
                if ($resp->is_internal || $resp->is_system) {
                    continue;
                }
                $at = $resp->sent_at ?? $resp->created_at;
                if ($at === null || $at->greaterThan($bubbleAt)) {
                    continue;
                }
                $authorHandle = ltrim(mb_strtolower((string) ($resp->ig_username ?? $ownUsername)), '@');
                if ($authorHandle !== '' && $authorHandle === $mentioned) {
                    $displayAuthor = $resp->ig_username
                        ? '@'.ltrim($resp->ig_username, '@')
                        : ($ownUsername !== '' ? '@'.$ownUsername : ($resp->user?->name ?? 'Petugas'));
                    $candidates[] = [
                        'at' => $at->getTimestamp(),
                        'id' => $resp->id,
                        'quote' => [
                            'kind' => 'response',
                            'id' => $resp->id,
                            'author_name' => $displayAuthor,
                            'excerpt' => Str::limit(trim((string) $resp->message), 120),
                            'anchor_id' => 'timeline-response-'.$resp->id,
                        ],
                    ];
                }
            }

            if ($candidates !== []) {
                usort($candidates, fn (array $a, array $b): int => $a['at'] <=> $b['at'] ?: $a['id'] <=> $b['id']);

                return $candidates[count($candidates) - 1]['quote'];
            }
        }

        // Top-level tidak mengutip dirinya sendiri.
        if (blank($bubble->ig_parent_id)) {
            return null;
        }

        $parentCommentId = trim((string) ($bubble->ig_parent_id ?? ''));
        $parentBubble = $parentCommentId !== '' ? $byCommentId->get($parentCommentId) : null;

        return $parentBubble instanceof Ticket ? [
            'kind' => 'ticket',
            'id' => $parentBubble->id,
            'author_name' => $parentBubble->instagramUsername() !== null
                ? '@'.$parentBubble->instagramUsername()
                : ($parentBubble->reporter_name ?? 'Pelapor'),
            'excerpt' => Str::limit(trim((string) $parentBubble->content), 120),
            'anchor_id' => 'timeline-ig-'.$parentBubble->id,
        ] : null;
    }

    /**
     * @param  Collection<string, Ticket>  $byUsername
     * @return array{0: string|null, 1: string|null, 2: string|null}
     */
    private function resolveTargetTicket(string $content, Ticket $currentTicket, Collection $byUsername, string $routePrefix): array
    {
        if (preg_match('/^@([A-Za-z0-9_.]+)/', trim($content), $matches) !== 1) {
            return [null, null, null];
        }

        $mentioned = mb_strtolower($matches[1]);
        $target = $byUsername->get($mentioned);
        if (! $target instanceof Ticket || $target->id === $currentTicket->id) {
            return [null, null, null];
        }

        return [
            $target->instagramUsername(),
            $target->ticket_number,
            route("{$routePrefix}.incoming-reports.show", ['ticketNumber' => $target->ticket_number]),
        ];
    }
}
