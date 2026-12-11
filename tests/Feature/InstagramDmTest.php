<?php

use App\Enums\UserRole;
use App\Jobs\ProcessInstagramWebhookJob;
use App\Jobs\SendSocialPrivateReplyJob;
use App\Models\Channel;
use App\Models\CommentImportRun;
use App\Models\SocialReplyDelivery;
use App\Models\Ticket;
use App\Models\TicketResponse;
use App\Models\User;
use App\Services\Social\InstagramDmService;
use App\Services\Social\InstagramDmSyncService;
use App\Services\Social\PrivateReplyEligibility;
use App\Services\Social\Reply\MetaPrivateReplyService;
use App\Services\Social\ReplyChannelResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->admin = User::factory()->create(['role' => UserRole::Admin, 'is_active' => true]);
    $this->igChannel = Channel::firstOrCreate(
        ['slug' => 'sosial-media-instagram'],
        ['name' => 'Instagram', 'is_active' => true]
    );

    config()->set('services.meta.app_secret', 'test_app_secret_123');
    config()->set('services.meta.webhook_verify_token', 'test_verify_token_123');
    config()->set('services.meta.page_id', 'page_123');
    config()->set('services.meta.ig_user_id', 'ig_own_999');
    config()->set('services.meta.ig_username', 'bps_palas');
    config()->set('services.meta.page_token', 'test_page_token_xyz');
});

function signedInstagramWebhookHeaders(string $rawBody, string $secret = 'test_app_secret_123'): array
{
    return [
        'X-Hub-Signature-256' => 'sha256='.hash_hmac('sha256', $rawBody, $secret),
        'Content-Type' => 'application/json',
    ];
}

test('webhook GET verifies hub.verify_token and rejects wrong token', function () {
    $this->get('/webhooks/instagram?hub.mode=subscribe&hub.verify_token=wrong&hub.challenge=12345')
        ->assertForbidden();

    $this->get('/webhooks/instagram?hub.mode=subscribe&hub.verify_token=test_verify_token_123&hub.challenge=987654')
        ->assertOk()
        ->assertSeeText('987654');
});

test('webhook POST validates X-Hub-Signature-256 and dispatches ProcessInstagramWebhookJob', function () {
    Queue::fake();

    $payload = json_encode([
        'object' => 'instagram',
        'entry' => [[
            'id' => 'ig_own_999',
            'time' => 1765347600000,
            'messaging' => [[
                'sender' => ['id' => 'igsid_user_1'],
                'recipient' => ['id' => 'ig_own_999'],
                'timestamp' => 1765347600000,
                'message' => ['mid' => 'mid_sig_1', 'text' => 'Bagaimana cara mendapatkan data kemiskinan?'],
            ]],
        ]],
    ]);

    $this->call('POST', '/webhooks/instagram', [], [], [], [
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256=invalid',
        'CONTENT_TYPE' => 'application/json',
    ], $payload)->assertForbidden();

    $this->call('POST', '/webhooks/instagram', [], [], [], [
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $payload, 'test_app_secret_123'),
        'CONTENT_TYPE' => 'application/json',
    ], $payload)->assertOk();

    Queue::assertPushed(ProcessInstagramWebhookJob::class);
});

test('DM text payload creates classified ticket with WIB timestamp and is idempotent by mid', function () {
    Http::fake([
        'graph.facebook.com/*' => Http::sequence()
            ->push(['id' => 'page_123', 'access_token' => 'resolved_page_token'], 200)
            ->push(['id' => 'igsid_user_1', 'username' => 'syahridhoa_', 'name' => 'Syahridho'], 200),
    ]);

    // 2026-12-10T06:20:00Z = 13:20:00 WIB (1796883600000 ms)
    $tsMs = Carbon::create(2026, 12, 10, 6, 20, 0, 'UTC')->getTimestampMs();

    $event = [
        'sender' => ['id' => 'igsid_user_1'],
        'recipient' => ['id' => 'ig_own_999'],
        'timestamp' => $tsMs,
        'message' => [
            'mid' => 'mid_dm_001',
            'text' => 'Kalau mau tanya tentang data BPS dimana min?',
        ],
    ];

    $dmService = app(InstagramDmService::class);
    $first = $dmService->ingest($event);
    $second = $dmService->ingest($event);

    expect($first['status'])->toBe('created')
        ->and($second['status'])->toBe('duplicate');

    expect(Ticket::query()->count())->toBe(1);
    $ticket = Ticket::query()->first();

    expect($ticket->channel_type)->toBe('dm')
        ->and($ticket->sender_igsid)->toBe('igsid_user_1')
        ->and($ticket->ig_username)->toBe('syahridhoa_')
        ->and($ticket->external_id)->toBe('mid_dm_001')
        ->and($ticket->external_occurred_at->timezone('Asia/Jakarta')->format('Y-m-d H:i'))->toBe('2026-12-10 13:20');
});

