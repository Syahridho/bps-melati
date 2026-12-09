<?php

use App\Enums\SocialConnectionStatus;
use App\Enums\SocialReplyStatus;
use App\Enums\UserRole;
use App\Jobs\SendSocialReplyJob;
use App\Models\Channel;
use App\Models\SocialConnection;
use App\Models\SocialReplyDelivery;
use App\Models\Ticket;
use App\Models\TicketResponse;
use App\Models\User;
use App\Services\Social\MetaTokenService;
use App\Services\Social\Reply\SocialCommentReplierResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

use function Pest\Laravel\actingAs;

uses(RefreshDatabase::class);

beforeEach(function () {
    Cache::flush();
    config([
        'services.meta.page_token' => 'meta-super-secret-9876',
        'services.meta.graph_version' => 'v19.0',
        'services.meta.ig_username' => 'bps_palas',
    ]);
});

test('halaman admin hanya menampilkan 4 karakter terakhir token', function () {
    $admin = User::factory()->create(['role' => UserRole::Admin]);

    actingAs($admin)->get(route('settings.comment-classifier.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('metaConnection.token_last_four', '9876')
            ->where('metaConnection.configured', true)
        )
        ->assertDontSee('meta-super-secret-9876');
});

test('debug_token valid menyimpan status dan izin tanpa menyimpan token di ringkasan', function () {
    $admin = User::factory()->create(['role' => UserRole::Admin]);

    Http::fake([
        'https://graph.facebook.com/v19.0/debug_token*' => Http::response([
            'data' => [
                'is_valid' => true,
                'type' => 'PAGE',
                'expires_at' => 0,
                'scopes' => ['instagram_basic', 'pages_manage_engagement'],
            ],
        ], 200),
    ]);

    Artisan::call('meta:check-token');

    $connection = SocialConnection::where('provider', 'instagram')->firstOrFail();
    expect($connection->token_status)->toBe('valid')
        ->and($connection->status)->toBe(SocialConnectionStatus::Connected)
        ->and($connection->token_expires_at)->toBeNull()
        ->and($connection->scopes)->toContain('pages_manage_engagement');

    $summary = app(MetaTokenService::class)->summary();
    expect($summary['token_last_four'])->toBe('9876')
        ->and(json_encode($summary))->not->toContain('meta-super-secret-9876')
        ->and($summary['never_expires'])->toBeTrue();
});

test('token tidak valid memberi notifikasi admin dan banner', function () {
    $admin = User::factory()->create(['role' => UserRole::Admin, 'is_active' => true]);

    Http::fake([
        'https://graph.facebook.com/v19.0/debug_token*' => Http::response([
            'data' => [
                'is_valid' => false,
                'error' => ['code' => 190, 'message' => 'Invalid OAuth access token'],
            ],
        ], 200),
    ]);

    Artisan::call('meta:check-token');

    expect(DB::table('notifications')->where('type', 'meta_token_invalid')->where('notifiable_id', $admin->id)->count())->toBe(1);

    $issue = app(MetaTokenService::class)->issue();
    expect($issue)->not->toBeNull()
        ->and($issue['message'])->toContain('Token Meta tidak valid');
});

test('error 190 saat kirim menandai integrasi bermasalah dan tidak retry', function () {
    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $channel = Channel::firstOrCreate(['slug' => 'sosial-media-instagram'], ['name' => 'Instagram', 'sort_order' => 1, 'is_active' => true]);
    $ticket = Ticket::create([
        'ticket_number' => 'I-1400/122026/MT0001',
        'period' => '2026-12',
        'sequence' => 9001,
        'classification' => 'permintaan_informasi',
        'channel_id' => $channel->id,
        'content' => 'Pertanyaan untuk token.',
        'status' => 'baru',
        'source_app' => 'social_instagram',
        'external_id' => 'meta-comment-1',
        'external_parent_id' => 'meta-media-1',
        'ig_comment_id' => 'meta-comment-1',
        'ig_username' => 'user_a',
        'assignment_mode' => 'free',
    ]);
    $response = TicketResponse::create([
        'ticket_id' => $ticket->id,
        'user_id' => $admin->id,
        'type' => 'respon_awal',
        'message' => 'Jawaban resmi untuk pelapor.',
        'sent_at' => now(),
    ]);
    $delivery = SocialReplyDelivery::create([
        'ticket_response_id' => $response->id,
        'reply_to_ticket_id' => $ticket->id,
        'tag_username' => 'user_a',
        'platform' => 'instagram',
        'status' => SocialReplyStatus::Pending,
        'target_external_id' => 'meta-comment-1',
        'attempts' => 0,
    ]);

    Http::fake([
        'https://graph.facebook.com/v19.0/meta-comment-1/replies' => Http::response([
            'error' => ['code' => 190, 'message' => 'Invalid OAuth access token'],
        ], 401),
    ]);

    (new SendSocialReplyJob($delivery->id))->handle(app(SocialCommentReplierResolver::class));

    $delivery->refresh();
    expect($delivery->status)->toBe(SocialReplyStatus::Failed)
        ->and($delivery->attempts)->toBe(1)
        ->and($delivery->error_code)->toBe('190');

    $connection = SocialConnection::where('provider', 'instagram')->firstOrFail();
    expect($connection->token_status)->toBe('invalid')
        ->and($connection->status)->toBe(SocialConnectionStatus::NeedsReauth);

    (new SendSocialReplyJob($delivery->id))->handle(app(SocialCommentReplierResolver::class));
    Http::assertSentCount(1);
});
