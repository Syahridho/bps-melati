<?php

use App\Enums\EmailStatus;
use App\Jobs\SendSocialReplyJob;
use App\Models\AuditLog;
use App\Models\Channel;
use App\Models\InstagramThread;
use App\Models\SocialReplyDelivery;
use App\Models\Ticket;
use App\Models\TicketResponse;
use App\Models\User;
use App\Services\Social\InstagramReplyQuoteResolver;
use App\Services\Social\InstagramThreadService;
use App\Services\Social\InstagramThreadSyncService;
use App\Support\TicketResponsePayload;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

function seedInstagramTicket(array $overrides = []): Ticket
{
    $channel = Channel::query()->firstOrCreate(
        ['slug' => 'instagram'],
        ['name' => 'Instagram', 'is_active' => true]
    );

    return Ticket::create(array_merge([
        'ticket_number' => 'I-1400/122026/BS1308',
        'period' => '2026-12',
        'sequence' => 1308,
        'classification' => 'permintaan_informasi',
        'title' => 'Tanya jadwal survei',
        'channel_id' => $channel->id,
        'reporter_name' => 'roberto_hamidi98',
        'content' => 'Halo min, kapan survei dimulai?',
        'access_code' => 'ACCESS123456',
        'status' => 'baru',
        'is_read' => false,
        'source_app' => 'social_instagram',
        'external_id' => 'ig_root_100',
        'external_parent_id' => 'media_999',
        'media_id' => 'media_999',
        'external_occurred_at' => now()->subHours(2),
        'external_author_handle' => 'roberto_hamidi98',
        'ig_comment_id' => 'ig_root_100',
        'ig_parent_id' => null,
        'ig_root_comment_id' => 'ig_root_100',
        'ig_username' => 'roberto_hamidi98',
    ], $overrides));
}

it('syncs own-account direct Instagram replies on left side and advances status from baru to respon_awal without mass notifications', function () {
    Queue::fake();
    Mail::fake();
    Notification::fake();

    config()->set('services.meta.page_token', 'test-token');
    config()->set('services.meta.ig_username', 'bps_palas');
    config()->set('services.meta.graph_version', 'v19.0');

    $ticket = seedInstagramTicket();

    Http::fake([
        'https://graph.facebook.com/v19.0/ig_root_100?*' => Http::response([
            'id' => 'ig_root_100',
            'text' => 'Halo min, kapan survei dimulai?',
            'username' => 'roberto_hamidi98',
            'timestamp' => now()->subHours(2)->toIso8601String(),
        ], 200),
        'https://graph.facebook.com/v19.0/ig_root_100/replies?*' => Http::response([
            'data' => [
                [
                    'id' => 'ig_reply_own_1',
                    'text' => '@roberto_hamidi98 Mulai minggu depan kak.',
                    'username' => 'bps_palas',
                    'timestamp' => now()->subHour()->toIso8601String(),
                    'parent_id' => 'ig_root_100',
                ],
            ],
        ], 200),
    ]);

    $result = app(InstagramThreadSyncService::class)->syncTicketThread($ticket);

    expect($result['ok'])->toBeTrue();
    expect($result['own_synced'])->toBe(1);

    $ticket->refresh();
    expect($ticket->status)->toBe('respon_awal');

    $response = TicketResponse::query()->where('ig_comment_id', 'ig_reply_own_1')->first();
    expect($response)->not->toBeNull();
    expect($response->source)->toBe('instagram_direct');
    expect($response->ig_username)->toBe('bps_palas');
    expect($response->type)->toBe('respon_awal');

    $payload = TicketResponsePayload::from($response, $ticket);
    expect($payload['is_reporter'])->toBeFalse();
    expect($payload['is_from_ig_direct'])->toBeTrue();
    expect($payload['user_name'])->toBe('@bps_palas');

    expect(AuditLog::query()->where('event_type', 'ticket.instagram_direct_replied')->where('ticket_id', $ticket->id)->exists())->toBeTrue();
    Queue::assertNotPushed(SendSocialReplyJob::class);
    Mail::assertNothingQueued();
    Notification::assertNothingSent();
});