test('echo from official account does not create ticket or reopen completed ticket', function () {
    $ticket = Ticket::create([
        'ticket_number' => 'I-1400/122026/DM01',
        'period' => '2026-12',
        'sequence' => 9001,
        'classification' => 'permintaan_informasi',
        'title' => 'Tanya data',
        'channel_id' => $this->igChannel->id,
        'source_app' => 'social_instagram',
        'channel_type' => 'dm',
        'sender_igsid' => 'igsid_user_2',
        'external_id' => 'mid_root_2',
        'external_author_handle' => 'user_2',
        'reporter_name' => '@user_2',
        'content' => 'Permisi mau tanya data',
        'status' => 'selesai',
        'completed_at' => now()->subHour(),
        'first_completed_at' => now()->subHour(),
        'has_been_completed' => true,
        'is_read' => true,
    ]);

    $result = app(InstagramDmService::class)->ingest([
        'sender' => ['id' => 'ig_own_999'],
        'recipient' => ['id' => 'igsid_user_2'],
        'timestamp' => now()->getTimestampMs(),
        'message' => [
            'mid' => 'mid_echo_direct_1',
            'text' => 'Silakan cek bps.go.id ya kak',
            'is_echo' => true,
        ],
    ]);

    expect($result['status'])->toBe('echo')
        ->and(Ticket::query()->count())->toBe(1)
        ->and($ticket->fresh()->status)->toBe('selesai')
        ->and(TicketResponse::query()->where('external_message_id', 'mid_echo_direct_1')->value('is_echo'))->toBeTrue();
});

test('follow-up DM from same sender appends to open ticket and reopens completed ticket', function () {
    Http::fake([
        'graph.facebook.com/*' => Http::response(['id' => 'igsid_user_3', 'username' => 'roberto_98', 'name' => 'Roberto'], 200),
    ]);

    $dmService = app(InstagramDmService::class);

    // 1. DM pertama membuat tiket baru
    $first = $dmService->ingest([
        'sender' => ['id' => 'igsid_user_3'],
        'recipient' => ['id' => 'ig_own_999'],
        'timestamp' => now()->subHours(4)->getTimestampMs(),
        'message' => ['mid' => 'mid_chain_1', 'text' => 'Bagaimana cara mengunduh publikasi BPS Riau?'],
    ]);
    expect($first['status'])->toBe('created');
    $ticket = Ticket::findOrFail($first['ticket_id']);

    // 2. DM susulan masuk ke tiket terbuka yang sama
    $second = $dmService->ingest([
        'sender' => ['id' => 'igsid_user_3'],
        'recipient' => ['id' => 'ig_own_999'],
        'timestamp' => now()->subHours(3)->getTimestampMs(),
        'message' => ['mid' => 'mid_chain_2', 'text' => 'Link-nya tidak bisa dibuka kak'],
    ]);
    expect($second['status'])->toBe('appended')
        ->and($second['ticket_id'])->toBe($ticket->id)
        ->and(Ticket::query()->count())->toBe(1);

    // 3. Jika tiket selesai, DM baru lebih mutakhir membuka kembali tiket
    $ticket->update([
        'status' => 'selesai',
        'completed_at' => now()->subHour(),
        'first_completed_at' => now()->subHour(),
        'has_been_completed' => true,
    ]);

    $third = $dmService->ingest([
        'sender' => ['id' => 'igsid_user_3'],
        'recipient' => ['id' => 'ig_own_999'],
        'timestamp' => now()->subMinutes(10)->getTimestampMs(),
        'message' => ['mid' => 'mid_chain_3', 'text' => 'Maaf kak mau tanya lagi soal tabel PDRB'],
    ]);
    expect($third['status'])->toBe('reopened')
        ->and($ticket->fresh()->status)->toBe('dibuka_kembali');
});

