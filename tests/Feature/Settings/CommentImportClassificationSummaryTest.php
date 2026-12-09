<?php

use App\Models\Channel;
use App\Models\CommentImportRun;
use App\Models\Ticket;
use App\Models\User;
use App\Services\Social\NormalizedSocialComment;
use App\Services\Social\SocialCommentImporter;
use App\Services\Social\YoutubeCommentFetcher;
use App\Support\ImportClassificationSummary;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

beforeEach(function () {
    CommentImportRun::invalidateSummaryCache();
});

test('percentage summary handles zero total, legacy missing snapshot, and rounds consistently to 100.0', function () {
    $zero = ImportClassificationSummary::build(0, 0, 0, 0, 0, 0, 0);
    expect($zero['has_data'])->toBeFalse()
        ->and($zero['percentages_of_fetched']['pengaduan'])->toBeNull()
        ->and($zero['percentages_of_classified']['pengaduan'])->toBeNull();

    $legacyMissing = ImportClassificationSummary::build(10, 0, 0, 0, 0, 2, 8);
    expect($legacyMissing['has_data'])->toBeFalse();

    // 1 / 1 / 1 dari 3 komentar: masing-masing 33.333...% -> total harus tepat 100.0%.
    $thirds = ImportClassificationSummary::build(3, 1, 1, 1, 0, 0, 3);
    expect($thirds['has_data'])->toBeTrue();
    $sumFetched = array_sum(array_map(fn ($v) => (float) ($v ?? 0), $thirds['percentages_of_fetched']));
    $sumClassified = array_sum(array_map(fn ($v) => (float) ($v ?? 0), $thirds['percentages_of_classified']));
    expect(round($sumFetched, 1))->toBe(100.0)
        ->and(round($sumClassified, 1))->toBe(100.0);
});

test('manual and schedule runs record classification counts, link tickets, and skip empty schedule runs', function () {
    Channel::firstOrCreate(
        ['slug' => 'sosial-media-youtube'],
        ['name' => 'YouTube', 'sort_order' => 1, 'is_active' => true]
    );

    $admin = User::factory()->create(['role' => 'admin']);

    // 1. Jalur manual dengan komentar campuran (pengaduan, aspirasi, permintaan_informasi, dan dilewati)
    $manualComments = [
        new NormalizedSocialComment('youtube', 'yt-1', 'video-1', 'https://yt/1', '@p1', 'Pelapor 1', 'Pelayanan lambat dan error saat mengisi pengaduan data.', now()->addMinute()),
        new NormalizedSocialComment('youtube', 'yt-2', 'video-1', 'https://yt/2', '@p2', 'Pelapor 2', 'Saran sebaiknya tampilan grafik portal data diperbaiki agar lebih jelas.', now()->addMinutes(2)),
        new NormalizedSocialComment('youtube', 'yt-3', 'video-1', 'https://yt/3', '@p3', 'Pelapor 3', 'Bagaimana cara mendapatkan data tabel kemiskinan kabupaten terbaru?', now()->addMinutes(3)),
        new NormalizedSocialComment('youtube', 'yt-4', 'video-1', 'https://yt/4', '@s1', 'Spammer', 'ok', now()->addMinutes(4)),
    ];

    $mockYoutube = Mockery::mock(YoutubeCommentFetcher::class);
    $mockYoutube->shouldReceive('fetchNewComments')->once()->andReturn($manualComments);
    $mockYoutube->shouldReceive('fetchNewComments')->once()->andReturn([]);
    $mockYoutube->shouldReceive('fetchNewComments')->once()->andReturn([
        new NormalizedSocialComment('youtube', 'yt-5', 'video-1', 'https://yt/5', '@p5', 'Pelapor 5', 'Mohon informasi syarat permintaan data mikro BPS.', now()->addMinutes(5)),
    ]);
    app()->instance(YoutubeCommentFetcher::class, $mockYoutube);

    $importer = app(SocialCommentImporter::class);

    $manualRun = $importer->runPlatform('youtube', $admin, 'manual');
    expect($manualRun->status)->toBe('success')
        ->and($manualRun->trigger_source)->toBe('manual')
        ->and($manualRun->user_id)->toBe($admin->id)
        ->and($manualRun->fetched)->toBe(4)
        ->and($manualRun->created)->toBe(3)
        ->and($manualRun->skipped)->toBe(1)
        ->and($manualRun->pengaduan_count + $manualRun->aspirasi_count + $manualRun->permintaan_informasi_count)->toBe(3);

    // Verifikasi tiket tertaut ke import_run_id
    expect(Ticket::where('import_run_id', $manualRun->id)->count())->toBe(3);

    // 2. Jalur schedule dengan 0 komentar -> tidak disimpan di comment_import_runs
    $beforeCount = CommentImportRun::count();
    $this->artisan('social:import', ['platform' => 'youtube'])->assertExitCode(0);
    expect(CommentImportRun::count())->toBe($beforeCount);

    // 3. Jalur schedule dengan >= 1 komentar -> disimpan dengan trigger_source = schedule
    $this->artisan('social:import', ['platform' => 'youtube'])->assertExitCode(0);
    expect(CommentImportRun::count())->toBe($beforeCount + 1);

    $scheduleRun = CommentImportRun::latest('id')->first();
    expect($scheduleRun->trigger_source)->toBe('schedule')
        ->and($scheduleRun->triggered_by)->toBe('scheduler')
        ->and($scheduleRun->fetched)->toBe(1)
        ->and($scheduleRun->created)->toBe(1);
});