it('syncs 6-comment multi-ticket thread once, shows full timeline on both tickets, and only updates status for the mentioned ticket', function () {
    config()->set('services.meta.page_token', 'test-token');
    config()->set('services.meta.ig_username', 'bps_palas');
    config()->set('services.meta.graph_version', 'v19.0');

    $xu1306 = seedInstagramTicket([
        'ticket_number' => 'I-1400/122026/XU1306',
        'sequence' => 1306,
        'reporter_name' => 'syahridhoa_',
        'content' => 'cara dapatkan info di palas gimana bg?',
        'status' => 'respon_substantif',
        'external_id' => '18118706663037719',
        'ig_comment_id' => '18118706663037719',
        'ig_parent_id' => null,
        'ig_root_comment_id' => '18118706663037719',
        'ig_username' => 'syahridhoa_',
        'external_occurred_at' => now()->subDays(4),
    ]);

    $bs1308 = seedInstagramTicket([
        'ticket_number' => 'I-1400/122026/BS1308',
        'sequence' => 1308,
        'reporter_name' => 'roberto_hamidi98',
        'content' => '@bps_palas terus gimana caranya mendapatkan formulis nya?',
        'status' => 'baru',
        'external_id' => '17916660204592215',
        'ig_comment_id' => '17916660204592215',
        'ig_parent_id' => '18118706663037719',
        'ig_root_comment_id' => '18118706663037719',
        'ig_username' => 'roberto_hamidi98',
        'external_occurred_at' => now()->subMinutes(55),
    ]);

    Http::fake([
        'https://graph.facebook.com/v19.0/18118706663037719?*' => Http::response([
            'id' => '18118706663037719',
            'text' => 'cara dapatkan info di palas gimana bg?',
            'username' => 'syahridhoa_',
            'timestamp' => now()->subDays(4)->toIso8601String(),
        ], 200),
        'https://graph.facebook.com/v19.0/18118706663037719/replies?*' => Http::response([
            'data' => [
                [
                    'id' => 'ig_c_2',
                    'text' => 'bisa ke web resmi kami yaa',
                    'username' => 'bps_palas',
                    'timestamp' => now()->subDays(3)->toIso8601String(),
                    'parent_id' => '18118706663037719',
                ],
                [
                    'id' => '17916660204592215',
                    'text' => '@bps_palas terus gimana caranya mendapatkan formulis nya?',
                    'username' => 'roberto_hamidi98',
                    'timestamp' => now()->subMinutes(55)->toIso8601String(),
                    'parent_id' => '18118706663037719',
                ],
                [
                    'id' => 'ig_c_4',
                    'text' => '@syahridhoa_ kamu bisa datang langsung ke bps pekanbaru yaa',
                    'username' => 'bps_palas',
                    'timestamp' => now()->subMinutes(39)->toIso8601String(),
                    'parent_id' => '18118706663037719',
                ],
                [
                    'id' => 'ig_c_5',
                    'text' => '@roberto_hamidi98 bisa datang ke kantor langsung yaa',
                    'username' => 'syahridhoa_',
                    'timestamp' => now()->subMinutes(20)->toIso8601String(),
                    'parent_id' => '18118706663037719',
                ],
            ],
        ], 200),
    ]);

    $syncService = app(InstagramThreadSyncService::class);
    $first = $syncService->syncTicketThread($bs1308);
    $second = $syncService->syncTicketThread($bs1308);

    expect($first['ok'])->toBeTrue();
    expect($first['own_synced'])->toBe(2);
    expect($first['other_synced'])->toBe(1);
    expect($second['own_synced'])->toBe(0);
    expect($second['other_synced'])->toBe(0);

    // Balasan resmi hanya menyebut @syahridhoa_, maka status BS1308 (@roberto_hamidi98) tetap baru!
    expect($bs1308->fresh()->status)->toBe('baru');

    $threadService = app(InstagramThreadService::class);
    $threadBs = $threadService->forTicket($bs1308->fresh());
    $threadXu = $threadService->forTicket($xu1306->fresh());

    // Kedua tiket sama-sama melihat seluruh 2 bubble tiket lama + 3 tanggapan (2 resmi IG + 1 balasan_pelapor ig_c_5).
    expect(count($threadBs['bubbles']))->toBe(2);
    expect(count($threadXu['bubbles']))->toBe(2);
    expect($threadService->threadResponses($bs1308->fresh()))->toHaveCount(3);
    expect($threadService->threadResponses($xu1306->fresh()))->toHaveCount(3);

    // Cek Bug 2: bubble @roberto_hamidi98 harus mengutip komentar @bps_palas (ig_c_2), bukan @syahridhoa_!
    $robertoBubble = collect($threadBs['bubbles'])->firstWhere('comment_id', '17916660204592215');
    expect($robertoBubble['reply_to']['kind'])->toBe('response');
    expect($robertoBubble['reply_to']['author_name'])->toBe('@bps_palas');
    expect($robertoBubble['reply_to']['excerpt'])->toContain('bisa ke web resmi kami yaa');

    // Cek Bug 3: panel Thread terkait di BS1308 menampilkan XU1306.
    expect($threadBs['related_tickets'])->toHaveCount(1);
    expect(collect($threadBs['related_tickets'])->pluck('ticket_number')->contains('I-1400/122026/XU1306'))->toBeTrue();
});

