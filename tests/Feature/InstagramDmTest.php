<?php

use App\Enums\UserRole;
use App\Jobs\ProcessInstagramWebhookJob;
use App\Jobs\SendSocialPrivateReplyJob;
use App\Jobs\SendSocialReplyJob;
use App\Models\Channel;
use App\Models\CommentImportRun;
use App\Models\SocialReplyDelivery;
use App\Models\Ticket;
use App\Models\TicketResponse;
use App\Models\User;
use App\Services\Social\InstagramDmService;
use App\Services\Social\InstagramDmSyncService;
use App\Services\Social\InstagramDuplicateReplyGuard;
use App\Services\Social\PrivateReplyEligibility;
use App\Services\Social\Reply\MetaPrivateReplyService;
use App\Services\Social\Reply\SocialCommentReplierResolver;
use App\Services\Social\ReplyChannelResolver;
use App\Support\TicketResponsePayload;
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

test('follow-up DM from same sender appends to open ticket within window and creates new ticket when completed', function () {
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

    // 2. DM susulan (2 jam kemudian) masuk ke tiket terbuka yang sama
    $second = $dmService->ingest([
        'sender' => ['id' => 'igsid_user_3'],
        'recipient' => ['id' => 'ig_own_999'],
        'timestamp' => now()->subHours(2)->getTimestampMs(),
        'message' => ['mid' => 'mid_chain_2', 'text' => 'Link-nya tidak bisa dibuka kak'],
    ]);
    expect($second['status'])->toBe('appended')
        ->and($second['ticket_id'])->toBe($ticket->id)
        ->and(Ticket::query()->count())->toBe(1);

    // 3. Jika tiket selesai, DM baru membuat tiket baru dengan parent_ticket_id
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
    expect($third['status'])->toBe('created')
        ->and($third['ticket_id'])->not->toBe($ticket->id)
        ->and($ticket->fresh()->status)->toBe('selesai');

    $newTicket = Ticket::findOrFail($third['ticket_id']);
    expect($newTicket->parent_ticket_id)->toBe($ticket->id)
        ->and($newTicket->status)->toBe('baru')
        ->and($newTicket->is_read)->toBeFalse();

    $systemNote = TicketResponse::query()
        ->where('ticket_id', $ticket->id)
        ->where('is_system', true)
        ->latest('id')
        ->first();
    expect($systemNote)->not->toBeNull()
        ->and($systemNote->message)->toContain($newTicket->ticket_number);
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
        'https://graph.facebook.com/v19.0/page_123*' => Http::response(['access_token' => 'resolved_page_token'], 200),
        'https://graph.facebook.com/v19.0/ig_own_999/messages' => Http::response([
            'error' => ['code' => 10, 'error_subcode' => 2534022, 'message' => 'Outside allowed window (24 hour)'],
        ], 400),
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
        ->and($delivery->dm_error_code)->toBe('10')
        ->and($delivery->dm_error_subcode)->toBe(2534022)
        ->and($delivery->dm_error_message)->toContain('di luar jendela pengiriman');

    Http::assertSent(fn ($req) => str_contains($req->url(), '/ig_own_999/messages')
        && $req['messaging_type'] === 'MESSAGE_TAG'
        && ($req['tag'] ?? null) === 'HUMAN_AGENT');
});

