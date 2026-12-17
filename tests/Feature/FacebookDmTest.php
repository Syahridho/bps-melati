<?php

use App\Enums\UserRole;
use App\Jobs\ProcessFacebookWebhookJob;
use App\Jobs\RunSocialImportJob;
use App\Jobs\SendSocialPrivateReplyJob;
use App\Models\Channel;
use App\Models\CommentImportRun;
use App\Models\SocialReplyDelivery;
use App\Models\Ticket;
use App\Models\TicketResponse;
use App\Models\User;
use App\Services\Social\FacebookDmService;
use App\Services\Social\FacebookDmSyncService;
use App\Services\Social\Reply\MetaPrivateReplyService;
use App\Services\Social\SocialCommentImporter;
use App\Support\TicketResponsePayload;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->admin = User::factory()->create(['role' => UserRole::Admin, 'is_active' => true]);
    $this->fbChannel = Channel::firstOrCreate(
        ['slug' => 'sosial-media-facebook'],
        ['name' => 'Facebook', 'is_active' => true]
    );

    config()->set('services.meta.app_secret', 'test_fb_secret_123');
    config()->set('services.meta.webhook_verify_token', 'test_fb_verify_123');
    config()->set('services.meta.page_id', 'fb_page_123');
    config()->set('services.meta.page_token', 'test_fb_page_token_xyz');
    config()->set('services.meta.facebook_new_ticket_after_hours', 24);
    config()->set('services.meta.facebook_new_ticket_after_substantive_reply', true);
});

test('Facebook DM sync creates new ticket for inbound PSID and counts Page echo as official reply', function () {
    Http::fake([
        'https://graph.facebook.com/v19.0/fb_page_123?*' => Http::response(['access_token' => 'resolved_fb_page_token'], 200),
        'https://graph.facebook.com/v19.0/fb_page_123/conversations*' => Http::response([
            'data' => [[
                'id' => 't_conv_fb_1',
                'participants' => ['data' => [
                    ['id' => 'psid_user_1', 'name' => 'Budi Santoso'],
                    ['id' => 'fb_page_123', 'name' => 'BPS PALAS'],
                ]],
                'messages' => ['data' => [
                    [
                        'id' => 'mid_fb_echo_1',
                        'message' => 'Halo Pak Budi, silakan akses website resmi kami.',
                        'from' => ['id' => 'fb_page_123', 'name' => 'BPS PALAS'],
                        'to' => ['data' => [['id' => 'psid_user_1', 'name' => 'Budi Santoso']]],
                        'created_time' => now()->subMinutes(5)->toIso8601String(),
                    ],
                    [
                        'id' => 'mid_fb_in_1',
                        'message' => 'Bagaimana cara mendapatkan data sensus penduduk terbaru?',
                        'from' => ['id' => 'psid_user_1', 'name' => 'Budi Santoso'],
                        'to' => ['data' => [['id' => 'fb_page_123', 'name' => 'BPS PALAS']]],
                        'created_time' => now()->subMinutes(10)->toIso8601String(),
                    ],
                ]],
            ]],
        ], 200),
    ]);

    $res = app(FacebookDmSyncService::class)->sync(null, false, $this->admin);

    expect($res['ok'])->toBeTrue()
        ->and($res['fetched'])->toBe(2)
        ->and($res['created'])->toBe(1)
        ->and($res['echo'])->toBe(1)
        ->and($res['skipped'])->toBe(0);

    $ticket = Ticket::query()->where('psid', 'psid_user_1')->first();
    expect($ticket)->not->toBeNull()
        ->and($ticket->source_app)->toBe('social_facebook')
        ->and($ticket->channel_type)->toBe('dm')
        ->and($ticket->status)->toBe('baru')
        ->and($ticket->is_read)->toBeFalse()
        ->and($ticket->reporter_name)->toBe('Budi Santoso')
        ->and($ticket->last_inbound_dm_at)->not->toBeNull()
        ->and($ticket->dm_window_expires_at)->not->toBeNull();

    $echoResp = TicketResponse::query()->where('external_message_id', 'mid_fb_echo_1')->first();
    expect($echoResp)->not->toBeNull()
        ->and($echoResp->is_echo)->toBeTrue()
        ->and($echoResp->source)->toBe('facebook_dm_direct');

    $run = CommentImportRun::query()->where('platform', 'facebook_dm')->latest('id')->first();
    expect($run)->not->toBeNull()
        ->and($run->status)->toBe('success')
        ->and($run->fetched)->toBe(2)
        ->and($run->created)->toBe(1)
        ->and($run->echo)->toBe(1);
});

