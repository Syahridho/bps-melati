<?php

namespace App\Jobs;

use App\Models\Channel;
use App\Models\CommentImportRun;
use App\Services\AuditLogger;
use App\Services\NewReportNotificationService;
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

class ProcessSocialBackfillChunkJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 4;

    public int $timeout = 180;

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [30, 120, 300];
    }

    public function __construct(
        public int $runId,
    ) {}

    public function handle(
        SocialCommentImporter $importer,
        NewReportNotificationService $notifier,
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

        $shouldDispatchNext = false;

        try {
            $run->refresh();
            if ($run->isCancelRequested()) {
                $run->update([
                    'status' => 'cancelled',
                    'finished_at' => now(),
                ]);

                return;
            }

            $channel = $this->resolveChannel($run->platform);
            if ($channel === null) {
                throw new \RuntimeException("Channel sosial untuk {$run->platform} tidak ditemukan.");
            }

            $state = is_array($run->cursor_state) ? $run->cursor_state : [];
            $items = is_array($state['items'] ?? null) ? $state['items'] : [];
            $offset = max(0, (int) ($state['offset'] ?? 0));
            $chunkSize = max(1, (int) config('services.social_import.backfill.chunk_size', 5));
            $maxComments = max(1, (int) ($run->max_comments ?? config('services.social_import.backfill.default_max_comments', 5000)));
            $since = $run->since ? Carbon::parse($run->since) : now()->subDays(7);
            $until = $run->until ? Carbon::parse($run->until) : now();

            $slice = array_slice($items, $offset, $chunkSize);
            $fetchedTotal = (int) $run->fetched;
            $createdTotal = (int) $run->created;
            $skippedTotal = (int) $run->skipped;
            $pengaduanTotal = (int) $run->pengaduan_count;
            $aspirasiTotal = (int) $run->aspirasi_count;
            $permintaanTotal = (int) $run->permintaan_informasi_count;
            $threadReplyTotal = (int) $run->thread_reply_count;
            $reasonsTotal = is_array($run->skipped_reasons) ? $run->skipped_reasons : [];
            $processed = (int) $run->media_processed;

            foreach ($slice as $item) {
                $run->refresh();
                if ($run->isCancelRequested()) {
                    $run->update([
                        'status' => 'cancelled',
                        'finished_at' => now(),
                    ]);

                    return;
                }

                $remaining = $maxComments - $fetchedTotal;
                if ($remaining <= 0) {
                    break;
                }

                $mediaId = (string) ($item['id'] ?? '');
                $mediaPermalink = isset($item['permalink']) ? (string) $item['permalink'] : null;

                $comments = match ($run->platform) {
                    'youtube' => $youtube->fetchVideoCommentsInRange($mediaId, $since, $until, $remaining),
                    'facebook' => $facebook->fetchPostCommentsInRange($mediaId, $mediaPermalink, $since, $until, $remaining),
                    'instagram' => $instagram->fetchMediaCommentsInRange($mediaId, $mediaPermalink, $since, $until, $remaining),
                    default => [],
                };

                if ($comments !== []) {
                    $stats = $importer->importWithStats(
                        platform: $run->platform,
                        channel: $channel,
                        comments: $comments,
                        since: $since,
                        until: $until,
                        isBackfill: true,
                        skipExisting: (bool) $run->skip_existing,
                        importRunId: $run->id,
                    );

                    $fetchedTotal += $stats['fetched'];
                    $createdTotal += $stats['created'];
                    $skippedTotal += $stats['skipped'];
                    $pengaduanTotal += (int) ($stats['classifications']['pengaduan'] ?? 0);
                    $aspirasiTotal += (int) ($stats['classifications']['aspirasi'] ?? 0);
                    $permintaanTotal += (int) ($stats['classifications']['permintaan_informasi'] ?? 0);
                    $threadReplyTotal += (int) ($stats['thread_replies'] ?? 0);
                    foreach ($stats['skipped_reasons'] as $reason => $count) {
                        $reasonsTotal[$reason] = (int) ($reasonsTotal[$reason] ?? 0) + (int) $count;
                    }
                }

                $processed++;
                $offset++;

                $run->update([
                    'status' => 'running',
                    'fetched' => $fetchedTotal,
                    'created' => $createdTotal,
                    'skipped' => $skippedTotal,
                    'skipped_reasons' => $reasonsTotal,
                    'pengaduan_count' => $pengaduanTotal,
                    'aspirasi_count' => $aspirasiTotal,
                    'permintaan_informasi_count' => $permintaanTotal,
                    'thread_reply_count' => $threadReplyTotal,
                    'media_processed' => $processed,
                    'cursor_state' => [
                        'items' => $items,
                        'offset' => $offset,
                    ],
                ]);
            }

            $done = $offset >= count($items) || $fetchedTotal >= $maxComments;
            if ($done) {
                $run->update([
                    'status' => 'success',
                    'finished_at' => now(),
                    'error_message' => null,
                ]);
                CommentImportRun::invalidateSummaryCache();

                if ($createdTotal > 0) {
                    $notifier->notifyBackfillSummary($this->platformLabel($run->platform), $createdTotal);
                }

                AuditLogger::log(
                    eventType: 'social_import.backfill_completed',
                    category: 'setting',
                    actor: $run->user,
                    meta: [
                        'run_id' => $run->id,
                        'platform' => $run->platform,
                        'fetched' => $fetchedTotal,
                        'created' => $createdTotal,
                        'skipped' => $skippedTotal,
                    ],
                );
            } else {
                $shouldDispatchNext = true;
            }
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

        if ($shouldDispatchNext) {
            self::dispatch($run->id);
        }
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

    private function resolveChannel(string $platform): ?Channel
    {
        return Channel::query()
            ->where('slug', "sosial-media-{$platform}")
            ->first();
    }

    private function platformLabel(string $platform): string
    {
        return match ($platform) {
            'youtube' => 'YouTube',
            'facebook' => 'Facebook',
            'instagram' => 'Instagram',
            default => ucfirst($platform),
        };
    }
}
