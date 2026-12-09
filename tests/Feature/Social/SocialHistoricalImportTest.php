<?php

use App\Enums\UserRole;
use App\Jobs\PrepareSocialBackfillJob;
use App\Jobs\ProcessSocialBackfillChunkJob;
use App\Models\Channel;
use App\Models\CommentImportRun;
use App\Models\Ticket;
use App\Models\User;
use App\Notifications\LaporanNotification;
use App\Services\NewReportNotificationService;
use App\Services\Social\FacebookCommentFetcher;
use App\Services\Social\InstagramCommentFetcher;
use App\Services\Social\SocialCommentImporter;
use App\Services\Social\YouTubeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;

use function Pest\Laravel\actingAs;

uses(RefreshDatabase::class);

beforeEach(function () {
    Cache::flush();
    Channel::firstOrCreate(
        ['slug' => 'sosial-media-youtube'],
        ['name' => 'YouTube', 'sort_order' => 3, 'is_active' => true],
    );
    Channel::firstOrCreate(
        ['slug' => 'sosial-media-instagram'],
        ['name' => 'Instagram', 'sort_order' => 1, 'is_active' => true],
    );

    config([
        'services.youtube.api_key' => 'yt-test-key',
        'services.youtube.channel_id' => 'UC_TEST_CHANNEL',
        'services.meta.ig_user_id' => '17841400',
        'services.meta.page_token' => 'meta-test-token',
    ]);
});

test('preset 1 tahun terakhir produces correct since and until and dispatches backfill job only for admin', function () {
    Queue::fake();

    $operator = User::factory()->create(['role' => UserRole::Operator]);
    actingAs($operator)
        ->postJson(route('settings.comment-classifier.import'), [
            'platform' => 'youtube',
            'preset' => '1y',
        ])
        ->assertForbidden();

    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $now = Carbon::parse('2026-12-08 10:00:00', 'Asia/Jakarta');
    Carbon::setTestNow($now);

    actingAs($admin)
        ->postJson(route('settings.comment-classifier.import'), [
            'platform' => 'youtube',
            'preset' => '1y',
            'max_comments' => 5000,
        ])
        ->assertOk();

    $run = CommentImportRun::where('platform', 'youtube')->latest('id')->firstOrFail();
    expect($run->is_backfill)->toBeTrue()
        ->and($run->range_preset)->toBe('1y')
        ->and($run->since->toDateString())->toBe('2025-12-08')
        ->and($run->until->toDateString())->toBe('2026-12-08')
        ->and($run->status)->toBe('queued');

    Queue::assertPushed(PrepareSocialBackfillJob::class, fn (PrepareSocialBackfillJob $job) => $job->runId === $run->id);

    Carbon::setTestNow();
});

