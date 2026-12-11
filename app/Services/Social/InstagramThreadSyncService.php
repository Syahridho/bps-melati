<?php

namespace App\Services\Social;

use App\Enums\EmailStatus;
use App\Events\InboxUpdated;
use App\Events\TicketUpdated;
use App\Models\Channel;
use App\Models\InstagramThread;
use App\Models\SocialReplyDelivery;
use App\Models\Ticket;
use App\Models\TicketResponse;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\TicketAssignmentService;
use App\Services\TicketCacheInvalidator;
use App\Services\TicketLifecycleService;
use App\Support\SafeBroadcast;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class InstagramThreadSyncService
{
    public function __construct(
        private readonly InstagramCommentFetcher $fetcher,
        private readonly InstagramReplyTargetResolver $resolver,
        private readonly InstagramReplyQuoteResolver $quoteResolver,
        private readonly TicketAssignmentService $assignmentService,
    ) {}

    /**
     * Lampirkan komentar balasan Instagram ke tiket akar sebagai `balasan_pelapor`.
     * Tidak pernah membuat tiket baru untuk balasan.
     *
     * @throws LockTimeoutException
     */
    public function attachReplyToRoot(Channel $channel, NormalizedSocialComment $comment, bool $isBackfill = false): ?TicketResponse
    {
        $rootId = trim((string) ($comment->parentCommentId ?? ''));
        if ($rootId === '') {
            return null;
        }

        $lock = Cache::lock("ig_thread:{$channel->id}:{$rootId}", 15);

        return $lock->block(5, function () use ($channel, $comment, $rootId, $isBackfill): ?TicketResponse {
            if (
                TicketResponse::query()->where('ig_comment_id', $comment->externalId)->exists()
                || Ticket::withTrashed()->where('ig_comment_id', $comment->externalId)->exists()
            ) {
                return null;
            }

            $rootTicket = Ticket::query()
                ->where('source_app', 'social_instagram')
                ->where('ig_comment_id', $rootId)
                ->first();

            if ($rootTicket === null) {
                $rootTicket = $this->createRootFromGraph($channel, $rootId, $comment->externalParentId, $isBackfill);
                if ($rootTicket === null) {
                    // Kasus (b): komentar induk dihapus/tidak dapat diakses di IG.
                    // Jangan buat placeholder tanpa penanda; catat peringatan dan lewati.
                    Log::warning('[IG-INGEST] Komentar induk dihapus/tidak tersedia di Instagram, balasan dilewati.', [
                        'root_comment_id' => $rootId,
                        'reply_comment_id' => $comment->externalId,
                    ]);

                    return null;
                }
            }

            $ownUsername = ltrim((string) config('services.meta.ig_username', ''), '@') ?: null;
            $thread = InstagramThread::query()->firstOrCreate(
                ['top_level_comment_id' => $rootId],
                [
                    'media_id' => $comment->externalParentId ?? $rootTicket->instagramMediaId(),
                    'own_username' => $ownUsername,
                ]
            );

            if ($rootTicket->instagram_thread_id !== $thread->id) {
                $rootTicket->forceFill(['instagram_thread_id' => $thread->id])->saveQuietly();
            }

            $username = $comment->externalAuthorHandle !== null
                ? ltrim(trim($comment->externalAuthorHandle), '@')
                : null;

            $createdResponse = null;
            DB::transaction(function () use ($thread, $rootTicket, $rootId, $comment, $username, $isBackfill, &$createdResponse): void {
                $createdResponse = $this->createReporterReplyResponse(
                    $thread,
                    $rootTicket,
                    $rootId,
                    $comment->externalId,
                    $rootId,
                    $username,
                    $comment->content,
                    $comment->occurredAt,
                    $isBackfill,
                );
            });

            if ($createdResponse !== null && ! $isBackfill) {
                $this->dispatchReporterReplySideEffects($rootTicket, $createdResponse, $username);
            }

            return $createdResponse;
        });
    }

    /**
     * Sinkronkan seluruh thread komentar Instagram untuk semua tiket terbuka.
     *
     * @return array{threads_synced: int, fetched: int, own_synced: int, other_synced: int, deleted: int}
     */
    public function syncOpenThreads(int $limit = 50): array
    {
        $summary = [
            'threads_synced' => 0,
            'fetched' => 0,
            'own_synced' => 0,
            'other_synced' => 0,
            'deleted' => 0,
        ];

        $tickets = Ticket::query()
            ->where('source_app', 'social_instagram')
            ->where('status', '!=', 'ditutup')
            ->where(function ($query): void {
                $query->where('status', '!=', 'selesai')
                    ->orWhere('completed_at', '>=', now()->subDays(30));
            })
            ->whereNotNull('ig_comment_id')
            ->latest('updated_at')
            ->limit($limit * 2)
            ->get();

        $seenRoots = [];
        foreach ($tickets as $ticket) {
            if (count($seenRoots) >= $limit) {
                break;
            }

            $rootId = $this->resolveTopLevelCommentId($ticket);
            if ($rootId === null || isset($seenRoots[$rootId])) {
                continue;
            }
            $seenRoots[$rootId] = true;

            try {
                $result = $this->syncTicketThread($ticket);
                if ($result['ok']) {
                    $summary['threads_synced']++;
                    $summary['fetched'] += $result['fetched'];
                    $summary['own_synced'] += $result['own_synced'];
                    $summary['other_synced'] += $result['other_synced'];
                    $summary['deleted'] += $result['deleted'];
                }
            } catch (\Throwable $e) {
                Log::warning('Gagal menyinkronkan thread Instagram.', [
                    'ticket_id' => $ticket->id,
                    'ticket_number' => $ticket->ticket_number,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $summary;
    }

    /**
     * Sinkronkan satu thread Instagram (selalu via top_level_comment_id + pagination).
     *
     * @return array{ok: bool, locked: bool, fetched: int, own_synced: int, other_synced: int, deleted: int}
     *
     * @throws LockTimeoutException
     */
    public function syncTicketThread(Ticket $ticket, ?User $actor = null): array
    {
        if ($ticket->socialPlatform() !== 'instagram') {
            return ['ok' => false, 'locked' => false, 'fetched' => 0, 'own_synced' => 0, 'other_synced' => 0, 'deleted' => 0];
        }

        $rootId = $this->resolveTopLevelCommentId($ticket);
        if ($rootId === null) {
            return ['ok' => false, 'locked' => false, 'fetched' => 0, 'own_synced' => 0, 'other_synced' => 0, 'deleted' => 0];
        }

        $lock = Cache::lock("ig_thread_sync:{$rootId}", 30);

        return $lock->block(5, function () use ($ticket, $rootId, $actor): array {
            $fetched = $this->fetcher->fetchThread($rootId);
            Log::info('[IG-THREAD-SYNC] Hasil fetchThread Graph API.', [
                'ticket_number' => $ticket->ticket_number,
                'called_root_id' => $rootId,
                'ok' => $fetched['ok'],
                'root_deleted' => $fetched['root_deleted'],
                'replies_count' => count($fetched['replies']),
            ]);

            if (! $fetched['ok']) {
                return ['ok' => false, 'locked' => false, 'fetched' => 0, 'own_synced' => 0, 'other_synced' => 0, 'deleted' => 0];
            }

            $ownUsername = ltrim((string) config('services.meta.ig_username', ''), '@') ?: null;
            $thread = InstagramThread::query()->firstOrCreate(
                ['top_level_comment_id' => $rootId],
                [
                    'media_id' => $ticket->instagramMediaId(),
                    'own_username' => $ownUsername,
                ]
            );

            $rootTicket = Ticket::query()
                ->where('source_app', 'social_instagram')
                ->where('ig_comment_id', $rootId)
                ->first() ?? $ticket;

            if ($ticket->instagram_thread_id !== $thread->id) {
                $ticket->forceFill(['instagram_thread_id' => $thread->id])->saveQuietly();
            }
            if ($rootTicket->instagram_thread_id !== $thread->id) {
                $rootTicket->forceFill(['instagram_thread_id' => $thread->id])->saveQuietly();
            }

            if ($fetched['root_deleted']) {
                $deleted = $this->markAllDeleted($thread, $rootId);
                $thread->forceFill(['last_synced_at' => now()])->saveQuietly();

                return ['ok' => true, 'locked' => false, 'fetched' => 0, 'own_synced' => 0, 'other_synced' => 0, 'deleted' => $deleted];
            }

            $replies = $fetched['replies'];
            usort($replies, fn (array $a, array $b): int => strcmp((string) ($a['timestamp'] ?? ''), (string) ($b['timestamp'] ?? '')));

            $newReporterResponses = [];
            $stats = DB::transaction(function () use ($thread, $rootTicket, $rootId, $replies, $actor, &$newReporterResponses): array {
                $ownSynced = 0;
                $otherSynced = 0;
                $liveCommentIds = [$rootId];

                if ($rootTicket->ig_deleted_at !== null) {
                    $rootTicket->forceFill(['ig_deleted_at' => null])->saveQuietly();
                }

                foreach ($replies as $item) {
                    $commentId = trim((string) ($item['id'] ?? ''));
                    $text = trim((string) ($item['text'] ?? ''));
                    if ($commentId === '' || $text === '') {
                        continue;
                    }

                    $liveCommentIds[] = $commentId;
                    $username = isset($item['username']) ? ltrim(trim((string) $item['username']), '@') : null;
                    $parentId = trim((string) ($item['parent_id'] ?? $rootId)) ?: $rootId;
                    $occurredAt = $this->parseTimestamp($item['timestamp'] ?? null);

                    if ($username !== null && $this->resolver->isOwnAccount($username)) {
                        $synced = $this->syncOwnReply($thread, $rootTicket, $rootId, $commentId, $parentId, $username, $text, $occurredAt);
                        if ($synced) {
                            $ownSynced++;
                        }
                    } else {
                        $created = $this->createReporterReplyResponse($thread, $rootTicket, $rootId, $commentId, $parentId, $username, $text, $occurredAt);
                        if ($created !== null) {
                            $otherSynced++;
                            $newReporterResponses[] = [$created, $username];
                        }
                    }
                }

                $this->quoteResolver->reindexThread($thread);
                $this->evaluatePerTicketStatus($thread, $actor);
                $deleted = $this->markMissingDeleted($thread, $rootId, $liveCommentIds);

                $thread->forceFill([
                    'media_id' => $thread->media_id ?? $rootTicket->instagramMediaId(),
                    'last_synced_at' => now(),
                ])->saveQuietly();

                return [
                    'own_synced' => $ownSynced,
                    'other_synced' => $otherSynced,
                    'deleted' => $deleted,
                ];
            });

            foreach ($newReporterResponses as [$resp, $username]) {
                $this->dispatchReporterReplySideEffects($rootTicket, $resp, $username);
            }

            foreach ($thread->tickets()->get() as $threadTicket) {
                app(TicketCacheInvalidator::class)->invalidateTicket($threadTicket);
            }

            return [
                'ok' => true,
                'locked' => false,
                'fetched' => count($replies),
                'own_synced' => $stats['own_synced'],
                'other_synced' => $stats['other_synced'],
                'deleted' => $stats['deleted'],
            ];
        });
    }

    /**
     * Pastikan pemanggilan Graph API selalu memakai top-level comment ID.
     */
    public function resolveTopLevelCommentId(Ticket $ticket): ?string
    {
        $root = trim((string) ($ticket->ig_root_comment_id ?? ''));
        $parent = trim((string) ($ticket->ig_parent_id ?? ''));
        $commentId = trim((string) ($ticket->ig_comment_id ?? $ticket->external_id ?? ''));

        if ($parent !== '') {
            if ($root === '' || $root === $commentId) {
                $ticket->forceFill(['ig_root_comment_id' => $parent])->saveQuietly();
            }

            return $parent;
        }

        if ($root !== '' && $root !== $commentId) {
            return $root;
        }

        if ($commentId === '') {
            return null;
        }

        $meta = $this->fetcher->fetchComment($commentId);
        $fetchedParent = is_array($meta) ? trim((string) ($meta['parent_id'] ?? '')) : '';
        if ($fetchedParent !== '' && $fetchedParent !== $commentId) {
            $ticket->forceFill([
                'ig_parent_id' => $fetchedParent,
                'ig_root_comment_id' => $fetchedParent,
            ])->saveQuietly();

            return $fetchedParent;
        }

        return $root !== '' ? $root : $commentId;
    }

    private function createRootFromGraph(Channel $channel, string $rootId, ?string $mediaId, bool $isBackfill): ?Ticket
    {
        $data = $this->fetcher->fetchComment($rootId);
        if (! is_array($data)) {
            return null;
        }

        $content = trim((string) ($data['text'] ?? ''));
        if ($content === '') {
            return null;
        }

        $rules = app(RuleRepository::class)->rules();
        $result = app(CommentClassifier::class)->classify($content, $rules);
        $classification = (string) ($result['jenis'] ?? config('services.social_import.default_classification', 'permintaan_informasi'));
        $username = isset($data['username']) ? ltrim(trim((string) $data['username']), '@') : null;
        $occurredAt = $this->parseTimestamp($data['timestamp'] ?? null);
        $period = $isBackfill ? $occurredAt->format('Y-m') : now()->format('Y-m');
        $generated = Ticket::generateTicketNumber($classification, $period);

        $thread = InstagramThread::query()->firstOrCreate(
            ['top_level_comment_id' => $rootId],
            [
                'media_id' => $mediaId,
                'own_username' => ltrim((string) config('services.meta.ig_username', ''), '@') ?: null,
            ]
        );

        try {
            $ticket = $this->assignmentService->createTicket([
                'ticket_number' => $generated['ticket_number'],
                'period' => $period,
                'sequence' => $generated['sequence'],
                'classification' => $classification,
                'title' => Str::limit($content, 100),
                'channel_id' => $channel->id,
                'reporter_name' => $username,
                'content' => $content,
                'access_code' => Str::random(32),
                'status' => 'baru',
                'is_read' => false,
                'source_app' => 'social_instagram',
                'is_backfill' => $isBackfill,
                'external_id' => $rootId,
                'external_parent_id' => $mediaId,
                'media_id' => $mediaId,
                'external_occurred_at' => $occurredAt,
                'external_author_handle' => $username,
                'ig_comment_id' => $rootId,
                'ig_parent_id' => null,
                'ig_root_comment_id' => $rootId,
                'instagram_thread_id' => $thread->id,
                'ig_username' => $username,
            ], 'Ditugaskan otomatis (Root Thread Instagram)');

            return $ticket;
        } catch (QueryException $e) {
            if ($this->isUniqueViolation($e)) {
                return Ticket::query()->where('ig_comment_id', $rootId)->first();
            }

            throw $e;
        }
    }

    private function syncOwnReply(
        InstagramThread $thread,
        Ticket $rootTicket,
        string $rootId,
        string $commentId,
        string $parentId,
        string $username,
        string $text,
        Carbon $occurredAt,
    ): bool {
        $existingResponse = TicketResponse::query()
            ->where('ig_comment_id', $commentId)
            ->first();
        if ($existingResponse !== null) {
            $updates = [];
            if ($existingResponse->instagram_thread_id !== $thread->id) {
                $updates['instagram_thread_id'] = $thread->id;
            }
            if ($existingResponse->ig_deleted_at !== null) {
                $updates['ig_deleted_at'] = null;
            }
            if ($updates !== []) {
                $existingResponse->forceFill($updates)->saveQuietly();
            }

            return false;
        }

        $delivery = SocialReplyDelivery::query()
            ->where('platform', 'instagram')
            ->where(function ($query) use ($commentId): void {
                $query->where('platform_reply_id', $commentId)
                    ->orWhere('ig_reply_id', $commentId);
            })
            ->first();
        if ($delivery !== null) {
            $linked = $delivery->ticketResponse;
            if ($linked !== null) {
                $linked->forceFill([
                    'instagram_thread_id' => $thread->id,
                    'ig_comment_id' => $linked->ig_comment_id ?? $commentId,
                    'ig_parent_comment_id' => $linked->ig_parent_comment_id ?? $parentId,
                    'ig_username' => $linked->ig_username ?? $username,
                ])->saveQuietly();
            }

            return false;
        }

        $transientMatch = $this->findTransientMelatiMatch($thread, $rootTicket, $text, $occurredAt);
        if ($transientMatch !== null) {
            $transientMatch->forceFill([
                'instagram_thread_id' => $thread->id,
                'ig_comment_id' => $commentId,
                'ig_parent_comment_id' => $parentId,
                'ig_username' => $username,
            ])->saveQuietly();

            return false;
        }

        $hasResponAwal = $rootTicket->responses()
            ->where('is_internal', false)
            ->whereIn('type', ['respon_awal', 'respon_substantif'])
            ->exists();

        $resolved = $this->quoteResolver->resolveForMessage($thread, $text, $occurredAt);

        try {
            $response = TicketResponse::create([
                'ticket_id' => $rootTicket->id,
                'instagram_thread_id' => $thread->id,
                'user_id' => null,
                'type' => $hasResponAwal ? 'respon_substantif' : 'respon_awal',
                'is_internal' => false,
                'is_system' => false,
                'message' => $text,
                'reply_to_id' => $resolved['reply_to_id'],
                'reply_to_ticket_id' => $resolved['reply_to_ticket_id'],
                'ig_comment_id' => $commentId,
                'ig_parent_comment_id' => $parentId,
                'ig_username' => $username,
                'source' => 'instagram_direct',
                'email_status' => EmailStatus::Skipped,
                'sent_at' => $occurredAt,
            ]);

            $response->forceFill([
                'created_at' => $occurredAt,
                'updated_at' => $occurredAt,
            ])->saveQuietly();
        } catch (QueryException $e) {
            if ($this->isUniqueViolation($e)) {
                return false;
            }

            throw $e;
        }

        return true;
    }

    /**
     * Simpan balasan pelapor/user lain sebagai TicketResponse (`balasan_pelapor`) di tiket akar.
     * TIDAK pernah membuat tiket baru.
     */
    private function createReporterReplyResponse(
        InstagramThread $thread,
        Ticket $rootTicket,
        string $rootId,
        string $commentId,
        string $parentId,
        ?string $username,
        string $text,
        Carbon $occurredAt,
        bool $isBackfill = false,
    ): ?TicketResponse {
        $existingResponse = TicketResponse::query()
            ->where('ig_comment_id', $commentId)
            ->first();
        if ($existingResponse !== null) {
            if ($existingResponse->ig_deleted_at !== null) {
                $existingResponse->forceFill(['ig_deleted_at' => null])->saveQuietly();
            }

            return null;
        }

        // Jika komentar ini sudah ada sebagai tiket (mis. tiket akar sendiri atau tiket lama sebelum merge),
        // jangan buat TicketResponse duplikat.
        $existingTicket = Ticket::withTrashed()
            ->where('ig_comment_id', $commentId)
            ->first();
        if ($existingTicket !== null) {
            if ($existingTicket->instagram_thread_id !== $thread->id) {
                $existingTicket->forceFill(['instagram_thread_id' => $thread->id])->saveQuietly();
            }
            if ($existingTicket->ig_deleted_at !== null) {
                $existingTicket->forceFill(['ig_deleted_at' => null])->saveQuietly();
            }

            return null;
        }

        $resolved = $this->quoteResolver->resolveForMessage($thread, $text, $occurredAt);

        try {
            $response = TicketResponse::create([
                'ticket_id' => $rootTicket->id,
                'instagram_thread_id' => $thread->id,
                'user_id' => null,
                'type' => 'balasan_pelapor',
                'is_internal' => false,
                'is_system' => false,
                'message' => $text,
                'reply_to_id' => $resolved['reply_to_id'],
                'reply_to_ticket_id' => $resolved['reply_to_ticket_id'],
                'ig_comment_id' => $commentId,
                'ig_parent_comment_id' => $parentId,
                'ig_username' => $username,
                'email_status' => EmailStatus::Skipped,
                'sent_at' => $occurredAt,
            ]);

            $response->forceFill([
                'created_at' => $occurredAt,
                'updated_at' => $occurredAt,
            ])->saveQuietly();
        } catch (QueryException $e) {
            if ($this->isUniqueViolation($e)) {
                return null;
            }

            throw $e;
        }

        if (! $isBackfill) {
            $rootHandle = ltrim(mb_strtolower((string) $rootTicket->instagramUsername()), '@');
            $senderHandle = ltrim(mb_strtolower((string) $username), '@');
            $isOtherParty = $senderHandle !== '' && $rootHandle !== '' && $senderHandle !== $rootHandle;

            $freshRoot = $rootTicket->fresh();
            if ($freshRoot !== null && $freshRoot->status === 'selesai') {
                app(TicketLifecycleService::class)->reopenFromInboundMessage(
                    $freshRoot,
                    $response,
                    $occurredAt,
                    $username !== null && $username !== '' ? '@'.$username : null,
                    $commentId,
                    $isOtherParty,
                );
            } else {
                $lockedRoot = Ticket::query()->whereKey($rootTicket->id)->lockForUpdate()->first();
                if ($lockedRoot !== null) {
                    $lockedRoot->update(['is_read' => false]);
                    $lockedRoot->touch();
                }
            }
        }

        return $response;
    }

    private function dispatchReporterReplySideEffects(Ticket $rootTicket, TicketResponse $response, ?string $username): void
    {
        DB::afterCommit(function () use ($rootTicket, $response, $username): void {
            $fresh = $rootTicket->fresh() ?? $rootTicket;
            app(TicketCacheInvalidator::class)->invalidateTicket($fresh);

            $context = [
                'ticket_id' => $fresh->id,
                'ticket_number' => $fresh->ticket_number,
                'response_id' => $response->id,
            ];

            SafeBroadcast::send('TicketUpdated', fn () => TicketUpdated::dispatch($fresh, $response), $context);
            SafeBroadcast::send('InboxUpdated', fn () => InboxUpdated::dispatch($fresh, $username ? '@'.$username : 'Pelapor'), $context);
        });
    }

    private function evaluatePerTicketStatus(InstagramThread $thread, ?User $actor): void
    {
        $tickets = $thread->tickets()->get();
        if ($tickets->isEmpty()) {
            return;
        }

        $responses = TicketResponse::query()
            ->where('instagram_thread_id', $thread->id)
            ->where('is_internal', false)
            ->where('is_system', false)
            ->where('type', '!=', 'balasan_pelapor')
            ->orderByRaw('COALESCE(sent_at, created_at) asc')
            ->get();

        if ($responses->isEmpty()) {
            return;
        }

        foreach ($tickets as $ticket) {
            $reporter = ltrim(mb_strtolower((string) ($ticket->instagramUsername() ?? '')), '@');
            if ($reporter === '') {
                continue;
            }

            $latestReporterAt = $tickets
                ->filter(fn (Ticket $t): bool => ltrim(mb_strtolower((string) ($t->instagramUsername() ?? '')), '@') === $reporter)
                ->map(fn (Ticket $t) => $t->external_occurred_at ?? $t->created_at)
                ->filter()
                ->sortByDesc(fn (Carbon $d): int => $d->getTimestamp())
                ->first();

            $relevantResponse = null;
            foreach ($responses as $response) {
                $responseAt = $response->sent_at ?? $response->created_at;
                if ($responseAt === null) {
                    continue;
                }
                if ($latestReporterAt !== null && $responseAt->lessThan($latestReporterAt)) {
                    continue;
                }

                if ($this->responseTargetsReporter($response, $ticket, $reporter)) {
                    $relevantResponse = $response;
                }
            }

            if ($relevantResponse === null) {
                continue;
            }

            $relevantAt = $relevantResponse->sent_at ?? $relevantResponse->created_at ?? now();

            if ($ticket->status === 'baru') {
                $ticket->forceFill([
                    'status' => 'respon_awal',
                    'is_read' => true,
                    'last_staff_response_at' => $relevantAt,
                ])->save();

                if ($relevantResponse->source === 'instagram_direct') {
                    AuditLogger::log(
                        eventType: 'ticket.instagram_direct_replied',
                        category: 'ticket',
                        actor: $actor,
                        ticket: $ticket,
                        meta: [
                            'description' => 'Ditanggapi langsung dari Instagram',
                            'ig_comment_id' => $relevantResponse->ig_comment_id,
                            'ig_username' => $relevantResponse->ig_username,
                        ],
                        broadcast: false,
                    );
                }
            } elseif ($ticket->last_staff_response_at === null || $relevantAt->greaterThan($ticket->last_staff_response_at)) {
                $ticket->forceFill([
                    'last_staff_response_at' => $relevantAt,
                ])->saveQuietly();
            }
        }
    }

    private function responseTargetsReporter(TicketResponse $response, Ticket $ticket, string $reporter): bool
    {
        $text = trim((string) $response->message);

        if (preg_match('/^@([A-Za-z0-9_.]+)/', $text, $matches) === 1) {
            return ltrim(mb_strtolower($matches[1]), '@') === $reporter;
        }

        if ($response->reply_to_ticket_id !== null && $response->reply_to_ticket_id === $ticket->id) {
            return true;
        }

        if ($response->ig_parent_comment_id !== null && $ticket->ig_comment_id !== null && $response->ig_parent_comment_id === $ticket->ig_comment_id) {
            return true;
        }

        return false;
    }

    private function findTransientMelatiMatch(InstagramThread $thread, Ticket $rootTicket, string $text, Carbon $occurredAt): ?TicketResponse
    {
        $normalizedIncoming = $this->normalizeComparableText($text);
        if ($normalizedIncoming === '') {
            return null;
        }

        $windowStart = $occurredAt->copy()->subMinutes(10);
        $windowEnd = $occurredAt->copy()->addMinutes(10);

        $ticketIds = $thread->tickets()->pluck('id')->push($rootTicket->id)->unique()->all();

        $candidates = TicketResponse::query()
            ->where(function ($q) use ($thread, $ticketIds): void {
                $q->where('instagram_thread_id', $thread->id)
                    ->orWhereIn('ticket_id', $ticketIds);
            })
            ->where('is_internal', false)
            ->where('is_system', false)
            ->whereNull('ig_comment_id')
            ->whereNull('source')
            ->whereBetween('created_at', [$windowStart, $windowEnd])
            ->get();

        foreach ($candidates as $candidate) {
            if ($this->normalizeComparableText((string) $candidate->message) === $normalizedIncoming) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * @param  list<string>  $liveCommentIds
     */
    private function markMissingDeleted(InstagramThread $thread, string $rootId, array $liveCommentIds): int
    {
        $now = now();
        $deleted = 0;

        $ticketsToFlag = Ticket::query()
            ->where('source_app', 'social_instagram')
            ->where(function ($query) use ($thread, $rootId): void {
                $query->where('instagram_thread_id', $thread->id)
                    ->orWhere('ig_root_comment_id', $rootId)
                    ->orWhere('ig_comment_id', $rootId);
            })
            ->whereNotNull('ig_comment_id')
            ->whereNotIn('ig_comment_id', $liveCommentIds)
            ->whereNull('ig_deleted_at')
            ->get();

        foreach ($ticketsToFlag as $item) {
            $item->forceFill(['ig_deleted_at' => $now])->saveQuietly();
            $deleted++;
        }

        $responsesToFlag = TicketResponse::query()
            ->where('instagram_thread_id', $thread->id)
            ->whereNotNull('ig_comment_id')
            ->whereNotIn('ig_comment_id', $liveCommentIds)
            ->whereNull('ig_deleted_at')
            ->get();

        foreach ($responsesToFlag as $item) {
            $item->forceFill(['ig_deleted_at' => $now])->saveQuietly();
            $deleted++;
        }

        return $deleted;
    }

    private function markAllDeleted(InstagramThread $thread, string $rootId): int
    {
        $now = now();
        $deleted = Ticket::query()
            ->where('source_app', 'social_instagram')
            ->where(function ($query) use ($thread, $rootId): void {
                $query->where('instagram_thread_id', $thread->id)
                    ->orWhere('ig_root_comment_id', $rootId)
                    ->orWhere('ig_comment_id', $rootId);
            })
            ->whereNull('ig_deleted_at')
            ->update(['ig_deleted_at' => $now]);

        $deleted += TicketResponse::query()
            ->where('instagram_thread_id', $thread->id)
            ->whereNotNull('ig_comment_id')
            ->whereNull('ig_deleted_at')
            ->update(['ig_deleted_at' => $now]);

        return $deleted;
    }

    private function normalizeComparableText(string $text): string
    {
        $stripped = preg_replace('/^(?:@[A-Za-z0-9_.]+\s+)+/u', '', trim($text));
        $collapsed = preg_replace('/\s+/u', ' ', trim((string) $stripped));

        return mb_strtolower((string) $collapsed);
    }

    private function parseTimestamp(mixed $value): Carbon
    {
        $tz = (string) config('app.timezone', 'Asia/Jakarta');
        if (is_string($value) && trim($value) !== '') {
            try {
                return Carbon::parse($value)->setTimezone($tz);
            } catch (\Throwable) {
                // Fallback ke waktu sekarang jika format timestamp IG tidak valid.
            }
        }

        return now()->setTimezone($tz);
    }

    private function isUniqueViolation(QueryException $e): bool
    {
        $sqlState = $e->errorInfo[0] ?? null;

        return $sqlState === '23000' || $sqlState === '23505';
    }
}
