<?php

use App\Enums\UserRole;
use App\Jobs\RunSocialImportJob;
use App\Models\AuditLog;
use App\Models\Channel;
use App\Models\CommentImportRun;
use App\Models\User;
use App\Services\Social\SocialCommentImporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

use function Pest\Laravel\actingAs;

uses(RefreshDatabase::class);

test('non-admin users cannot access social import endpoints', function () {
    $operator = User::factory()->create(['role' => UserRole::Operator]);

    actingAs($operator)
        ->postJson(route('settings.comment-classifier.import'), ['platform' => 'youtube'])
        ->assertForbidden();

    actingAs($operator)
        ->getJson(route('settings.comment-classifier.import-status'))
        ->assertForbidden();
});

test('invalid platform is rejected with 422', function () {
    $admin = User::factory()->create(['role' => UserRole::Admin]);

    actingAs($admin)
        ->postJson(route('settings.comment-classifier.import'), ['platform' => 'tiktok'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['platform']);
});

test('admin can dispatch social import job for single platform or all and records audit log', function () {
    Queue::fake();
    Cache::flush();

    $admin = User::factory()->create(['role' => UserRole::Admin]);

    actingAs($admin)
        ->postJson(route('settings.comment-classifier.import'), ['platform' => 'youtube'])
        ->assertOk()
        ->assertJsonPath('dispatched', ['youtube'])
        ->assertJsonPath('statuses.youtube.status', 'running');

    Queue::assertPushed(RunSocialImportJob::class, function (RunSocialImportJob $job) use ($admin): bool {
        return $job->platform === 'youtube' && $job->userId === $admin->id;
    });

    expect(AuditLog::where('event_type', 'social_import.triggered')->count())->toBe(1);

    // Clear running state and test 'all'
    CommentImportRun::query()->delete();
    Queue::fake();

    actingAs($admin)
        ->postJson(route('settings.comment-classifier.import'), ['platform' => 'all'])
        ->assertOk()
        ->assertJsonPath('dispatched', ['youtube', 'facebook', 'instagram']);

    Queue::assertPushed(RunSocialImportJob::class, 3);
});

test('returns 409 conflict when platform lock is active or already running', function () {
    Queue::fake();
    Cache::flush();

    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $lock = Cache::lock(SocialCommentImporter::lockKey('youtube'), 60);
    expect($lock->get())->toBeTrue();

    try {
        actingAs($admin)
            ->postJson(route('settings.comment-classifier.import'), ['platform' => 'youtube'])
            ->assertStatus(409)
            ->assertJsonPath('message', 'Impor YouTube sedang berjalan.');

        Queue::assertNothingPushed();
    } finally {
        $lock->release();
    }
});

test('import status returns latest run and marks stale running job as failed', function () {
    $admin = User::factory()->create(['role' => UserRole::Admin]);

    CommentImportRun::create([
        'platform' => 'youtube',
        'status' => 'running',
        'started_at' => now()->subSeconds(CommentImportRun::LOCK_TIMEOUT_SECONDS + 10),
        'triggered_by' => 'user:'.$admin->id,
        'user_id' => $admin->id,
    ]);

    CommentImportRun::create([
        'platform' => 'facebook',
        'status' => 'success',
        'started_at' => now()->subMinute(),
        'finished_at' => now(),
        'fetched' => 5,
        'created' => 1,
        'skipped' => 4,
        'skipped_reasons' => ['duplicate' => 3, 'own_account' => 1],
    ]);

    actingAs($admin)
        ->getJson(route('settings.comment-classifier.import-status'))
        ->assertOk()
        ->assertJsonPath('statuses.youtube.status', 'failed')
        ->assertJsonPath('statuses.facebook.status', 'success')
        ->assertJsonPath('statuses.facebook.created', 1)
        ->assertJsonPath('statuses.facebook.skipped_reasons.duplicate', 3)
        ->assertJsonPath('statuses.instagram.status', 'idle');
});

test('run social import job executes importer with fake http and updates run record', function () {
    Cache::flush();
    $admin = User::factory()->create(['role' => UserRole::Admin]);
    Channel::firstOrCreate(
        ['slug' => 'sosial-media-youtube'],
        ['name' => 'YouTube', 'sort_order' => 1, 'is_active' => true],
    );

    config([
        'services.youtube.api_key' => 'fake-yt-key',
        'services.youtube.channel_id' => 'UC_BPS_RIAU',
    ]);

    Http::fake([
        'https://www.googleapis.com/youtube/v3/commentThreads*' => Http::response([
            'items' => [
                [
                    'id' => 'yt-ui-1',
                    'snippet' => [
                        'videoId' => 'vid-1',
                        'topLevelComment' => [
                            'id' => 'yt-ui-1',
                            'snippet' => [
                                'textDisplay' => 'Metadata sensus penduduk itu apa min?',
                                'textOriginal' => 'Metadata sensus penduduk itu apa min?',
                                'authorDisplayName' => 'Budi',
                                'authorChannelId' => ['value' => 'UC_WARGA'],
                                'publishedAt' => now()->subMinute()->toIso8601String(),
                            ],
                        ],
                    ],
                ],
                [
                    'id' => 'yt-ui-2',
                    'snippet' => [
                        'videoId' => 'vid-1',
                        'topLevelComment' => [
                            'id' => 'yt-ui-2',
                            'snippet' => [
                                'textDisplay' => 'Terima kasih infonya',
                                'textOriginal' => 'Terima kasih infonya',
                                'authorDisplayName' => 'BPS Riau',
                                'authorChannelId' => ['value' => 'UC_BPS_RIAU'],
                                'publishedAt' => now()->subMinute()->toIso8601String(),
                            ],
                        ],
                    ],
                ],
            ],
        ], 200),
    ]);

    (new RunSocialImportJob('youtube', $admin->id))->handle(app(SocialCommentImporter::class));

    $run = CommentImportRun::where('platform', 'youtube')->latest('id')->firstOrFail();
    expect($run->status)->toBe('success')
        ->and($run->fetched)->toBe(2)
        ->and($run->created)->toBe(1)
        ->and($run->skipped)->toBe(1)
        ->and($run->skipped_reasons)->toBe(['own_account' => 1]);
});