test('Facebook DM within 24h appends, >24h or completed creates new ticket with parent_ticket_id, and duplicates are skipped', function () {
    $dmService = app(FacebookDmService::class);
    $t1 = now()->subHours(30);

    // 1. DM pertama membuat tiket baru
    $first = $dmService->ingest([
        'sender' => ['id' => 'psid_chain_1', 'name' => 'Siti Aminah'],
        'recipient' => ['id' => 'fb_page_123'],
        'timestamp' => $t1->getTimestampMs(),
        'message' => ['mid' => 'mid_fb_c1', 'text' => 'Bagaimana cara mengajukan permintaan data inflasi?'],
    ]);
    expect($first['status'])->toBe('created');
    $ticket1 = Ticket::findOrFail($first['ticket_id']);

    // 2. DM kedua (2 jam kemudian) menempel ke tiket yang sama & memperbarui last_inbound_dm_at
    $t2 = $t1->copy()->addHours(2);
    $second = $dmService->ingest([
        'sender' => ['id' => 'psid_chain_1', 'name' => 'Siti Aminah'],
        'recipient' => ['id' => 'fb_page_123'],
        'timestamp' => $t2->getTimestampMs(),
        'message' => ['mid' => 'mid_fb_c2', 'text' => 'Apakah ada formulir online?'],
    ]);
    expect($second['status'])->toBe('appended')
        ->and($second['ticket_id'])->toBe($ticket1->id)
        ->and($ticket1->fresh()->last_inbound_dm_at->timestamp)->toBe($t2->timestamp);

    // 3. Duplikat mid tidak membuat pesan/tiket ganda
    $dup = $dmService->ingest([
        'sender' => ['id' => 'psid_chain_1', 'name' => 'Siti Aminah'],
        'recipient' => ['id' => 'fb_page_123'],
        'timestamp' => $t2->getTimestampMs(),
        'message' => ['mid' => 'mid_fb_c2', 'text' => 'Apakah ada formulir online?'],
    ]);
    expect($dup['status'])->toBe('duplicate');

    // 4. DM > 24 jam setelah DM terakhir -> tiket baru dengan parent_ticket_id + catatan sistem
    $t3 = $t2->copy()->addHours(25);
    $third = $dmService->ingest([
        'sender' => ['id' => 'psid_chain_1', 'name' => 'Siti Aminah'],
        'recipient' => ['id' => 'fb_page_123'],
        'timestamp' => $t3->getTimestampMs(),
        'message' => ['mid' => 'mid_fb_c3', 'text' => 'Bagaimana cara mengambil publikasi statistik daerah?'],
    ]);
    expect($third['status'])->toBe('created')
        ->and($third['ticket_id'])->not->toBe($ticket1->id);
    $ticket2 = Ticket::findOrFail($third['ticket_id']);
    expect($ticket2->parent_ticket_id)->toBe($ticket1->id);

    $sysNote = TicketResponse::query()
        ->where('ticket_id', $ticket1->id)
        ->where('is_system', true)
        ->latest('id')
        ->first();
    expect($sysNote)->not->toBeNull()
        ->and($sysNote->message)->toContain($ticket2->ticket_number);

    // 5. Tiket selesai -> DM baru membuat tiket baru
    $ticket2->update(['status' => 'selesai', 'completed_at' => $t3->copy()->addMinutes(5)]);
    $fourth = $dmService->ingest([
        'sender' => ['id' => 'psid_chain_1', 'name' => 'Siti Aminah'],
        'recipient' => ['id' => 'fb_page_123'],
        'timestamp' => $t3->copy()->addMinutes(10)->getTimestampMs(),
        'message' => ['mid' => 'mid_fb_c4', 'text' => 'Maaf mau tanya lagi soal data PDRB'],
    ]);
    expect($fourth['status'])->toBe('created')
        ->and($fourth['ticket_id'])->not->toBe($ticket2->id);
    expect(Ticket::findOrFail($fourth['ticket_id'])->parent_ticket_id)->toBe($ticket2->id);
});