test('DM outside 24h sends MESSAGE_TAG HUMAN_AGENT when flag is enabled and succeeds when Meta accepts', function () {
    config()->set('services.meta.use_human_agent_tag', true);

    Http::fake([
        'https://graph.facebook.com/v19.0/page_123*' => Http::response(['access_token' => 'resolved_page_token'], 200),
        'https://graph.facebook.com/v19.0/ig_own_999/messages' => Http::response([
            'recipient_id' => 'igsid_human_agent',
            'message_id' => 'mid_human_agent_1',
        ], 200),
    ]);

    $ticket = Ticket::create([
        'ticket_number' => 'I-1400/122026/HA01',
        'period' => '2026-12',
        'sequence' => 9110,
        'classification' => 'permintaan_informasi',
        'title' => 'Tanya data > 24 jam',
        'channel_id' => $this->igChannel->id,
        'source_app' => 'social_instagram',
        'channel_type' => 'dm',
        'sender_igsid' => 'igsid_human_agent',
        'external_id' => 'mid_in_ha_1',
        'external_occurred_at' => now()->subDays(3),
        'reporter_name' => '@ha_user',
        'content' => 'Halo admin',
        'status' => 'baru',
        'is_read' => true,
    ]);

    $response = TicketResponse::create([
        'ticket_id' => $ticket->id,
        'user_id' => $this->admin->id,
        'type' => 'respon_awal',
        'is_internal' => false,
        'is_system' => false,
        'message' => 'Balasan dengan Human Agent tag.',
        'sent_at' => now(),
    ]);

    $delivery = SocialReplyDelivery::create([
        'ticket_response_id' => $response->id,
        'platform' => 'instagram',
        'reply_channel' => 'dm',
        'status' => 'skipped',
        'dm_status' => 'pending',
        'idempotency_key' => 'social:'.$response->id.':instagram',
        'target_external_id' => 'igsid_human_agent',
        'queued_at' => now(),
    ]);

    (new SendSocialPrivateReplyJob($delivery->id))->handle(app(MetaPrivateReplyService::class));

    $delivery->refresh();
    expect($delivery->dm_status->value)->toBe('sent')
        ->and($delivery->dm_message_id)->toBe('mid_human_agent_1');

    Http::assertSent(fn ($req) => str_contains($req->url(), '/ig_own_999/messages')
        && $req['messaging_type'] === 'MESSAGE_TAG'
        && ($req['tag'] ?? null) === 'HUMAN_AGENT');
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

    // Tanpa DM < 24 jam -> DM tetap tersedia dengan warning non-blocking
    $beforeDm = app(ReplyChannelResolver::class)->resolve($ticket);
    expect($beforeDm['dm']['available'])->toBeTrue()
        ->and(implode(' ', $beforeDm['dm']['warnings']))->toContain('sudah pernah dibalas lewat DM')
        ->and($beforeDm['both']['available'])->toBeTrue();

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
    expect($afterDm['default_channel'])->toBe('both')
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
        ->and($r1->errorMessage)->toContain('di luar jendela pengiriman');

    $r2 = $service->sendDirectMessage('igsid_1', 'Tes 2');
    expect($r2->success)->toBeFalse()
        ->and($r2->errorMessage)->toContain('App Meta belum punya izin mengirim DM');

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

test('default channel is comment without inbound DM and both when inbound DM is within 7d with Human Agent', function () {
    Http::fake([
        'graph.facebook.com/v19.0/me/permissions*' => Http::response([
            'data' => [['permission' => 'instagram_manage_messages', 'status' => 'granted']],
        ], 200),
    ]);

    $ticket = Ticket::create([
        'ticket_number' => 'I-1400/122026/DEF1',
        'period' => '2026-12',
        'sequence' => 9120,
        'classification' => 'permintaan_informasi',
        'title' => 'Komentar tanpa DM',
        'channel_id' => $this->igChannel->id,
        'source_app' => 'social_instagram',
        'channel_type' => 'comment',
        'external_id' => 'ig_comment_def_1',
        'ig_comment_id' => 'ig_comment_def_1',
        'ig_username' => 'syahridhoa_',
        'sender_igsid' => 'igsid_def_1',
        'external_occurred_at' => now()->subDay(),
        'reporter_name' => '@syahridhoa_',
        'content' => 'Halo admin',
        'status' => 'baru',
        'is_read' => true,
    ]);

    $withoutDm = app(ReplyChannelResolver::class)->resolve($ticket);
    expect($withoutDm['default_channel'])->toBe('comment');

    TicketResponse::create([
        'ticket_id' => $ticket->id,
        'user_id' => null,
        'type' => 'balasan_pelapor',
        'is_internal' => false,
        'is_system' => false,
        'is_echo' => false,
        'message' => 'DM masuk 3 hari lalu',
        'ig_username' => 'syahridhoa_',
        'sender_igsid' => 'igsid_def_1',
        'source' => 'instagram_dm',
        'channel_type' => 'dm',
        'external_message_id' => 'mid_def_in_1',
        'sent_at' => now()->subDays(3),
    ]);

    config()->set('services.meta.use_human_agent_tag', true);
    $withDmHumanAgent = app(ReplyChannelResolver::class)->resolve($ticket);
    expect($withDmHumanAgent['default_channel'])->toBe('both');
});

test('Balas di komentar button creates a new comment reply with same text and marks failed DM bubble', function () {
    Http::fake([
        'https://graph.facebook.com/v19.0/page_123*' => Http::response(['access_token' => 'resolved_page_token'], 200),
        'https://graph.facebook.com/v19.0/ig_comment_fb_1/replies' => Http::response(['id' => 'ig_reply_fallback_1'], 200),
    ]);

    $ticket = Ticket::create([
        'ticket_number' => 'I-1400/122026/FBK1',
        'period' => '2026-12',
        'sequence' => 9121,
        'classification' => 'permintaan_informasi',
        'title' => 'Komentar IG gagal DM',
        'channel_id' => $this->igChannel->id,
        'source_app' => 'social_instagram',
        'channel_type' => 'comment',
        'external_id' => 'ig_comment_fb_1',
        'ig_comment_id' => 'ig_comment_fb_1',
        'ig_username' => 'syahridhoa_',
        'sender_igsid' => 'igsid_fb_1',
        'external_occurred_at' => now()->subHour(),
        'reporter_name' => '@syahridhoa_',
        'content' => 'Tanya layanan',
        'status' => 'respon_awal',
        'is_read' => true,
    ]);

    $failedResp = TicketResponse::create([
        'ticket_id' => $ticket->id,
        'user_id' => $this->admin->id,
        'type' => 'respon_awal',
        'is_internal' => false,
        'is_system' => false,
        'message' => 'Silakan kunjungi website resmi kami ya kak.',
        'sent_at' => now()->subMinutes(10),
    ]);

    $failedDelivery = SocialReplyDelivery::create([
        'ticket_response_id' => $failedResp->id,
        'platform' => 'instagram',
        'reply_channel' => 'dm',
        'status' => 'skipped',
        'dm_status' => 'failed',
        'dm_error_code' => '10',
        'dm_error_message' => 'Instagram menolak DM.',
        'idempotency_key' => 'social:'.$failedResp->id.':instagram',
        'target_external_id' => 'ig_comment_fb_1',
        'queued_at' => now()->subMinutes(10),
    ]);

    $this->actingAs($this->admin)
        ->post(route('dashboard.admin.incoming-reports.responses.resend-social', [
            'ticket' => $ticket->id,
            'response' => $failedResp->id,
        ]), ['channel' => 'comment'])
        ->assertSessionHasNoErrors()
        ->assertSessionHas('flash.success');

    $newResp = TicketResponse::query()->where('source_response_id', $failedResp->id)->first();
    expect($newResp)->not->toBeNull()
        ->and($newResp->message)->toBe('Silakan kunjungi website resmi kami ya kak.');

    $newDelivery = SocialReplyDelivery::query()->where('ticket_response_id', $newResp->id)->first();
    expect($newDelivery)->not->toBeNull()
        ->and($newDelivery->reply_channel)->toBe('comment')
        ->and($newDelivery->status->value)->toBe('sent')
        ->and($newDelivery->ig_reply_id)->toBe('ig_reply_fallback_1');

    Http::assertSent(fn ($req) => str_contains($req->url(), '/ig_comment_fb_1/replies')
        && str_contains((string) ($req['message'] ?? ''), 'Silakan kunjungi website resmi kami ya kak.'));

    $failedResp->refresh();
    $payload = TicketResponsePayload::from($failedResp, $ticket);
    expect($payload['resent_via_comment'])->toBeTrue();
});

test('long comment reply over 2200 characters is automatically split into numbered sequential requests', function () {
    Http::fake([
        'https://graph.facebook.com/v19.0/page_123*' => Http::response(['access_token' => 'resolved_page_token'], 200),
        'https://graph.facebook.com/v19.0/ig_comment_long_1/replies' => Http::sequence()
            ->push(['id' => 'ig_reply_part_1'], 200)
            ->push(['id' => 'ig_reply_part_2'], 200),
    ]);

    $ticket = Ticket::create([
        'ticket_number' => 'I-1400/122026/LNG1',
        'period' => '2026-12',
        'sequence' => 9122,
        'classification' => 'permintaan_informasi',
        'title' => 'Pesan panjang IG',
        'channel_id' => $this->igChannel->id,
        'source_app' => 'social_instagram',
        'channel_type' => 'comment',
        'external_id' => 'ig_comment_long_1',
        'ig_comment_id' => 'ig_comment_long_1',
        'ig_username' => 'syahridhoa_',
        'external_occurred_at' => now()->subHour(),
        'reporter_name' => '@syahridhoa_',
        'content' => 'Jelaskan secara lengkap',
        'status' => 'respon_awal',
        'is_read' => true,
    ]);

    $sentence = 'Informasi layanan statistik BPS Provinsi Riau tersedia melalui portal resmi kami setiap hari kerja. ';
    $longText = str_repeat($sentence, 30); // > 2.900 karakter

    $response = TicketResponse::create([
        'ticket_id' => $ticket->id,
        'user_id' => $this->admin->id,
        'type' => 'respon_awal',
        'is_internal' => false,
        'is_system' => false,
        'message' => $longText,
        'sent_at' => now(),
    ]);

    $delivery = SocialReplyDelivery::create([
        'ticket_response_id' => $response->id,
        'platform' => 'instagram',
        'reply_channel' => 'comment',
        'status' => 'pending',
        'idempotency_key' => 'social:'.$response->id.':instagram',
        'target_external_id' => 'ig_comment_long_1',
        'queued_at' => now(),
    ]);

    (new SendSocialReplyJob($delivery->id))->handle(app(SocialCommentReplierResolver::class));

    $delivery->refresh();
    expect($delivery->status->value)->toBe('sent');

    $replyRequests = collect(Http::recorded())
        ->filter(fn ($pair) => str_contains($pair[0]->url(), '/ig_comment_long_1/replies'))
        ->values();

    expect($replyRequests)->toHaveCount(2)
        ->and((string) $replyRequests[0][0]['message'])->toStartWith('1/2 ')
        ->and((string) $replyRequests[1][0]['message'])->toStartWith('2/2 ')
        ->and(mb_strlen((string) $replyRequests[0][0]['message']))->toBeLessThanOrEqual(2200)
        ->and(mb_strlen((string) $replyRequests[1][0]['message']))->toBeLessThanOrEqual(2200);
});

test('DM after 25 hours creates a new ticket with parent_ticket_id, restarts SLA, and appends rapid follow-up to new ticket', function () {
    Http::fake([
        'graph.facebook.com/*' => Http::response(['id' => 'igsid_25h', 'username' => 'pelapor_25h', 'name' => 'Pelapor 25h'], 200),
    ]);

    config()->set('services.meta.new_ticket_after_hours', 24);
    $dmService = app(InstagramDmService::class);

    $t1 = now()->subHours(26);
    $first = $dmService->ingest([
        'sender' => ['id' => 'igsid_25h'],
        'recipient' => ['id' => 'ig_own_999'],
        'timestamp' => $t1->getTimestampMs(),
        'message' => ['mid' => 'mid_25h_1', 'text' => 'Bagaimana cara mengajukan permintaan data mikro?'],
    ]);
    expect($first['status'])->toBe('created');
    $oldTicket = Ticket::findOrFail($first['ticket_id']);

    // 25 jam kemudian -> tiket baru
    $t2 = $t1->copy()->addHours(25);
    $second = $dmService->ingest([
        'sender' => ['id' => 'igsid_25h'],
        'recipient' => ['id' => 'ig_own_999'],
        'timestamp' => $t2->getTimestampMs(),
        'message' => ['mid' => 'mid_25h_2', 'text' => 'Permisi min mau lanjut tanya syarat surat pengantarnya'],
    ]);
    expect($second['status'])->toBe('created')
        ->and($second['ticket_id'])->not->toBe($oldTicket->id);

    $newTicket = Ticket::findOrFail($second['ticket_id']);
    expect($newTicket->parent_ticket_id)->toBe($oldTicket->id)
        ->and($newTicket->status)->toBe('baru')
        ->and($newTicket->last_inbound_dm_at)->not->toBeNull();

    // Duplikat webhook dengan mid yang sama -> tidak membuat tiket ganda
    $dup = $dmService->ingest([
        'sender' => ['id' => 'igsid_25h'],
        'recipient' => ['id' => 'ig_own_999'],
        'timestamp' => $t2->getTimestampMs(),
        'message' => ['mid' => 'mid_25h_2', 'text' => 'Permisi min mau lanjut tanya syarat surat pengantarnya'],
    ]);
    expect($dup['status'])->toBe('duplicate')
        ->and(Ticket::query()->where('sender_igsid', 'igsid_25h')->count())->toBe(2);

    // DM beruntun 2 menit kemudian -> masuk ke tiket baru yang sama
    $third = $dmService->ingest([
        'sender' => ['id' => 'igsid_25h'],
        'recipient' => ['id' => 'ig_own_999'],
        'timestamp' => $t2->copy()->addMinutes(2)->getTimestampMs(),
        'message' => ['mid' => 'mid_25h_3', 'text' => 'Apakah bisa dikirim via email saja?'],
    ]);
    expect($third['status'])->toBe('appended')
        ->and($third['ticket_id'])->toBe($newTicket->id)
        ->and(Ticket::query()->where('sender_igsid', 'igsid_25h')->count())->toBe(2);
});

test('dm_window_expires_at respects 24h vs 7d Human Agent flag', function () {
    Http::fake([
        'graph.facebook.com/*' => Http::response(['id' => 'igsid_win_1', 'username' => 'win_user'], 200),
    ]);

    $dmService = app(InstagramDmService::class);
    $at = now()->startOfMinute();

    config()->set('services.meta.use_human_agent_tag', false);
    $r24 = $dmService->ingest([
        'sender' => ['id' => 'igsid_win_1'],
        'recipient' => ['id' => 'ig_own_999'],
        'timestamp' => $at->getTimestampMs(),
        'message' => ['mid' => 'mid_win_24', 'text' => 'Bagaimana cara mendapatkan data inflasi bulanan Riau?'],
    ]);
    $t24 = Ticket::findOrFail($r24['ticket_id']);
    expect((int) round($t24->last_inbound_dm_at->diffInHours($t24->dm_window_expires_at)))->toBe(24);

    config()->set('services.meta.use_human_agent_tag', true);
    $r7d = $dmService->ingest([
        'sender' => ['id' => 'igsid_win_2'],
        'recipient' => ['id' => 'ig_own_999'],
        'timestamp' => $at->getTimestampMs(),
        'message' => ['mid' => 'mid_win_7d', 'text' => 'Bagaimana cara mendapatkan data kemiskinan tahunan Riau?'],
    ]);
    $t7d = Ticket::findOrFail($r7d['ticket_id']);
    expect((int) round($t7d->last_inbound_dm_at->diffInDays($t7d->dm_window_expires_at)))->toBe(7);
});

test('legacy ticket with null last_inbound_dm_at and substantive reply rule respects config flag', function () {
    Http::fake([
        'graph.facebook.com/*' => Http::response(['id' => 'igsid_sub_1', 'username' => 'sub_user'], 200),
    ]);

    $commentTicket = Ticket::create([
        'ticket_number' => 'I-1400/122026/SUB1',
        'period' => '2026-12',
        'sequence' => 9130,
        'classification' => 'permintaan_informasi',
        'title' => 'Komentar lama',
        'channel_id' => $this->igChannel->id,
        'source_app' => 'social_instagram',
        'channel_type' => 'comment',
        'external_id' => 'ig_comment_sub_1',
        'ig_comment_id' => 'ig_comment_sub_1',
        'ig_username' => 'sub_user',
        'sender_igsid' => 'igsid_sub_1',
        'last_inbound_dm_at' => null,
        'dm_window_expires_at' => null,
        'external_occurred_at' => now()->subDays(3),
        'reporter_name' => '@sub_user',
        'content' => 'Tanya layanan BPS',
        'status' => 'respon_substantif',
        'is_read' => true,
    ]);

    TicketResponse::create([
        'ticket_id' => $commentTicket->id,
        'user_id' => $this->admin->id,
        'type' => 'respon_substantif',
        'is_internal' => false,
        'is_system' => false,
        'is_echo' => false,
        'message' => 'Jawaban substantif dari admin.',
        'sent_at' => now()->subHours(2),
    ]);

    $dmService = app(InstagramDmService::class);

    // Flag nonaktif -> menempel di tiket lama dan mengisi last_inbound_dm_at
    config()->set('services.meta.new_ticket_after_substantive_reply', false);
    $resOff = $dmService->ingest([
        'sender' => ['id' => 'igsid_sub_1'],
        'recipient' => ['id' => 'ig_own_999'],
        'timestamp' => now()->subHour()->getTimestampMs(),
        'message' => ['mid' => 'mid_sub_off_1', 'text' => 'Bagaimana cara daftar pelayanan online?'],
    ]);
    expect($resOff['status'])->toBe('appended')
        ->and($resOff['ticket_id'])->toBe($commentTicket->id)
        ->and($commentTicket->fresh()->last_inbound_dm_at)->not->toBeNull();

    // Flag aktif -> DM baru setelah Respon Substantif membuat tiket baru
    config()->set('services.meta.new_ticket_after_substantive_reply', true);
    $resOn = $dmService->ingest([
        'sender' => ['id' => 'igsid_sub_1'],
        'recipient' => ['id' => 'ig_own_999'],
        'timestamp' => now()->subMinutes(10)->getTimestampMs(),
        'message' => ['mid' => 'mid_sub_on_1', 'text' => 'Bagaimana cara mengunduh data mikro?'],
    ]);
    expect($resOn['status'])->toBe('created')
        ->and($resOn['ticket_id'])->not->toBe($commentTicket->id);

    $newTicket = Ticket::findOrFail($resOn['ticket_id']);
    expect($newTicket->parent_ticket_id)->toBe($commentTicket->id)
        ->and(TicketResponse::query()->where('ticket_id', $newTicket->id)->where('is_system', true)->value('message'))
        ->toContain('Respon Substantif');
});

test('instagram:backfill-dm-windows supports dry-run and is idempotent', function () {
    $ticket = Ticket::create([
        'ticket_number' => 'I-1400/122026/BF01',
        'period' => '2026-12',
        'sequence' => 9131,
        'classification' => 'permintaan_informasi',
        'title' => 'Tiket lama tanpa backfill',
        'channel_id' => $this->igChannel->id,
        'source_app' => 'social_instagram',
        'channel_type' => 'comment',
        'external_id' => 'ig_comment_bf_1',
        'ig_username' => 'bf_user',
        'sender_igsid' => null,
        'last_inbound_dm_at' => null,
        'dm_window_expires_at' => null,
        'reporter_name' => '@bf_user',
        'content' => 'Halo',
        'status' => 'respon_awal',
        'is_read' => true,
    ]);

    $dmTime = now()->subHours(3)->startOfSecond();
    TicketResponse::create([
        'ticket_id' => $ticket->id,
        'user_id' => null,
        'type' => 'balasan_pelapor',
        'is_internal' => false,
        'is_system' => false,
        'is_echo' => false,
        'message' => 'DM masuk lama',
        'ig_username' => 'bf_user',
        'sender_igsid' => 'igsid_bf_1',
        'source' => 'instagram_dm',
        'channel_type' => 'dm',
        'external_message_id' => 'mid_bf_1',
        'sent_at' => $dmTime,
    ]);

    // Dry-run tidak mengubah data
    $this->artisan('instagram:backfill-dm-windows', ['--dry-run' => true])
        ->assertSuccessful()
        ->expectsOutputToContain('Diperbarui: 1 tiket');
    expect($ticket->fresh()->sender_igsid)->toBeNull()
        ->and($ticket->fresh()->last_inbound_dm_at)->toBeNull();

    // Eksekusi nyata mengisi data
    $this->artisan('instagram:backfill-dm-windows')
        ->assertSuccessful()
        ->expectsOutputToContain('Diperbarui: 1 tiket');
    $fresh = $ticket->fresh();
    expect($fresh->sender_igsid)->toBe('igsid_bf_1')
        ->and($fresh->last_inbound_dm_at)->not->toBeNull()
        ->and($fresh->dm_window_expires_at)->not->toBeNull();

    // Eksekusi kedua idempoten (0 diperbarui)
    $this->artisan('instagram:backfill-dm-windows')
        ->assertSuccessful()
        ->expectsOutputToContain('Diperbarui: 0 tiket');
});

test('webhook, polling, and syncThread all route inbound DM through ResolveInstagramDmTicket', function () {
    config()->set('services.meta.new_ticket_after_substantive_reply', true);

    $existing = Ticket::create([
        'ticket_number' => 'I-1400/122026/SYN1',
        'period' => '2026-12',
        'sequence' => 9132,
        'classification' => 'permintaan_informasi',
        'title' => 'Tiket untuk syncThread',
        'channel_id' => $this->igChannel->id,
        'source_app' => 'social_instagram',
        'channel_type' => 'comment',
        'external_id' => 'ig_comment_syn_1',
        'ig_comment_id' => 'ig_comment_syn_1',
        'ig_username' => 'syn_user',
        'sender_igsid' => 'igsid_syn_1',
        'reporter_name' => '@syn_user',
        'content' => 'Tanya data',
        'status' => 'respon_substantif',
        'is_read' => true,
    ]);

    TicketResponse::create([
        'ticket_id' => $existing->id,
        'user_id' => $this->admin->id,
        'type' => 'respon_substantif',
        'is_internal' => false,
        'is_system' => false,
        'is_echo' => false,
        'message' => 'Sudah dijawab substantif.',
        'sent_at' => now()->subHours(2),
    ]);

    Http::fake([
        'https://graph.facebook.com/v19.0/page_123/conversations*' => Http::response([
            'data' => [[
                'id' => 'conv_syn_1',
                'participants' => ['data' => [
                    ['id' => 'igsid_syn_1', 'username' => 'syn_user', 'name' => 'Syn User'],
                    ['id' => 'ig_own_999', 'username' => 'bps_palas'],
                ]],
                'messages' => ['data' => [[
                    'id' => 'mid_syn_dm_1',
                    'message' => 'Bagaimana cara mengajukan permintaan tabel baru?',
                    'from' => ['id' => 'igsid_syn_1', 'username' => 'syn_user'],
                    'created_time' => now()->subMinutes(5)->toIso8601String(),
                ]]],
            ]],
        ], 200),
        'https://graph.facebook.com/v19.0/page_123?*' => Http::response(['access_token' => 'resolved_page_token'], 200),
        'https://graph.facebook.com/v19.0/ig_comment_syn_1*' => Http::response([
            'id' => 'ig_comment_syn_1',
            'text' => 'Tanya data',
            'username' => 'syn_user',
            'replies' => ['data' => []],
        ], 200),
        'graph.facebook.com/*' => Http::response(['id' => 'igsid_syn_1', 'username' => 'syn_user'], 200),
    ]);

    $this->actingAs($this->admin)
        ->post(route('dashboard.admin.incoming-reports.sync-thread', ['ticket' => $existing->id]))
        ->assertSessionHasNoErrors();

    $createdViaSync = Ticket::query()->where('parent_ticket_id', $existing->id)->first();
    expect($createdViaSync)->not->toBeNull()
        ->and($createdViaSync->external_id)->toBe('mid_syn_dm_1');
});

test('ReplyChannelResolver detects recent inbound DM stored on a separate DM ticket and uses RESPONSE', function () {
    Http::fake([
        'graph.facebook.com/v19.0/me/permissions*' => Http::response([
            'data' => [['permission' => 'instagram_manage_messages', 'status' => 'granted']],
        ], 200),
    ]);

    // Tiket DM baru dari pengirim yang sama 45 menit lalu (tersimpan di tabel tickets)
    Ticket::create([
        'ticket_number' => 'I-1400/122026/TU27',
        'period' => '2026-12',
        'sequence' => 9140,
        'classification' => 'permintaan_informasi',
        'title' => 'DM baru hari ini',
        'channel_id' => $this->igChannel->id,
        'source_app' => 'social_instagram',
        'channel_type' => 'dm',
        'external_id' => 'mid_tu27_in_1',
        'sender_igsid' => 'igsid_shared_24h',
        'ig_username' => 'syahridhoa_',
        'last_inbound_dm_at' => now()->subMinutes(45),
        'dm_window_expires_at' => now()->addDays(7),
        'external_occurred_at' => now()->subMinutes(45),
        'reporter_name' => '@syahridhoa_',
        'content' => 'DM baru hari ini',
        'status' => 'baru',
        'is_read' => false,
    ]);

    // Tiket komentar yang private reply-nya sudah terpakai
    $commentTicket = Ticket::create([
        'ticket_number' => 'I-1400/122026/ID28',
        'period' => '2026-12',
        'sequence' => 9141,
        'classification' => 'permintaan_informasi',
        'title' => 'Komentar hari ini',
        'channel_id' => $this->igChannel->id,
        'source_app' => 'social_instagram',
        'channel_type' => 'comment',
        'external_id' => 'ig_comment_id28',
        'ig_comment_id' => 'ig_comment_id28',
        'sender_igsid' => 'igsid_shared_24h',
        'ig_username' => 'syahridhoa_',
        'external_occurred_at' => now()->subMinutes(15),
        'reporter_name' => '@syahridhoa_',
        'content' => 'hallo cara ke bps palas gimana?',
        'status' => 'respon_awal',
        'is_read' => true,
    ]);

    $prevResp = TicketResponse::create([
        'ticket_id' => $commentTicket->id,
        'user_id' => $this->admin->id,
        'type' => 'respon_awal',
        'is_internal' => false,
        'is_system' => false,
        'message' => 'Private reply pertama',
        'sent_at' => now()->subMinutes(10),
    ]);

    SocialReplyDelivery::create([
        'ticket_response_id' => $prevResp->id,
        'platform' => 'instagram',
        'reply_channel' => 'both',
        'status' => 'sent',
        'dm_status' => 'sent',
        'dm_message_id' => 'mid_pr_id28',
        'idempotency_key' => 'social:'.$prevResp->id.':instagram',
        'target_external_id' => 'ig_comment_id28',
        'queued_at' => now()->subMinutes(10),
    ]);

    $resolved = app(ReplyChannelResolver::class)->resolve($commentTicket);
    expect($resolved['dm']['via'])->toBe('send_api')
        ->and($resolved['dm']['within_24h'])->toBeTrue();
});

test('MetaPrivateReplyService falls back from MESSAGE_TAG to RESPONSE when Meta rejects tag with code 10', function () {
    config()->set('services.meta.use_human_agent_tag', true);

    Http::fake([
        'https://graph.facebook.com/v19.0/page_123*' => Http::response(['access_token' => 'resolved_page_token'], 200),
        'https://graph.facebook.com/v19.0/ig_own_999/messages' => Http::sequence()
            ->push(['error' => ['code' => 10, 'message' => 'Application does not have permission for this action']], 400)
            ->push(['recipient_id' => 'igsid_fb_resp', 'message_id' => 'mid_fallback_resp_1'], 200),
    ]);

    $res = app(MetaPrivateReplyService::class)->sendDirectMessage('igsid_fb_resp', 'Halo kak', false, 'instagram');
    expect($res->success)->toBeTrue()
        ->and($res->messageId)->toBe('mid_fallback_resp_1');

    $recorded = collect(Http::recorded())
        ->filter(fn ($pair) => str_contains($pair[0]->url(), '/ig_own_999/messages'))
        ->values();
    expect($recorded)->toHaveCount(2)
        ->and($recorded[0][0]['messaging_type'])->toBe('MESSAGE_TAG')
        ->and($recorded[1][0]['messaging_type'])->toBe('RESPONSE');
});

test('MetaPrivateReplyService falls back from ig_user_id/messages to page_id/messages when IG Send API returns code 10 within 24h', function () {
    Http::fake([
        'https://graph.facebook.com/v19.0/page_123/messages' => Http::response([
            'recipient_id' => 'igsid_page_fallback',
            'message_id' => 'mid_page_fallback_1',
        ], 200),
        'https://graph.facebook.com/v19.0/page_123*' => Http::response(['access_token' => 'resolved_page_token'], 200),
        'https://graph.facebook.com/v19.0/ig_own_999/messages' => Http::response([
            'error' => ['code' => 10, 'error_subcode' => 2534022, 'message' => 'This message is sent outside of allowed window'],
        ], 400),
    ]);

    $res = app(MetaPrivateReplyService::class)->sendDirectMessage('igsid_page_fallback', 'Halo kak', true, 'instagram');
    expect($res->success)->toBeTrue()
        ->and($res->messageId)->toBe('mid_page_fallback_1');

    Http::assertSent(fn ($req) => str_contains($req->url(), '/page_123/messages')
        && $req['messaging_type'] === 'RESPONSE');
});

test('InstagramDuplicateReplyGuard ignores DM-only and failed public replies', function () {
    $ticket = Ticket::create([
        'ticket_number' => 'I-1400/122026/DG01',
        'period' => '2026-12',
        'sequence' => 9150,
        'classification' => 'permintaan_informasi',
        'title' => 'Komentar uji guard duplikat',
        'channel_id' => $this->igChannel->id,
        'source_app' => 'social_instagram',
        'channel_type' => 'comment',
        'ig_comment_id' => 'ig_comment_dup_guard_1',
        'ig_root_comment_id' => 'ig_comment_dup_guard_1',
        'external_id' => 'ig_comment_dup_guard_1',
        'ig_username' => 'syahridhoa_',
        'external_author_handle' => '@syahridhoa_',
        'reporter_name' => '@syahridhoa_',
        'content' => 'Komentar uji guard duplikat',
        'status' => 'respon_substantif',
        'is_read' => true,
        'external_occurred_at' => now()->subMinutes(20),
    ]);

    $dmFailedResp = TicketResponse::create([
        'ticket_id' => $ticket->id,
        'reply_to_ticket_id' => $ticket->id,
        'target_username' => 'syahridhoa_',
        'user_id' => $this->admin->id,
        'type' => 'respon_substantif',
        'is_internal' => false,
        'is_system' => false,
        'message' => '@syahridhoa_ tes dm gagal',
        'sent_at' => now()->subMinutes(5),
    ]);

    SocialReplyDelivery::create([
        'ticket_response_id' => $dmFailedResp->id,
        'reply_to_ticket_id' => $ticket->id,
        'platform' => 'instagram',
        'reply_channel' => 'dm',
        'status' => 'skipped',
        'dm_status' => 'failed',
        'idempotency_key' => 'social:'.$dmFailedResp->id.':instagram',
        'target_external_id' => '2346658942852485',
        'queued_at' => now()->subMinutes(5),
    ]);

    Http::fake([
        'graph.facebook.com/*' => Http::response(['id' => 'ig_comment_dup_guard_1', 'replies' => ['data' => []]], 200),
    ]);

    $result = app(InstagramDuplicateReplyGuard::class)->check(
        $ticket,
        '@syahridhoa_ balasan komentar dan dm',
        $ticket->id,
        null,
        'both',
    );

    expect($result['duplicate'])->toBeFalse();
});