test('DM with attachment and no text does not crash', function () {
    Http::fake([
        'graph.facebook.com/*' => Http::response(['id' => 'igsid_att_1', 'username' => 'pelapor_att'], 200),
    ]);

    $result = app(InstagramDmService::class)->ingest([
        'sender' => ['id' => 'igsid_att_1'],
        'recipient' => ['id' => 'ig_own_999'],
        'timestamp' => now()->getTimestampMs(),
        'message' => [
            'mid' => 'mid_att_only_1',
            'attachments' => [
                ['type' => 'image', 'payload' => ['url' => 'https://example.test/image.jpg']],
            ],
        ],
    ]);

    expect($result['status'])->toBe('created');
    $ticket = Ticket::findOrFail($result['ticket_id']);
    expect($ticket->content)->toBe('[Lampiran]');
});

test('polling conversations paginates and remains idempotent with webhook', function () {
    Http::fake([
        'https://graph.facebook.com/v19.0/page_123/conversations*' => Http::sequence()
            ->push([
                'data' => [[
                    'id' => 'conv_1',
                    'participants' => ['data' => [['id' => 'igsid_poll_1', 'username' => 'poll_user', 'name' => 'Poll User'], ['id' => 'ig_own_999', 'username' => 'bps_palas']]],
                    'messages' => ['data' => [[
                        'id' => 'mid_poll_1',
                        'message' => 'Bagaimana cara mendapatkan data sensus ekonomi?',
                        'from' => ['id' => 'igsid_poll_1', 'username' => 'poll_user'],
                        'created_time' => now()->subMinutes(10)->toIso8601String(),
                    ]]],
                ]],
                'paging' => ['next' => 'https://graph.facebook.com/v19.0/page_123/conversations?after=cursor2'],
            ], 200)
            ->push([
                'data' => [[
                    'id' => 'conv_1',
                    'participants' => ['data' => [['id' => 'igsid_poll_1', 'username' => 'poll_user', 'name' => 'Poll User']]],
                    'messages' => ['data' => [[
                        'id' => 'mid_poll_1',
                        'message' => 'Bagaimana cara mendapatkan data sensus ekonomi?',
                        'from' => ['id' => 'igsid_poll_1', 'username' => 'poll_user'],
                        'created_time' => now()->subMinutes(10)->toIso8601String(),
                    ]]],
                ]],
            ], 200),
        'https://graph.facebook.com/v19.0/page_123*' => Http::response(['access_token' => 'resolved_page_token'], 200),
    ]);

    $sync = app(InstagramDmSyncService::class);
    $res = $sync->sync();

    expect($res['ok'])->toBeTrue()
        ->and($res['fetched'])->toBe(2)
        ->and($res['created'])->toBe(1)
        ->and($res['skipped'])->toBe(1)
        ->and(Ticket::query()->count())->toBe(1);
});

test('DM reply after 24 hour window is rejected with clear message', function () {
    Http::fake([
        'graph.facebook.com/*' => Http::response([
            'data' => [
                ['permission' => 'instagram_manage_messages', 'status' => 'granted'],
            ],
        ], 200),
    ]);

    $ticket = Ticket::create([
        'ticket_number' => 'I-1400/122026/DM24',
        'period' => '2026-12',
        'sequence' => 9002,
        'classification' => 'permintaan_informasi',
        'title' => 'Tanya data lama',
        'channel_id' => $this->igChannel->id,
        'source_app' => 'social_instagram',
        'channel_type' => 'dm',
        'sender_igsid' => 'igsid_old_24h',
        'external_id' => 'mid_old_24h',
        'external_occurred_at' => now()->subHours(26),
        'reporter_name' => '@old_user',
        'content' => 'Halo admin mau tanya data',
        'status' => 'baru',
        'is_read' => true,
    ]);

    $eligibility = app(PrivateReplyEligibility::class)->forTicket($ticket);
    expect($eligibility['eligible'])->toBeFalse()
        ->and($eligibility['expired'])->toBeTrue()
        ->and($eligibility['reason'])->toContain('24 jam');

    $response = TicketResponse::create([
        'ticket_id' => $ticket->id,
        'user_id' => $this->admin->id,
        'type' => 'respon_awal',
        'is_internal' => false,
        'is_system' => false,
        'message' => 'Halo kak, ini jawaban dari petugas BPS.',
        'sent_at' => now(),
    ]);

    $delivery = SocialReplyDelivery::create([
        'ticket_response_id' => $response->id,
        'platform' => 'instagram',
        'reply_channel' => 'dm',
        'status' => 'skipped',
        'dm_status' => 'pending',
        'idempotency_key' => 'social:'.$response->id.':instagram',
        'target_external_id' => 'igsid_old_24h',
        'queued_at' => now(),
    ]);

    (new SendSocialPrivateReplyJob($delivery->id))->handle(app(MetaPrivateReplyService::class));

    $delivery->refresh();
    expect($delivery->dm_status->value)->toBe('failed')
        ->and($delivery->dm_error_code)->toBe('dm_window_expired')
        ->and($delivery->dm_error_message)->toContain('24 jam');
});