test('Facebook DM sync paginates Graph API conversations and handles token/permission errors cleanly', function () {
    Http::fake([
        'https://graph.facebook.com/v19.0/fb_page_123?*' => Http::response(['access_token' => 'resolved_fb_page_token'], 200),
        'https://graph.facebook.com/v19.0/fb_page_123/conversations*' => Http::sequence()
            ->push([
                'data' => [[
                    'id' => 'conv_p1',
                    'participants' => ['data' => [['id' => 'psid_p1', 'name' => 'User Satu'], ['id' => 'fb_page_123']]],
                    'messages' => ['data' => [[
                        'id' => 'mid_p1',
                        'message' => 'Bagaimana cara mengakses data statistik pertanian?',
                        'from' => ['id' => 'psid_p1', 'name' => 'User Satu'],
                        'created_time' => now()->subMinutes(15)->toIso8601String(),
                    ]]],
                ]],
                'paging' => ['next' => 'https://graph.facebook.com/v19.0/fb_page_123/conversations?after=cursor_2'],
            ], 200)
            ->push([
                'data' => [[
                    'id' => 'conv_p2',
                    'participants' => ['data' => [['id' => 'psid_p2', 'name' => 'User Dua'], ['id' => 'fb_page_123']]],
                    'messages' => ['data' => [[
                        'id' => 'mid_p2',
                        'message' => 'Bagaimana cara melihat hasil survei angkatan kerja?',
                        'from' => ['id' => 'psid_p2', 'name' => 'User Dua'],
                        'created_time' => now()->subMinutes(10)->toIso8601String(),
                    ]]],
                ]],
            ], 200),
    ]);

    $res = app(FacebookDmSyncService::class)->sync(null, false, $this->admin);
    expect($res['ok'])->toBeTrue()
        ->and($res['fetched'])->toBe(2)
        ->and($res['created'])->toBe(2);
});

test('Facebook DM sync records failed run with accurate message on Graph API permission error', function () {
    Http::fake([
        'https://graph.facebook.com/v19.0/fb_page_123?*' => Http::response(['access_token' => 'resolved_fb_page_token'], 200),
        'https://graph.facebook.com/v19.0/fb_page_123/conversations*' => Http::response([
            'error' => ['code' => 200, 'message' => 'Missing pages_messaging permission'],
        ], 403),
    ]);

    $errRes = app(FacebookDmSyncService::class)->sync(null, false, $this->admin);
    expect($errRes['ok'])->toBeFalse()
        ->and($errRes['error'])->toContain('pages_messaging');

    $failedRun = CommentImportRun::query()->where('platform', 'facebook_dm')->latest('id')->first();
    expect($failedRun->status)->toBe('failed')
        ->and($failedRun->error_message)->toContain('pages_messaging');
});