test('comment classifier page and summary endpoint enforce admin access and aggregate filters', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $operator = User::factory()->create(['role' => 'operator']);

    CommentImportRun::create([
        'platform' => 'youtube',
        'status' => 'success',
        'started_at' => now()->subHour(),
        'finished_at' => now()->subMinutes(59),
        'fetched' => 10,
        'created' => 8,
        'skipped' => 2,
        'pengaduan_count' => 3,
        'aspirasi_count' => 2,
        'permintaan_informasi_count' => 3,
        'thread_reply_count' => 0,
        'trigger_source' => 'manual',
        'triggered_by' => 'user:'.$admin->id,
        'user_id' => $admin->id,
    ]);

    CommentImportRun::create([
        'platform' => 'instagram',
        'status' => 'success',
        'started_at' => now()->subMinutes(30),
        'finished_at' => now()->subMinutes(29),
        'fetched' => 10,
        'created' => 6,
        'skipped' => 2,
        'pengaduan_count' => 2,
        'aspirasi_count' => 2,
        'permintaan_informasi_count' => 2,
        'thread_reply_count' => 2,
        'trigger_source' => 'schedule',
        'triggered_by' => 'scheduler',
    ]);

    // Operator dilarang mengakses halaman maupun endpoint ringkasan.
    $this->actingAs($operator)->get(route('settings.comment-classifier.index'))->assertForbidden();
    $this->actingAs($operator)->get(route('settings.comment-classifier.import-summary'))->assertForbidden();

    // Admin mendapatkan props ringkasan dan dapat memfilter berdasarkan sumber/platform.
    $this->actingAs($admin)
        ->get(route('settings.comment-classifier.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('importSummary.runs_count', 2)
            ->where('importSummary.fetched', 20)
            ->where('importSummary.summary.counts.pengaduan', 5)
            ->where('importSummary.summary.counts.thread_replies', 2)
        );

    $this->actingAs($admin)
        ->getJson(route('settings.comment-classifier.import-summary', ['source' => 'schedule', 'platform' => 'instagram']))
        ->assertOk()
        ->assertJsonPath('summary.runs_count', 1)
        ->assertJsonPath('summary.fetched', 10)
        ->assertJsonPath('summary.summary.counts.thread_replies', 2);
});

test('prune old runs keeps latest run per platform and deletes expired rows', function () {
    $oldYt1 = CommentImportRun::create([
        'platform' => 'youtube',
        'status' => 'success',
        'started_at' => now()->subDays(120),
        'finished_at' => now()->subDays(120),
        'fetched' => 1,
        'created' => 1,
        'trigger_source' => 'schedule',
    ]);
    $oldYt1->forceFill(['created_at' => now()->subDays(120)])->saveQuietly();

    $oldYtLatest = CommentImportRun::create([
        'platform' => 'youtube',
        'status' => 'success',
        'started_at' => now()->subDays(100),
        'finished_at' => now()->subDays(100),
        'fetched' => 2,
        'created' => 2,
        'trigger_source' => 'manual',
    ]);
    $oldYtLatest->forceFill(['created_at' => now()->subDays(100)])->saveQuietly();

    $deleted = CommentImportRun::pruneOldRuns(90);

    expect($deleted)->toBe(1)
        ->and(CommentImportRun::find($oldYt1->id))->toBeNull()
        ->and(CommentImportRun::find($oldYtLatest->id))->not->toBeNull();
});