test('sync records CommentImportRun with status success on empty response', function () {
    Http::fake([
        'https://graph.facebook.com/v19.0/page_123/conversations*' => Http::response(['data' => []], 200),
        'https://graph.facebook.com/v19.0/page_123*' => Http::response(['access_token' => 'resolved_page_token'], 200),
    ]);

    $sync = app(InstagramDmSyncService::class);

    $emptyRes = $sync->sync();
    expect($emptyRes['ok'])->toBeTrue()
        ->and($emptyRes['fetched'])->toBe(0);

    $payloadEmpty = CommentImportRun::statusPayloadFor('instagram_dm');
    expect($payloadEmpty['status'])->toBe('success')
        ->and($payloadEmpty['fetched'])->toBe(0)
        ->and($payloadEmpty['created'])->toBe(0)
        ->and($payloadEmpty['skipped'])->toBe(0)
        ->and($payloadEmpty['error_message'])->toBeNull();
});

test('sync records CommentImportRun with status failed and clear error on permission error', function () {
    Http::fake([
        'https://graph.facebook.com/v19.0/page_123/conversations*' => Http::response(['error' => ['code' => 200, 'message' => 'Missing instagram_manage_messages']], 403),
        'https://graph.facebook.com/v19.0/page_123*' => Http::response(['access_token' => 'resolved_page_token'], 200),
    ]);

    $sync = app(InstagramDmSyncService::class);
    $errRes = $sync->sync();
    expect($errRes['ok'])->toBeFalse()
        ->and($errRes['error'])->toContain('instagram_manage_messages');

    $payloadErr = CommentImportRun::statusPayloadFor('instagram_dm');
    expect($payloadErr['status'])->toBe('failed')
        ->and($payloadErr['error_message'])->toContain('instagram_manage_messages');
});

test('error 230 on profile fetch is cached, uses masked fallback name, and does not fail import', function () {
    Http::fake([
        'https://graph.facebook.com/v19.0/page_123*' => Http::response(['access_token' => 'resolved_page_token'], 200),
        'https://graph.facebook.com/v19.0/2346658942852485*' => Http::response(['error' => ['code' => 230, 'message' => 'Permission error']], 403),
    ]);

    $dmService = app(InstagramDmService::class);
    $res = $dmService->ingest([
        'sender' => ['id' => '2346658942852485'],
        'recipient' => ['id' => 'ig_own_999'],
        'timestamp' => now()->getTimestampMs(),
        'message' => ['mid' => 'mid_err230_1', 'text' => 'Bagaimana cara mendapatkan data inflasi terbaru?'],
    ]);

    expect($res['status'])->toBe('created');
    $ticket = Ticket::findOrFail($res['ticket_id']);
    expect($ticket->reporter_name)->toBe('Pengguna Instagram (…2485)')
        ->and($ticket->reporter_name)->not->toBe('2346658942852485');

    // DM kedua dari IGSID yang sama langsung tertaut ke tiket yang sama tanpa panggil profil lagi
    $res2 = $dmService->ingest([
        'sender' => ['id' => '2346658942852485'],
        'recipient' => ['id' => 'ig_own_999'],
        'timestamp' => now()->addMinute()->getTimestampMs(),
        'message' => ['mid' => 'mid_err230_2', 'text' => 'Mohon infonya min'],
    ]);

    expect($res2['status'])->toBe('appended')
        ->and($res2['ticket_id'])->toBe($ticket->id);

    $notif = DB::table('notifications')
        ->where('type', 'dm_masuk_tiket')
        ->first();
    expect($notif)->not->toBeNull();
});