it('resolves reply_to for mention, no-mention, and never-commented mention cases', function () {
    config()->set('services.meta.ig_username', 'bps_palas');

    $root = seedInstagramTicket([
        'ticket_number' => 'I-1400/122026/XU1306',
        'external_id' => 'root_1',
        'ig_comment_id' => 'root_1',
        'ig_root_comment_id' => 'root_1',
        'ig_username' => 'syahridhoa_',
        'external_occurred_at' => now()->subHours(3),
    ]);

    $thread = InstagramThread::create([
        'media_id' => 'media_999',
        'top_level_comment_id' => 'root_1',
        'own_username' => 'bps_palas',
    ]);
    $root->forceFill(['instagram_thread_id' => $thread->id])->saveQuietly();

    $otherTicket = seedInstagramTicket([
        'ticket_number' => 'I-1400/122026/BS1308',
        'sequence' => 1309,
        'external_id' => 'child_1',
        'ig_comment_id' => 'child_1',
        'ig_parent_id' => 'root_1',
        'ig_root_comment_id' => 'root_1',
        'instagram_thread_id' => $thread->id,
        'ig_username' => 'roberto_hamidi98',
        'external_occurred_at' => now()->subHours(2),
    ]);

    $resolver = app(InstagramReplyQuoteResolver::class);

    // 1. Mention akun yang ada di thread -> kutip komentar tersebut.
    $resMention = $resolver->resolveForMessage($thread, '@roberto_hamidi98 halo kak', now()->subHour());
    expect($resMention['reply_to_ticket_id'])->toBe($otherTicket->id);

    // 2. Tanpa mention -> kutip top-level thread.
    $resNoMention = $resolver->resolveForMessage($thread, 'Terima kasih informasinya', now()->subHour());
    expect($resNoMention['reply_to_ticket_id'])->toBe($root->id);

    // 3. Mention akun yang belum pernah berkomentar -> fallback ke top-level thread.
    $resUnknown = $resolver->resolveForMessage($thread, '@akun_asing halo', now()->subHour());
    expect($resUnknown['reply_to_ticket_id'])->toBe($root->id);
});

it('blocks duplicate social reply without confirm_duplicate and allows it with confirm_duplicate', function () {
    Queue::fake();

    config()->set('services.meta.page_token', 'test-token');
    config()->set('services.meta.ig_username', 'bps_palas');
    config()->set('services.meta.graph_version', 'v19.0');

    $admin = User::factory()->create(['role' => 'admin']);
    $ticket = seedInstagramTicket([
        'status' => 'respon_awal',
        'ig_comment_id' => 'ig_root_200',
        'ig_root_comment_id' => 'ig_root_200',
        'ig_username' => 'roberto_hamidi98',
        'external_occurred_at' => now()->subHours(2),
    ]);

    $thread = InstagramThread::create([
        'media_id' => 'media_999',
        'top_level_comment_id' => 'ig_root_200',
        'own_username' => 'bps_palas',
    ]);
    $ticket->forceFill(['instagram_thread_id' => $thread->id])->saveQuietly();

    TicketResponse::create([
        'ticket_id' => $ticket->id,
        'instagram_thread_id' => $thread->id,
        'user_id' => $admin->id,
        'type' => 'respon_awal',
        'is_internal' => false,
        'is_system' => false,
        'message' => '@roberto_hamidi98 Sudah kami balas sebelumnya.',
        'email_status' => EmailStatus::Skipped,
        'sent_at' => now()->subMinutes(10),
    ]);

    Http::fake([
        'https://graph.facebook.com/v19.0/ig_root_200?*' => Http::response([
            'id' => 'ig_root_200',
            'text' => 'Halo min, kapan survei dimulai?',
            'username' => 'roberto_hamidi98',
            'timestamp' => now()->subHours(2)->toIso8601String(),
        ], 200),
        'https://graph.facebook.com/v19.0/ig_root_200/replies?*' => Http::response(['data' => []], 200),
    ]);

    // Tanpa confirm_duplicate -> ditolak 409.
    $this->actingAs($admin)
        ->postJson(route('dashboard.admin.incoming-reports.responses.store', ['ticket' => $ticket->id]), [
            'response_type' => 'respon_substantif',
            'response_message' => '@roberto_hamidi98 Ini balasan kedua untuk anda.',
        ])
        ->assertStatus(409)
        ->assertJsonPath('data.code', 'duplicate_social_reply');

    // Dengan confirm_duplicate = true -> diterima!
    $this->actingAs($admin)
        ->postJson(route('dashboard.admin.incoming-reports.responses.store', ['ticket' => $ticket->id]), [
            'response_type' => 'respon_substantif',
            'response_message' => '@roberto_hamidi98 Ini balasan kedua setelah konfirmasi.',
            'confirm_duplicate' => true,
        ])
        ->assertSuccessful();
});