test('Jalankan Semua dispatches facebook_dm and webhook /webhooks/facebook processes page messaging events', function () {
    Queue::fake();

    $this->actingAs($this->admin)
        ->postJson(route('settings.comment-classifier.import'), [
            'platform' => 'all',
            'range_preset' => 'latest',
        ])
        ->assertOk()
        ->assertJsonPath('dispatched', ['youtube', 'facebook', 'facebook_dm', 'instagram', 'instagram_dm']);

    expect(CommentImportRun::PLATFORMS)->toBe(['youtube', 'facebook', 'facebook_dm', 'instagram', 'instagram_dm']);

    $statusRes = $this->actingAs($this->admin)
        ->getJson(route('settings.comment-classifier.import-status'))
        ->assertOk();
    expect(array_keys($statusRes->json('statuses')))->toBe(['youtube', 'facebook', 'facebook_dm', 'instagram', 'instagram_dm']);

    Queue::assertPushed(RunSocialImportJob::class, fn (RunSocialImportJob $job) => $job->platform === 'facebook_dm');

    $payload = json_encode([
        'object' => 'page',
        'entry' => [[
            'id' => 'fb_page_123',
            'messaging' => [[
                'sender' => ['id' => 'psid_wh_1'],
                'recipient' => ['id' => 'fb_page_123'],
                'timestamp' => now()->getTimestampMs(),
                'message' => ['mid' => 'mid_fb_wh_1', 'text' => 'Bagaimana cara mengunduh data BPS?'],
            ]],
        ]],
    ]);
    $sig = 'sha256='.hash_hmac('sha256', (string) $payload, 'test_fb_secret_123');

    $this->call('POST', '/webhooks/facebook', [], [], [], [
        'HTTP_X_HUB_SIGNATURE_256' => $sig,
        'CONTENT_TYPE' => 'application/json',
    ], $payload)->assertOk();

    Queue::assertPushed(ProcessFacebookWebhookJob::class);
});

test('facebook_dm maps to facebook channel and fails with clear message when Facebook channel is inactive or missing', function () {
    expect(CommentImportRun::channelPlatformFor('facebook_dm'))->toBe('facebook')
        ->and(CommentImportRun::channelSlugFor('facebook_dm'))->toBe('sosial-media-facebook')
        ->and(CommentImportRun::channelPlatformFor('instagram_dm'))->toBe('instagram')
        ->and(CommentImportRun::channelSlugFor('instagram_dm'))->toBe('sosial-media-instagram')
        ->and(CommentImportRun::resolveChannelFor('facebook_dm', true)?->id)->toBe($this->fbChannel->id);

    $this->fbChannel->update(['is_active' => false]);

    $res = app(FacebookDmSyncService::class)->sync(null, false, $this->admin);
    expect($res['ok'])->toBeFalse()
        ->and($res['error'])->toContain('Integrasi Facebook belum diatur atau token Page kosong');

    $failedRun = CommentImportRun::query()->where('platform', 'facebook_dm')->latest('id')->first();
    expect($failedRun->status)->toBe('failed')
        ->and($failedRun->error_message)->toContain('Integrasi Facebook belum diatur atau token Page kosong');
});

test('both facebook:sync-dms and instagram:sync-dms are scheduled every 5 minutes', function () {
    $events = collect(app(Schedule::class)->events());

    $fbDmEvent = $events->first(fn ($event) => str_contains((string) $event->command, 'facebook:sync-dms'));
    $igDmEvent = $events->first(fn ($event) => str_contains((string) $event->command, 'instagram:sync-dms'));

    expect($fbDmEvent)->not->toBeNull()
        ->and($fbDmEvent->expression)->toBe('*/5 * * * *')
        ->and($igDmEvent)->not->toBeNull()
        ->and($igDmEvent->expression)->toBe('*/5 * * * *');
});