test('private reply saves recipient_id as sender_igsid on ticket and links next DM', function () {
    Http::fake([
        'https://graph.facebook.com/v19.0/me/permissions*' => Http::response([
            'data' => [['permission' => 'instagram_manage_messages', 'status' => 'granted']],
        ], 200),
        'https://graph.facebook.com/v19.0/page_123*' => Http::response(['access_token' => 'resolved_page_token'], 200),
        'https://graph.facebook.com/v19.0/ig_own_999/messages' => Http::response([
            'message_id' => 'mid_pr_saved_1',
            'recipient_id' => 'igsid_from_pr_99',
        ], 200),
    ]);

    $ticket = Ticket::create([
        'ticket_number' => 'I-1400/122026/PR99',
        'period' => '2026-12',
        'sequence' => 9099,
        'classification' => 'permintaan_informasi',
        'title' => 'Komentar IG',
        'channel_id' => $this->igChannel->id,
        'source_app' => 'social_instagram',
        'channel_type' => 'comment',
        'external_id' => 'ig_comment_99',
        'ig_comment_id' => 'ig_comment_99',
        'ig_username' => 'pelapor_pr',
        'external_occurred_at' => now()->subHour(),
        'reporter_name' => '@pelapor_pr',
        'content' => 'Mau tanya data',
        'status' => 'respon_awal',
        'is_read' => true,
    ]);

    $response = TicketResponse::create([
        'ticket_id' => $ticket->id,
        'user_id' => $this->admin->id,
        'type' => 'respon_substantif',
        'is_internal' => false,
        'is_system' => false,
        'message' => 'Silakan cek DM ya kak.',
        'sent_at' => now(),
    ]);

    $delivery = SocialReplyDelivery::create([
        'ticket_response_id' => $response->id,
        'platform' => 'instagram',
        'reply_channel' => 'dm',
        'status' => 'skipped',
        'dm_status' => 'pending',
        'idempotency_key' => 'social:'.$response->id.':instagram',
        'target_external_id' => 'ig_comment_99',
        'queued_at' => now(),
    ]);

    (new SendSocialPrivateReplyJob($delivery->id))->handle(app(MetaPrivateReplyService::class));

    expect($ticket->fresh()->sender_igsid)->toBe('igsid_from_pr_99')
        ->and($response->fresh()->external_message_id)->toBe('mid_pr_saved_1');
});