it('prevents concurrent overlapping sends to the same Instagram thread via Redis lock', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $ticket = seedInstagramTicket([
        'ig_comment_id' => 'ig_lock_300',
        'ig_root_comment_id' => 'ig_lock_300',
    ]);

    $lock = Cache::lock('ig_thread_send:ig_lock_300', 15);
    expect($lock->get())->toBeTrue();

    try {
        $this->actingAs($admin)
            ->postJson(route('dashboard.admin.incoming-reports.responses.store', ['ticket' => $ticket->id]), [
                'response_type' => 'respon_awal',
                'response_message' => '@roberto_hamidi98 Balasan saat thread terkunci.',
            ])
            ->assertStatus(409)
            ->assertJsonPath('data.code', 'thread_locked');
    } finally {
        $lock->release();
    }
});

it('prevents duplicates on re-sync and matches Melati-sent replies by platform_reply_id', function () {
    config()->set('services.meta.page_token', 'test-token');
    config()->set('services.meta.ig_username', 'bps_palas');
    config()->set('services.meta.graph_version', 'v19.0');

    $admin = User::factory()->create(['role' => 'admin']);
    $ticket = seedInstagramTicket(['status' => 'respon_awal']);

    $melatiResponse = TicketResponse::create([
        'ticket_id' => $ticket->id,
        'user_id' => $admin->id,
        'type' => 'respon_awal',
        'is_internal' => false,
        'is_system' => false,
        'message' => '@roberto_hamidi98 Sudah kami catat.',
        'email_status' => EmailStatus::Skipped,
        'sent_at' => now()->subMinutes(20),
    ]);

    SocialReplyDelivery::create([
        'ticket_id' => $ticket->id,
        'ticket_response_id' => $melatiResponse->id,
        'platform' => 'instagram',
        'target_external_id' => 'ig_root_100',
        'status' => 'sent',
        'platform_reply_id' => 'ig_reply_melati_1',
        'ig_reply_id' => 'ig_reply_melati_1',
    ]);

    Http::fake([
        'https://graph.facebook.com/v19.0/ig_root_100?*' => Http::response([
            'id' => 'ig_root_100',
            'text' => 'Halo min, kapan survei dimulai?',
            'username' => 'roberto_hamidi98',
            'timestamp' => now()->subHours(2)->toIso8601String(),
        ], 200),
        'https://graph.facebook.com/v19.0/ig_root_100/replies?*' => Http::response([
            'data' => [
                [
                    'id' => 'ig_reply_melati_1',
                    'text' => '@roberto_hamidi98 Sudah kami catat.',
                    'username' => 'bps_palas',
                    'timestamp' => now()->subMinutes(20)->toIso8601String(),
                    'parent_id' => 'ig_root_100',
                ],
            ],
        ], 200),
    ]);

    $service = app(InstagramThreadSyncService::class);
    $first = $service->syncTicketThread($ticket);
    $second = $service->syncTicketThread($ticket);

    expect($first['own_synced'])->toBe(0);
    expect($second['own_synced'])->toBe(0);
    expect(TicketResponse::query()->where('ticket_id', $ticket->id)->count())->toBe(1);
    expect($melatiResponse->fresh()->ig_comment_id)->toBe('ig_reply_melati_1');
});

it('soft-flags comments deleted on Instagram without deleting them from history', function () {
    config()->set('services.meta.page_token', 'test-token');
    config()->set('services.meta.ig_username', 'bps_palas');
    config()->set('services.meta.graph_version', 'v19.0');

    $ticket = seedInstagramTicket(['status' => 'respon_awal']);

    $ownResponse = TicketResponse::create([
        'ticket_id' => $ticket->id,
        'user_id' => null,
        'type' => 'respon_awal',
        'is_internal' => false,
        'is_system' => false,
        'message' => 'Balasan yang nanti dihapus di IG',
        'ig_comment_id' => 'ig_reply_deleted_1',
        'ig_username' => 'bps_palas',
        'source' => 'instagram_direct',
        'email_status' => EmailStatus::Skipped,
        'sent_at' => now()->subMinutes(15),
    ]);

    Http::fake([
        'https://graph.facebook.com/v19.0/ig_root_100?*' => Http::response([
            'id' => 'ig_root_100',
            'text' => 'Halo min, kapan survei dimulai?',
            'username' => 'roberto_hamidi98',
            'timestamp' => now()->subHours(2)->toIso8601String(),
        ], 200),
        'https://graph.facebook.com/v19.0/ig_root_100/replies?*' => Http::response([
            'data' => [],
        ], 200),
    ]);

    $result = app(InstagramThreadSyncService::class)->syncTicketThread($ticket);

    expect($result['ok'])->toBeTrue();
    expect($result['deleted'])->toBe(1);
    expect($ownResponse->fresh()->ig_deleted_at)->not->toBeNull();
});
