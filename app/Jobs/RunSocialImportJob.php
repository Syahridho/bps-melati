<?php

namespace App\Jobs;

use App\Models\CommentImportRun;
use App\Models\User;
use App\Services\Social\FacebookDmSyncService;
use App\Services\Social\InstagramDmSyncService;
use App\Services\Social\SocialCommentImporter;
use App\Support\WibDate;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Str;

class RunSocialImportJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = CommentImportRun::LOCK_TIMEOUT_SECONDS;

    public function __construct(
        public string $platform,
        public ?int $userId = null,
        public ?int $runId = null,
        public ?string $sinceIso = null,
    ) {}

    public function handle(
        SocialCommentImporter $importer,
        InstagramDmSyncService $dmSyncService,
        FacebookDmSyncService $fbDmSyncService,
    ): void {
        $user = $this->userId !== null ? User::find($this->userId) : null;

        try {
            if ($this->platform === 'instagram_dm' || $this->platform === 'facebook_dm') {
                $existingRun = $this->runId !== null ? CommentImportRun::find($this->runId) : null;
                $since = $this->sinceIso !== null && $this->sinceIso !== '' ? WibDate::parse($this->sinceIso) : null;
                if ($this->platform === 'facebook_dm') {
                    $fbDmSyncService->sync($since, false, $user, $existingRun);
                } else {
                    $dmSyncService->sync($since, false, $user, $existingRun);
                }

                return;
            }

            $importer->runPlatform($this->platform, $user);
        } catch (LockTimeoutException $e) {
            if ($this->attempts() < $this->tries) {
                $this->release(10);

                return;
            }

            throw $e;
        }
    }

    public function failed(\Throwable $e): void
    {
        CommentImportRun::query()
            ->where('platform', $this->platform)
            ->where('status', 'running')
            ->latest('id')
            ->limit(1)
            ->update([
                'status' => 'failed',
                'finished_at' => now(),
                'error_message' => Str::limit($e->getMessage(), 1000),
            ]);
    }
}