test('ReplyChannelResolver enables Send API for DM bubble within 24h and sends messaging_type RESPONSE', function () {
    Http::fake([
        'graph.facebook.com/v19.0/me/permissions*' => Http::response([
            'data' => [['permission' => 'instagram_manage_messages', 'status' => 'granted']],
        ], 200),
        'graph.facebook.com/v19.0/page_123*' => Http::response(['access_token' => 'resolved_page_token'], 200),
        'graph.facebook.com/v19.0/ig_own_999/messages' => Http::response([
            'message_id' => 'mid_send_api_1',
            'recipient_id' => 'igsid_dm_active',
        ], 200),
    ]);

    $ticket = Ticket::create([
        'ticket_number' => 'I-1400/122026/KH99',
        'period' => '2026-12',
        'sequence' => 9101,
        'classification' => 'permintaan_informasi',
        'title' => 'Komentar + DM',
        'channel_id' => $this->igChannel->id,
        'source_app' => 'social_instagram',
        'channel_type' => 'comment',
        'external_id' => 'ig_comment_kh99',
        'ig_comment_id' => 'ig_comment_kh99',
        'ig_username' => 'syahridhoa_',
        'sender_igsid' => 'igsid_dm_active',
        'external_occurred_at' => now()->subDays(2),
        'reporter_name' => '@syahridhoa_',
        'content' => 'Tanya info',
        'status' => 'respon_awal',
        'is_read' => true,
    ]);

    $dmInbound = TicketResponse::create([
        'ticket_id' => $ticket->id,
        'user_id' => null,
        'type' => 'balasan_pelapor',
        'is_internal' => false,
        'is_system' => false,
        'is_echo' => false,
        'message' => 'kalau mau tanya tentang bps dimana min?',
        'ig_username' => 'syahridhoa_',
        'sender_igsid' => 'igsid_dm_active',
        'source' => 'instagram_dm',
        'channel_type' => 'dm',
        'external_message_id' => 'mid_in_kh99',
        'sent_at' => now()->subHours(2),
    ]);

    $resolved = app(ReplyChannelResolver::class)->resolve($ticket, null, $dmInbound);
    expect($resolved['default_channel'])->toBe('dm')
        ->and($resolved['dm']['available'])->toBeTrue()
        ->and($resolved['dm']['via'])->toBe('send_api')
        ->and($resolved['comment']['available'])->toBeTrue()
        ->and($resolved['both']['available'])->toBeTrue();

    // Kirim balasan DM
    $adminResp = TicketResponse::create([
        'ticket_id' => $ticket->id,
        'user_id' => $this->admin->id,
        'type' => 'respon_substantif',
        'is_internal' => false,
        'is_system' => false,
        'message' => 'tes balasan dm',
        'reply_to_id' => $dmInbound->id,
        'sent_at' => now(),
    ]);

    $delivery = SocialReplyDelivery::create([
        'ticket_response_id' => $adminResp->id,
        'platform' => 'instagram',
        'reply_channel' => 'dm',
        'status' => 'skipped',
        'dm_status' => 'pending',
        'idempotency_key' => 'social:'.$adminResp->id.':instagram',
        'target_external_id' => 'igsid_dm_active',
        'queued_at' => now(),
    ]);

    (new SendSocialPrivateReplyJob($delivery->id))->handle(app(MetaPrivateReplyService::class));

    Http::assertSent(fn ($req) => str_contains($req->url(), '/ig_own_999/messages')
        && $req['recipient']['id'] === 'igsid_dm_active'
        && $req['messaging_type'] === 'RESPONSE'
        && $req['message']['text'] === 'tes balasan dm');

    expect($delivery->fresh()->dm_message_id)->toBe('mid_send_api_1')
        ->and($adminResp->fresh()->external_message_id)->toBe('mid_send_api_1');

    // Echo dengan mid balasan tidak menggandakan pesan
    $echoRes = app(InstagramDmService::class)->ingest([
        'sender' => ['id' => 'ig_own_999'],
        'recipient' => ['id' => 'igsid_dm_active'],
        'timestamp' => now()->getTimestampMs(),
        'message' => ['mid' => 'mid_send_api_1', 'text' => 'tes balasan dm', 'is_echo' => true],
    ]);
    expect($echoRes['status'])->toBe('duplicate');
});

test('ReplyChannelResolver falls back to send_api when comment private reply is already used and inbound DM < 24h', function () {
    Http::fake([
        'graph.facebook.com/v19.0/me/permissions*' => Http::response([
            'data' => [['permission' => 'instagram_manage_messages', 'status' => 'granted']],
        ], 200),
    ]);

    $ticket = Ticket::create([
        'ticket_number' => 'I-1400/122026/PRFB',
        'period' => '2026-12',
        'sequence' => 9102,
        'classification' => 'permintaan_informasi',
        'title' => 'Komentar PR terpakai',
        'channel_id' => $this->igChannel->id,
        'source_app' => 'social_instagram',
        'channel_type' => 'comment',
        'external_id' => 'ig_comment_pr_used',
        'ig_comment_id' => 'ig_comment_pr_used',
        'ig_username' => 'syahridhoa_',
        'sender_igsid' => 'igsid_pr_used',
        'external_occurred_at' => now()->subDays(2),
        'reporter_name' => '@syahridhoa_',
        'content' => 'Tanya info',
        'status' => 'respon_awal',
        'is_read' => true,
    ]);

    $prevResp = TicketResponse::create([
        'ticket_id' => $ticket->id,
        'user_id' => $this->admin->id,
        'type' => 'respon_awal',
        'is_internal' => false,
        'is_system' => false,
        'message' => 'Balasan PR pertama',
        'sent_at' => now()->subDay(),
    ]);

    SocialReplyDelivery::create([
        'ticket_response_id' => $prevResp->id,
        'platform' => 'instagram',
        'reply_channel' => 'dm',
        'status' => 'skipped',
        'dm_status' => 'sent',
        'dm_message_id' => 'mid_old_pr',
        'idempotency_key' => 'social:'.$prevResp->id.':instagram',
        'target_external_id' => 'ig_comment_pr_used',
        'queued_at' => now()->subDay(),
    ]);

    // Tanpa DM < 24 jam -> DM nonaktif dengan alasan spesifik
    $beforeDm = app(ReplyChannelResolver::class)->resolve($ticket);
    expect($beforeDm['dm']['available'])->toBeFalse()
        ->and($beforeDm['dm']['reason'])->toContain('Private reply')
        ->and($beforeDm['both']['available'])->toBeFalse();

    // Setelah ada DM masuk < 24 jam -> DM tersedia lewat send_api!
    TicketResponse::create([
        'ticket_id' => $ticket->id,
        'user_id' => null,
        'type' => 'balasan_pelapor',
        'is_internal' => false,
        'is_system' => false,
        'is_echo' => false,
        'message' => 'DM baru masuk',
        'ig_username' => 'syahridhoa_',
        'sender_igsid' => 'igsid_pr_used',
        'source' => 'instagram_dm',
        'channel_type' => 'dm',
        'external_message_id' => 'mid_in_pr_used',
        'sent_at' => now()->subHours(2),
    ]);

    $afterDm = app(ReplyChannelResolver::class)->resolve($ticket);
    expect($afterDm['default_channel'])->toBe('comment')
        ->and($afterDm['dm']['available'])->toBeTrue()
        ->and($afterDm['dm']['via'])->toBe('send_api')
        ->and($afterDm['dm']['info'])->toContain('Private reply sudah terpakai')
        ->and($afterDm['both']['available'])->toBeTrue();
});

