<?php

namespace App\Console\Commands;

use App\Models\InstagramThread;
use App\Models\SocialReplyDelivery;
use App\Models\Ticket;
use App\Models\TicketResponse;
use App\Services\Social\InstagramReplyQuoteResolver;
use Illuminate\Console\Command;

class BackfillInstagramThreads extends Command
{
    protected $signature = 'instagram:backfill-threads';

    protected $description = 'Backfill entitas instagram_threads, ig_comment_id dari SocialReplyDelivery, dan resolusi reply_to pada data yang sudah ada.';

    public function handle(InstagramReplyQuoteResolver $quoteResolver): int
    {
        $ownUsername = ltrim((string) config('services.meta.ig_username', ''), '@') ?: null;

        // 1. Pastikan semua delivery Instagram mengisi ig_comment_id pada TicketResponse terkait.
        SocialReplyDelivery::query()
            ->where('platform', 'instagram')
            ->whereNotNull('ticket_response_id')
            ->with('ticketResponse')
            ->chunkById(100, function ($deliveries): void {
                foreach ($deliveries as $delivery) {
                    $replyId = $delivery->effectiveReplyId();
                    $response = $delivery->ticketResponse;
                    if ($replyId === null || $response === null) {
                        continue;
                    }
                    if ($response->ig_comment_id === null) {
                        $exists = TicketResponse::query()
                            ->where('ig_comment_id', $replyId)
                            ->whereKeyNot($response->id)
                            ->exists();
                        if (! $exists) {
                            $response->forceFill(['ig_comment_id' => $replyId])->saveQuietly();
                        }
                    }
                }
            });

        // 2. Buat/tautkan InstagramThread untuk setiap tiket Instagram.
        $threadsTouched = [];
        Ticket::query()
            ->where('source_app', 'social_instagram')
            ->orderBy('id')
            ->chunkById(100, function ($tickets) use ($ownUsername, &$threadsTouched): void {
                foreach ($tickets as $ticket) {
                    $rootId = trim((string) ($ticket->instagramRootId() ?? $ticket->ig_comment_id ?? $ticket->external_id ?? ''));
                    if ($rootId === '') {
                        continue;
                    }

                    $thread = InstagramThread::query()->firstOrCreate(
                        ['top_level_comment_id' => $rootId],
                        [
                            'media_id' => $ticket->instagramMediaId(),
                            'own_username' => $ownUsername,
                        ]
                    );

                    if ($ticket->instagram_thread_id !== $thread->id) {
                        $ticket->forceFill(['instagram_thread_id' => $thread->id])->saveQuietly();
                    }

                    $threadsTouched[$thread->id] = $thread;
                }
            });

        // 3. Re-index reply_to_id dan instagram_thread_id pada seluruh thread.
        foreach ($threadsTouched as $thread) {
            $quoteResolver->reindexThread($thread);
        }

        $this->info('Backfill selesai. Thread diproses: '.count($threadsTouched));

        return self::SUCCESS;
    }
}