test('replying to Facebook DM ticket sends to /{page_id}/messages with recipient.id = psid', function () {
    config()->set('services.meta.ig_user_id', 'ig_own_999');

    Http::fake([
        'https://graph.facebook.com/v19.0/fb_page_123?*' => Http::response(['access_token' => 'resolved_fb_page_token'], 200),
        'https://graph.facebook.com/v19.0/fb_page_123/messages' => Http::response([
            'recipient_id' => '28943440572002641',
            'message_id' => 'm_fb_reply_ok_1',
        ], 200),
        'graph.facebook.com/*' => Http::response(['data' => [['permission' => 'pages_messaging', 'status' => 'granted']]], 200),
    ]);

    $ticket = Ticket::create([
        'ticket_number' => 'I-1400/122026/UW24',
        'period' => '2026-12',
        'sequence' => 9201,
        'classification' => 'permintaan_informasi',
        'title' => 'halooo min cara ke bps riau gimana?',
        'channel_id' => $this->fbChannel->id,
        'source_app' => 'social_facebook',
        'channel_type' => 'dm',
        'external_id' => 'm_XzCnin1A1f9Zqe65kpCUyj8BDXPbo6F',
        'psid' => '28943440572002641',
        'last_inbound_dm_at' => now()->subMinutes(5),
        'dm_window_expires_at' => now()->addHours(23),
        'external_occurred_at' => now()->subMinutes(5),
        'reporter_name' => 'Syahridhoo',
        'content' => 'halooo min cara ke bps riau gimana?',
        'status' => 'baru',
        'is_read' => false,
    ]);

    $response = TicketResponse::create([
        'ticket_id' => $ticket->id,
        'user_id' => $this->admin->id,
        'type' => 'respon_awal',
        'is_internal' => false,
        'is_system' => false,
        'message' => 'Halo kak, silakan langsung datang ke kantor BPS Riau.',
        'sent_at' => now(),
    ]);

    $delivery = SocialReplyDelivery::create([
        'ticket_response_id' => $response->id,
        'platform' => 'facebook',
        'reply_channel' => 'dm',
        'status' => 'skipped',
        'dm_status' => 'pending',
        'idempotency_key' => 'social:'.$response->id.':facebook',
        'target_external_id' => '28943440572002641',
        'queued_at' => now(),
    ]);

    (new SendSocialPrivateReplyJob($delivery->id))
        ->handle(app(MetaPrivateReplyService::class));

    $delivery->refresh();
    expect($delivery->dm_status->value)->toBe('sent')
        ->and($delivery->dm_message_id)->toBe('m_fb_reply_ok_1');

    Http::assertSent(fn ($req) => str_contains($req->url(), '/fb_page_123/messages')
        && ! str_contains($req->url(), '/ig_own_999/messages')
        && ($req['recipient']['id'] ?? null) === '28943440572002641'
        && ($req['messaging_type'] ?? null) === 'RESPONSE');
});

test('Facebook comment import attaches existing official Page replies to the root ticket on first import', function () {
    Http::fake([
        'https://graph.facebook.com/v19.0/fb_page_123?*' => Http::response(['access_token' => 'resolved_fb_page_token'], 200),
        'https://graph.facebook.com/v19.0/fb_page_123/posts*' => Http::response([
            'data' => [[
                'id' => 'fb_post_1',
                'permalink_url' => 'https://facebook.com/fb_post_1',
            ]],
        ], 200),
        'https://graph.facebook.com/v19.0/fb_post_1/comments*' => Http::response([
            'data' => [
                // Balasan Page muncul lebih dulu di respons API untuk menguji pengurutan top-level -> balasan
                [
                    'id' => 'fb_post_1_reply_official_1',
                    'message' => 'Halo kak, kunjungan ke BPS bisa dilakukan setiap hari kerja pukul 08.00-15.30.',
                    'from' => ['id' => 'fb_page_123', 'name' => 'BPS PALAS'],
                    'created_time' => now()->subDays(1)->toIso8601String(),
                    'parent' => ['id' => 'fb_post_1_comment_1'],
                ],
                [
                    'id' => 'fb_post_1_comment_1',
                    'message' => 'halo min, cara kunjungan di bps palas gimana?',
                    'from' => ['id' => 'user_fb_999', 'name' => 'Syahridhoo'],
                    'created_time' => now()->subDays(2)->toIso8601String(),
                ],
            ],
        ], 200),
    ]);

    app(SocialCommentImporter::class)->runPlatform('facebook', $this->admin);

    $ticket = Ticket::query()->where('external_id', 'fb_post_1_comment_1')->first();
    expect($ticket)->not->toBeNull()
        ->and($ticket->status)->toBe('respon_awal');

    $officialReply = TicketResponse::query()->where('ticket_id', $ticket->id)->first();
    expect($officialReply)->not->toBeNull()
        ->and($officialReply->source)->toBe('facebook_direct')
        ->and($officialReply->is_echo)->toBeTrue()
        ->and($officialReply->type)->toBe('respon_awal')
        ->and($officialReply->message)->toContain('kunjungan ke BPS');

    $payload = TicketResponsePayload::from($officialReply, $ticket);
    expect($payload['is_reporter'])->toBeFalse()
        ->and($payload['user_name'])->toBe('BPS PALAS');
});