test('Send API error codes 2534022, 200, and 190 map to clear messages and do not mark sent', function () {
    Http::fake([
        'https://graph.facebook.com/v19.0/page_123*' => Http::response(['access_token' => 'resolved_page_token'], 200),
        'https://graph.facebook.com/v19.0/ig_own_999/messages' => Http::sequence()
            ->push(['error' => ['code' => 10, 'error_subcode' => 2534022, 'message' => 'Outside allowed window']], 400)
            ->push(['error' => ['code' => 200, 'message' => 'Missing instagram_manage_messages']], 403)
            ->push(['error' => ['code' => 190, 'message' => 'Invalid OAuth access token']], 401),
    ]);

    $service = app(MetaPrivateReplyService::class);

    $r1 = $service->sendDirectMessage('igsid_1', 'Tes 1');
    expect($r1->success)->toBeFalse()
        ->and($r1->errorMessage)->toContain('Jendela 24 jam');

    $r2 = $service->sendDirectMessage('igsid_1', 'Tes 2');
    expect($r2->success)->toBeFalse()
        ->and($r2->errorMessage)->toContain('instagram_manage_messages');

    $r3 = $service->sendDirectMessage('igsid_1', 'Tes 3');
    expect($r3->success)->toBeFalse()
        ->and($r3->errorMessage)->toContain('kedaluwarsa');
});

test('admin incoming report detail page renders ticket with DM responses and replyChannels', function () {
    $ticket = Ticket::create([
        'ticket_number' => 'I-1400/122026/KH64T',
        'period' => '2026-12',
        'sequence' => 9164,
        'classification' => 'permintaan_informasi',
        'title' => 'Tiket dengan DM',
        'channel_id' => $this->igChannel->id,
        'source_app' => 'social_instagram',
        'channel_type' => 'comment',
        'external_id' => 'ig_comment_kh64t',
        'ig_comment_id' => 'ig_comment_kh64t',
        'ig_username' => 'syahridhoa_',
        'sender_igsid' => 'igsid_kh64t',
        'external_occurred_at' => now()->subHours(5),
        'reporter_name' => '@syahridhoa_',
        'content' => 'Pertanyaan awal',
        'status' => 'respon_awal',
        'is_read' => true,
    ]);

    TicketResponse::create([
        'ticket_id' => $ticket->id,
        'user_id' => null,
        'type' => 'balasan_pelapor',
        'is_internal' => false,
        'is_system' => false,
        'is_echo' => false,
        'message' => 'DM lanjutan',
        'ig_username' => 'syahridhoa_',
        'sender_igsid' => 'igsid_kh64t',
        'source' => 'instagram_dm',
        'channel_type' => 'dm',
        'external_message_id' => 'mid_kh64t_1',
        'sent_at' => now()->subHour(),
    ]);

    $this->actingAs($this->admin)
        ->get('/dashboard/admin/incoming-reports/'.$ticket->ticket_number)
        ->assertOk();
});