test('invalid custom date ranges are rejected with 422', function () {
    $admin = User::factory()->create(['role' => UserRole::Admin]);

    // 1. since > until
    actingAs($admin)
        ->postJson(route('settings.comment-classifier.import'), [
            'platform' => 'youtube',
            'preset' => 'custom',
            'since' => '2026-12-05',
            'until' => '2026-12-01',
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors('since');

    // 2. until in future
    actingAs($admin)
        ->postJson(route('settings.comment-classifier.import'), [
            'platform' => 'youtube',
            'preset' => 'custom',
            'since' => '2026-12-01',
            'until' => now()->addDays(2)->toDateString(),
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors('until');

    // 3. range > 2 years (730 days)
    actingAs($admin)
        ->postJson(route('settings.comment-classifier.import'), [
            'platform' => 'youtube',
            'preset' => 'custom',
            'since' => '2023-01-01',
            'until' => '2026-12-01',
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors('since');
});

test('backfill import is idempotent, uses original comment date, and sends single summary notification instead of per-ticket spam', function () {
    Notification::fake();

    $admin = User::factory()->create(['role' => UserRole::Admin, 'is_active' => true]);
    $operator = User::factory()->create(['role' => UserRole::Operator, 'is_active' => true]);

    $commentDate = Carbon::parse('2026-06-15 14:30:00', 'Asia/Jakarta');

    Http::fake([
        'https://www.googleapis.com/youtube/v3/channels*' => Http::response([
            'items' => [['contentDetails' => ['relatedPlaylists' => ['uploads' => 'UU_UPLOADS']]]],
        ], 200),
        'https://www.googleapis.com/youtube/v3/playlistItems*' => Http::response([
            'items' => [
                ['snippet' => ['resourceId' => ['videoId' => 'vid-1'], 'publishedAt' => '2026-06-10T10:00:00Z']],
            ],
        ], 200),
        'https://www.googleapis.com/youtube/v3/commentThreads*' => Http::response([
            'items' => [
                [
                    'id' => 'yt-hist-1',
                    'snippet' => [
                        'topLevelComment' => [
                            'id' => 'yt-hist-1',
                            'snippet' => [
                                'textOriginal' => 'Saya ingin mengajukan pengaduan data statistik belum diperbarui sejak tahun lalu.',
                                'publishedAt' => $commentDate->toIso8601String(),
                                'authorDisplayName' => 'Warga Riau',
                                'authorChannelId' => ['value' => 'UC_USER_1'],
                            ],
                        ],
                    ],
                ],
            ],
        ], 200),
    ]);

    $run = CommentImportRun::create([
        'platform' => 'youtube',
        'is_backfill' => true,
        'range_preset' => '1y',
        'since' => now()->subYear(),
        'until' => now(),
        'skip_existing' => true,
        'max_comments' => 5000,
        'status' => 'queued',
        'started_at' => now(),
        'user_id' => $admin->id,
    ]);

    (new PrepareSocialBackfillJob($run->id))->handle(
        app(YouTubeService::class),
        app(FacebookCommentFetcher::class),
        app(InstagramCommentFetcher::class),
    );

    (new ProcessSocialBackfillChunkJob($run->id))->handle(
        app(SocialCommentImporter::class),
        app(NewReportNotificationService::class),
        app(YouTubeService::class),
        app(FacebookCommentFetcher::class),
        app(InstagramCommentFetcher::class),
    );

    $ticket = Ticket::where('external_id', 'yt-hist-1')->firstOrFail();
    expect($ticket->is_backfill)->toBeTrue()
        ->and($ticket->created_at->toDateString())->toBe('2026-06-15')
        ->and($ticket->status)->toBe('baru');

    // Hanya 1 ringkasan notifikasi ke admin, bukan notifikasi per-tiket ke operator.
    Notification::assertSentToTimes($admin, LaporanNotification::class, 1);
    Notification::assertNotSentTo($operator, LaporanNotification::class);

    // Impor ulang dengan komentar yang sama tidak membuat duplikat.
    $run2 = CommentImportRun::create([
        'platform' => 'youtube',
        'is_backfill' => true,
        'range_preset' => '1y',
        'since' => now()->subYear(),
        'until' => now(),
        'skip_existing' => true,
        'max_comments' => 5000,
        'status' => 'queued',
        'started_at' => now(),
        'user_id' => $admin->id,
    ]);

    (new PrepareSocialBackfillJob($run2->id))->handle(
        app(YouTubeService::class),
        app(FacebookCommentFetcher::class),
        app(InstagramCommentFetcher::class),
    );
    (new ProcessSocialBackfillChunkJob($run2->id))->handle(
        app(SocialCommentImporter::class),
        app(NewReportNotificationService::class),
        app(YouTubeService::class),
        app(FacebookCommentFetcher::class),
        app(InstagramCommentFetcher::class),
    );

    expect(Ticket::where('external_id', 'yt-hist-1')->count())->toBe(1)
        ->and($run2->fresh()->created)->toBe(0)
        ->and($run2->fresh()->skipped)->toBe(1);
});

test('two concurrent imports on the same platform cannot overlap', function () {
    $admin = User::factory()->create(['role' => UserRole::Admin]);

    $lock = Cache::lock(SocialCommentImporter::lockKey('youtube'), 60);
    expect($lock->get())->toBeTrue();

    try {
        actingAs($admin)
            ->postJson(route('settings.comment-classifier.import'), [
                'platform' => 'youtube',
                'preset' => '7d',
            ])
            ->assertStatus(409);

        expect(fn () => app(SocialCommentImporter::class)->runPlatform('youtube', $admin))
            ->toThrow(RuntimeException::class);
    } finally {
        $lock->release();
    }
});

test('admin can cancel a running import and resume a failed backfill from saved offset', function () {
    Queue::fake();

    $admin = User::factory()->create(['role' => UserRole::Admin]);

    $runningRun = CommentImportRun::create([
        'platform' => 'instagram',
        'is_backfill' => true,
        'range_preset' => '30d',
        'since' => now()->subDays(30),
        'until' => now(),
        'status' => 'queued',
        'started_at' => now(),
        'user_id' => $admin->id,
    ]);

    actingAs($admin)
        ->postJson(route('settings.comment-classifier.import-cancel', $runningRun->id))
        ->assertOk();

    expect($runningRun->fresh()->status)->toBe('cancelled');

    $failedRun = CommentImportRun::create([
        'platform' => 'youtube',
        'is_backfill' => true,
        'range_preset' => '1y',
        'since' => now()->subYear(),
        'until' => now(),
        'status' => 'failed',
        'media_total' => 10,
        'media_processed' => 4,
        'cursor_state' => [
            'items' => [['id' => 'v1'], ['id' => 'v2']],
            'offset' => 1,
        ],
        'error_message' => 'Kuota harian YouTube habis.',
        'started_at' => now()->subMinutes(5),
        'finished_at' => now(),
        'user_id' => $admin->id,
    ]);

    actingAs($admin)
        ->postJson(route('settings.comment-classifier.import-resume', $failedRun->id))
        ->assertOk();

    expect($failedRun->fresh()->status)->toBe('queued')
        ->and($failedRun->fresh()->error_message)->toBeNull();

    Queue::assertPushed(ProcessSocialBackfillChunkJob::class, fn (ProcessSocialBackfillChunkJob $job) => $job->runId === $failedRun->id);
});
