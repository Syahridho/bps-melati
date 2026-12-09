<?php

namespace App\Jobs;

use App\Models\CommentImportRun;
use App\Services\AuditLogger;
use App\Services\Social\FacebookCommentFetcher;
use App\Services\Social\InstagramCommentFetcher;
use App\Services\Social\SocialApiException;
use App\Services\Social\SocialCommentImporter;
use App\Services\Social\YouTubeService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class PrepareSocialBackfillJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 180;

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [30, 120];
    }

    public function __construct(
        public int $runId,
    ) {}

    public function handle(
        YouTubeService $youtube,
        FacebookCommentFetcher $facebook,
        InstagramCommentFetcher $instagram,
    ): void {
        $run = CommentImportRun::find($this->runId);
        if ($run === null || ! $run->is_backfill) {
            return;
        }

        if ($run->isCancelRequested()) {
            $run->update([
                'status' => 'cancelled',
                'finished_at' => now(),
            ]);

            return;
        }

        $lock = Cache::lock(SocialCommentImporter::lockKey($run->platform), CommentImportRun::LOCK_TIMEOUT_SECONDS);
        if (! $lock->get()) {
            $this->release(15);

            return;
        }

        try {
            $run->refresh();
            if ($run->isCancelRequested()) {
                $run->update([
                    'status' => 'cancelled',
                    'finished_at' => now(),
                ]);

                return;
            }

            $run->update([
                'status' => 'running',
                'started_at' => $run->started_at ?? now(),
                'error_message' => null,
            ]);

            $since = $run->since ? Carbon::parse($run->since) : now()->subDays(7);
            $until = $run->until ? Carbon::parse($run->until) : now();

            $items = match ($run->platform) {
                'youtube' => $youtube->discoverHistoricalVideos($since, $until),
                'facebook' => $facebook->discoverHistoricalPosts($since, $until),
                'instagram' => $instagram->discoverHistoricalMedia($since, $until),
                default => throw new \InvalidArgumentException("Platform tidak dikenal: {$run->platform}"),
            };

            if ($items === []) {
                $run->update([
                    'status' => 'success',
                    'finished_at' => now(),
                    'media_total' => 0,
                    'media_processed' => 0,
                    'cursor_state' => ['items' => [], 'offset' => 0],
                ]);

                AuditLogger::log(
                    eventType: 'social_import.backfill_completed',
                    category: 'setting',
                    actor: $run->user,
                    meta: [
                        'run_id' => $run->id,
                        'platform' => $run->platform,
                        'fetched' => 0,
                        'created' => 0,
                    ],
                );

                return;
            }

            $run->update([
                'media_total' => count($items),
                'media_processed' => 0,
                'cursor_state' => [
                    'items' => $items,
                    'offset' => 0,
                ],
            ]);
        } catch (SocialApiException $e) {
            if ($e->retryable && $this->attempts() < $this->tries) {
                $backoff = $this->backoff();
                $delay = $backoff[min($this->attempts() - 1, count($backoff) - 1)] ?? 30;
                $this->release($delay);

                return;
            }

            $run->update([
                'status' => 'failed',
                'finished_at' => now(),
                'error_message' => Str::limit($e->getMessage(), 1000),
            ]);

            return;
        } catch (\Throwable $e) {
            $run->update([
                'status' => 'failed',
                'finished_at' => now(),
                'error_message' => Str::limit($e->getMessage(), 1000),
            ]);

            return;
        } finally {
            $lock->release();
        }

        ProcessSocialBackfillChunkJob::dispatch($run->id);
    }

    public function failed(\Throwable $e): void
    {
        CommentImportRun::query()
            ->whereKey($this->runId)
            ->whereIn('status', ['queued', 'running'])
            ->update([
                'status' => 'failed',
                'finished_at' => now(),
                'error_message' => Str::limit($e->getMessage(), 1000),
            ]);
    }
}