test('import history endpoint paginates, filters, and enforces admin access', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $operator = User::factory()->create(['role' => 'operator']);

    // Baris 1 (terlama, tanpa snapshot)
    CommentImportRun::create([
        'platform' => 'youtube',
        'status' => 'success',
        'started_at' => now()->subDay(),
        'finished_at' => now()->subDay(),
        'fetched' => 5,
        'created' => 5,
        'skipped' => 0,
        'trigger_source' => 'manual',
        'triggered_by' => 'user:'.$admin->id,
        'user_id' => $admin->id,
    ]);

    // 5 baris campuran untuk menguji pagination (per_page=5) dan filter.
    for ($i = 1; $i <= 5; $i++) {
        CommentImportRun::create([
            'platform' => 'youtube',
            'status' => 'success',
            'started_at' => now()->subMinutes($i * 10),
            'finished_at' => now()->subMinutes($i * 10 - 1),
            'fetched' => 4,
            'created' => 3,
            'skipped' => 1,
            'pengaduan_count' => 1,
            'aspirasi_count' => 1,
            'permintaan_informasi_count' => 1,
            'trigger_source' => 'manual',
            'triggered_by' => 'user:'.$admin->id,
            'user_id' => $admin->id,
        ]);
    }

    // Baris 7: 0 komentar
    CommentImportRun::create([
        'platform' => 'facebook',
        'status' => 'success',
        'started_at' => now()->subMinutes(5),
        'finished_at' => now()->subMinutes(4),
        'fetched' => 0,
        'created' => 0,
        'skipped' => 0,
        'trigger_source' => 'manual',
        'triggered_by' => 'user:'.$admin->id,
        'user_id' => $admin->id,
    ]);

    // Baris 8 (terbaru): gagal dari schedule
    CommentImportRun::create([
        'platform' => 'instagram',
        'status' => 'failed',
        'started_at' => now()->subMinutes(2),
        'finished_at' => now()->subMinute(),
        'fetched' => 0,
        'created' => 0,
        'error_message' => 'Token kadaluarsa',
        'trigger_source' => 'schedule',
        'triggered_by' => 'scheduler',
    ]);

    // Operator dilarang mengakses endpoint riwayat.
    $this->actingAs($operator)
        ->getJson(route('settings.comment-classifier.import-history'))
        ->assertForbidden();

    // Halaman utama tidak mengirim daftar riwayat penuh secara eager.
    $this->actingAs($admin)
        ->get(route('settings.comment-classifier.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->missing('importHistory'));

    // Pagination halaman 1 dan 2 (per_page=5 dari total 8 baris).
    $this->actingAs($admin)
        ->getJson(route('settings.comment-classifier.import-history', ['per_page' => 5, 'page' => 1]))
        ->assertOk()
        ->assertJsonPath('history.current_page', 1)
        ->assertJsonPath('history.last_page', 2)
        ->assertJsonPath('history.total', 8)
        ->assertJsonCount(5, 'history.data')
        ->assertJsonPath('history.data.0.status', 'failed')
        ->assertJsonPath('history.data.0.error_message', 'Token kadaluarsa')
        ->assertJsonPath('history.data.1.fetched', 0);

    $this->actingAs($admin)
        ->getJson(route('settings.comment-classifier.import-history', ['per_page' => 5, 'page' => 2]))
        ->assertOk()
        ->assertJsonPath('history.current_page', 2)
        ->assertJsonCount(3, 'history.data')
        ->assertJsonPath('history.data.2.classification_summary.has_data', false);

    // Filter platform + sumber + status
    $this->actingAs($admin)
        ->getJson(route('settings.comment-classifier.import-history', [
            'platform' => 'instagram',
            'source' => 'schedule',
            'status' => 'failed',
        ]))
        ->assertOk()
        ->assertJsonPath('history.total', 1)
        ->assertJsonPath('history.data.0.platform', 'instagram');
});
