<?php

use App\Enums\SocialReplyStatus;
use App\Jobs\SendSocialPrivateReplyJob;
use App\Jobs\SendSocialReplyJob;
use App\Models\Channel;
use App\Models\SocialReplyDelivery;
use App\Models\Ticket;
use App\Models\TicketResponse;
use App\Models\User;
use App\Services\Social\MetaTokenService;
use App\Services\Social\Reply\MetaPrivateReplyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

function configureMetaDmEnv(): void
{
    config()->set('services.meta.page_token', 'SECRET_META_USER_OR_PAGE_TOKEN');
    config()->set('services.meta.page_id', '1508992122294273');
    config()->set('services.meta.ig_user_id', '17841400008460056');
    config()->set('services.meta.app_id', '1234567890');
    config()->set('services.meta.app_secret', 'SECRET_APP_SECRET_999');
    config()->set('services.meta.graph_version', 'v19.0');
    config()->set('services.meta.app_mode', 'development');

    Cache::forget('meta:page_token:1508992122294273');
    Cache::forget('meta:dm_scopes:'.md5('SECRET_META_USER_OR_PAGE_TOKEN'));
}

function seedDmTicket(string $platform = 'facebook', array $overrides = []): Ticket
{
    static $seq = 7700;
    $seq++;

    $isIg = $platform === 'instagram';
    $channel = Channel::query()->firstOrCreate(
        ['slug' => $isIg ? 'sosial-media-instagram' : 'sosial-media-facebook'],
        ['name' => $isIg ? 'Instagram' : 'Facebook', 'is_active' => true]
    );

    $ticket = Ticket::create(array_merge([
        'ticket_number' => sprintf('I-1400/122026/%s%d', $isIg ? 'IG' : 'FB', $seq),
        'period' => '2026-12',
        'sequence' => $seq,
        'classification' => 'permintaan_informasi',
        'title' => 'Pertanyaan layanan statistik',
        'channel_id' => $channel->id,
        'reporter_name' => $isIg ? 'pelapor_ig' : 'Pelapor FB',
        'content' => 'Halo min, bagaimana cara akses data?',
        'access_code' => Str::upper(Str::random(10)),
        'status' => 'baru',
        'is_read' => false,
        'source_app' => $isIg ? 'social_instagram' : 'social_facebook',
        'external_id' => $isIg ? '18118706663037719' : '122095171419568782_1611601573605865',
        'external_parent_id' => $isIg ? 'DgMNhM2ObwF' : '1508992122294273_122095171419568782',
    ], $overrides));

    if (array_key_exists('created_at', $overrides)) {
        $ticket->created_at = $overrides['created_at'];
        $ticket->save();
    }

    return $ticket;
}

function seedDmDelivery(
    Ticket $ticket,
    User $admin,
    string $message,
    string $channel = 'dm',
    string $responseType = 'respon_awal',
): SocialReplyDelivery {
    $response = TicketResponse::create([
        'ticket_id' => $ticket->id,
        'user_id' => $admin->id,
        'type' => $responseType,
        'message' => $message,
        'is_internal' => false,
        'sent_at' => now(),
    ]);

    $platform = $ticket->source_app === 'social_instagram' ? 'instagram' : 'facebook';

    return SocialReplyDelivery::create([
        'ticket_response_id' => $response->id,
        'platform' => $platform,
        'reply_channel' => $channel,
        'target_external_id' => (string) $ticket->external_id,
        'status' => $channel === 'dm' ? SocialReplyStatus::Skipped : SocialReplyStatus::Pending,
        'dm_status' => 'pending',
        'queued_at' => now(),
    ]);
}

it('sends Facebook and Instagram private replies and marks sent only when message_id is returned', function () {
    configureMetaDmEnv();
    $admin = User::factory()->admin()->create();
    $fbTicket = seedDmTicket('facebook');
    $igTicket = seedDmTicket('instagram');

    $fbDelivery = seedDmDelivery($fbTicket, $admin, 'Silakan kunjungi bps.go.id untuk mengunduh tabel statistik.');
    $igDelivery = seedDmDelivery($igTicket, $admin, 'Halo Kak, data tersedia di website resmi kami.');

    Http::fake([
        'https://graph.facebook.com/v19.0/1508992122294273?*' => Http::response([
            'id' => '1508992122294273',
            'access_token' => 'SECRET_PAGE_TOKEN_XYZ',
        ], 200),
        'https://graph.facebook.com/v19.0/1508992122294273/messages' => Http::response([
            'recipient_id' => 'psid_12345',
            'message_id' => 'm_fb_msg_999',
        ], 200),
        'https://graph.facebook.com/v19.0/17841400008460056/messages' => Http::response([
            'recipient_id' => 'igsid_67890',
            'message_id' => 'm_ig_msg_888',
        ], 200),
    ]);

    (new SendSocialPrivateReplyJob($fbDelivery->id))->handle(app(MetaPrivateReplyService::class));
    (new SendSocialPrivateReplyJob($igDelivery->id))->handle(app(MetaPrivateReplyService::class));

    $fbDelivery->refresh();
    $igDelivery->refresh();

    expect($fbDelivery->dm_status)->toBe(SocialReplyStatus::Sent)
        ->and($fbDelivery->dm_message_id)->toBe('m_fb_msg_999')
        ->and($fbDelivery->dm_recipient_id)->toBe('psid_12345')
        ->and($fbDelivery->dm_sent_at)->not->toBeNull()
        ->and($igDelivery->dm_status)->toBe(SocialReplyStatus::Sent)
        ->and($igDelivery->dm_message_id)->toBe('m_ig_msg_888')
        ->and($igDelivery->dm_recipient_id)->toBe('igsid_67890')
        ->and($igDelivery->dm_sent_at)->not->toBeNull();
});

it('does not mark DM as sent when Meta 200 response omits message_id', function () {
    configureMetaDmEnv();
    $admin = User::factory()->admin()->create();
    $ticket = seedDmTicket('facebook');
    $delivery = seedDmDelivery($ticket, $admin, 'Terima kasih, laporan Anda sedang kami tindak lanjuti.');

    Http::fake([
        'https://graph.facebook.com/v19.0/1508992122294273?*' => Http::response([
            'id' => '1508992122294273',
            'access_token' => 'SECRET_PAGE_TOKEN_XYZ',
        ], 200),
        'https://graph.facebook.com/v19.0/1508992122294273/messages' => Http::response([
            'recipient_id' => 'psid_12345',
        ], 200),
    ]);

    (new SendSocialPrivateReplyJob($delivery->id))->handle(app(MetaPrivateReplyService::class));

    $delivery->refresh();

    expect($delivery->dm_status)->toBe(SocialReplyStatus::Failed)
        ->and($delivery->dm_message_id)->toBeNull()
        ->and($delivery->dm_sent_at)->toBeNull()
        ->and($delivery->dm_error_message)->not->toBeEmpty();
});

it('maps Graph API DM errors (190, 200, 10, 551, 2018278) to friendly Indonesian messages and skips auto-retry', function (
    int $code,
    ?int $subcode,
    string $expectedFragment,
) {
    configureMetaDmEnv();
    $admin = User::factory()->admin()->create();
    $ticket = seedDmTicket('facebook');
    $delivery = seedDmDelivery($ticket, $admin, 'Silakan datang ke kantor kami pada jam kerja.');

    Http::fake([
        'https://graph.facebook.com/v19.0/1508992122294273?*' => Http::response([
            'id' => '1508992122294273',
            'access_token' => 'SECRET_PAGE_TOKEN_XYZ',
        ], 200),
        'https://graph.facebook.com/v19.0/1508992122294273/messages' => Http::response([
            'error' => array_filter([
                'message' => 'Graph API failure',
                'type' => 'OAuthException',
                'code' => $code,
                'error_subcode' => $subcode,
            ], static fn ($v) => $v !== null),
        ], 400),
    ]);

    (new SendSocialPrivateReplyJob($delivery->id))->handle(app(MetaPrivateReplyService::class));

    $delivery->refresh();

    expect($delivery->dm_status)->toBe(SocialReplyStatus::Failed)
        ->and($delivery->dm_error_code)->toBe((string) ($subcode ?? $code))
        ->and(mb_strtolower((string) $delivery->dm_error_message))->toContain(mb_strtolower($expectedFragment));
})->with([
    'code 190 invalid token' => [190, null, 'kedaluwarsa'],
    'code 200 permission/dev' => [200, null, 'izin mengirim DM'],
    'code 10 permission/dev' => [10, null, 'izin mengirim DM'],
    'code 551 unavailable' => [551, null, 'tidak tersedia'],
    'code 2018278 expired window' => [10, 2018278, 'di luar jendela pengiriman'],
]);

it('allows DM reply with warning when comment is older than 7 days and saves failed status if Meta rejects', function () {
    configureMetaDmEnv();
    $admin = User::factory()->admin()->create();
    $ticket = seedDmTicket('facebook', [
        'created_at' => now()->subDays(8),
    ]);

    Http::fake([
        'https://graph.facebook.com/v19.0/debug_token*' => Http::response([
            'data' => [
                'is_valid' => true,
                'scopes' => ['pages_messaging', 'pages_manage_engagement', 'pages_read_engagement'],
            ],
        ], 200),
        'https://graph.facebook.com/v19.0/1508992122294273?*' => Http::response([
            'id' => '1508992122294273',
            'access_token' => 'SECRET_PAGE_TOKEN_XYZ',
        ], 200),
        'https://graph.facebook.com/v19.0/1508992122294273/messages' => Http::response([
            'error' => [
                'message' => 'Outside allowed window',
                'type' => 'OAuthException',
                'code' => 10,
                'error_subcode' => 2018278,
            ],
        ], 400),
    ]);

    $response = $this->actingAs($admin)->post(
        route('dashboard.admin.incoming-reports.responses.store', ['ticket' => $ticket->id]),
        [
            'response_type' => 'respon_awal',
            'response_message' => 'Halo, terima kasih sudah menghubungi kami.',
            'idempotency_key' => Str::uuid()->toString(),
            'expected_version' => $ticket->version,
            'send_to_social' => true,
            'reply_channel' => 'dm',
        ]
    );

    $response->assertSessionHasNoErrors();
    $response->assertSessionHas('flash.warning');
    $saved = TicketResponse::where('ticket_id', $ticket->id)->first();
    expect($saved)->not->toBeNull();

    $delivery = SocialReplyDelivery::where('ticket_response_id', $saved->id)->first();
    expect($delivery)->not->toBeNull()
        ->and($delivery->dm_status)->toBe(SocialReplyStatus::Failed)
        ->and($delivery->dm_error_message)->toContain('di luar jendela pengiriman');
});

it('allows second DM on the same comment without blocking and records Meta failure if rejected', function () {
    configureMetaDmEnv();
    $admin = User::factory()->admin()->create();
    $ticket = seedDmTicket('instagram');
    $firstDelivery = seedDmDelivery($ticket, $admin, 'Balasan DM pertama kami.');
    $firstDelivery->update([
        'dm_status' => 'sent',
        'dm_message_id' => 'm_existing_dm_1',
        'dm_sent_at' => now(),
    ]);

    Http::fake([
        'https://graph.facebook.com/v19.0/debug_token*' => Http::response([
            'data' => [
                'is_valid' => true,
                'scopes' => ['instagram_manage_messages', 'instagram_basic'],
            ],
        ], 200),
        'https://graph.facebook.com/v19.0/1508992122294273?*' => Http::response([
            'id' => '1508992122294273',
            'access_token' => 'SECRET_PAGE_TOKEN_XYZ',
        ], 200),
        'https://graph.facebook.com/v19.0/17841400008460056/messages' => Http::response([
            'error' => [
                'message' => 'Private reply already sent',
                'type' => 'OAuthException',
                'code' => 100,
            ],
        ], 400),
    ]);

    $response = $this->actingAs($admin)->post(
        route('dashboard.admin.incoming-reports.responses.store', ['ticket' => $ticket->id]),
        [
            'response_type' => 'respon_substantif',
            'response_message' => 'Mencoba kirim DM kedua kalinya.',
            'idempotency_key' => Str::uuid()->toString(),
            'expected_version' => $ticket->version,
            'send_to_social' => true,
            'reply_channel' => 'dm',
        ]
    );

    $response->assertSessionHasNoErrors();
    $response->assertSessionHas('flash.warning');

    $responses = TicketResponse::where('ticket_id', $ticket->id)->orderBy('id')->get();
    expect($responses)->toHaveCount(2);

    $secondDelivery = SocialReplyDelivery::where('ticket_response_id', $responses->last()->id)->first();
    expect($secondDelivery)->not->toBeNull()
        ->and($secondDelivery->dm_status)->toBe(SocialReplyStatus::Failed)
        ->and($secondDelivery->dm_error_code)->toBe('100');

    Http::assertSent(fn ($request) => str_contains($request->url(), '/17841400008460056/messages'));
});

it('allows repeated public comment replies without blocking', function () {
    configureMetaDmEnv();
    Queue::fake();
    $admin = User::factory()->admin()->create();
    $ticket = seedDmTicket('instagram');

    for ($i = 1; $i <= 2; $i++) {
        $ticket->refresh();
        $res = $this->actingAs($admin)->post(
            route('dashboard.admin.incoming-reports.responses.store', ['ticket' => $ticket->id]),
            [
                'response_type' => $i === 1 ? 'respon_awal' : 'respon_substantif',
                'response_message' => "Balasan komentar publik ke-{$i} untuk pelapor.",
                'idempotency_key' => Str::uuid()->toString(),
                'expected_version' => $ticket->version,
                'send_to_social' => true,
                'reply_channel' => 'comment',
                'confirm_duplicate' => true,
            ]
        );
        $res->assertSessionHasNoErrors();
    }

    expect(TicketResponse::where('ticket_id', $ticket->id)->count())->toBe(2);
});

it('supports both channel (Komentar + DM) with independent status tracking and mixed outcomes', function () {
    configureMetaDmEnv();
    Queue::fake();
    $admin = User::factory()->admin()->create();
    $ticket = seedDmTicket('facebook');

    Http::fake([
        'https://graph.facebook.com/v19.0/debug_token*' => Http::response([
            'data' => [
                'is_valid' => true,
                'scopes' => ['pages_messaging', 'pages_manage_engagement', 'pages_read_engagement'],
            ],
        ], 200),
    ]);

    $response = $this->actingAs($admin)->post(
        route('dashboard.admin.incoming-reports.responses.store', ['ticket' => $ticket->id]),
        [
            'response_type' => 'respon_awal',
            'response_message' => 'Terima kasih, silakan akses tabel di website BPS.',
            'idempotency_key' => Str::uuid()->toString(),
            'expected_version' => $ticket->version,
            'send_to_social' => true,
            'reply_channel' => 'both',
        ]
    );

    $response->assertSessionHasNoErrors();

    Queue::assertPushed(SendSocialReplyJob::class);
    Queue::assertPushed(SendSocialPrivateReplyJob::class);

    $delivery = SocialReplyDelivery::query()
        ->whereHas('ticketResponse', fn ($q) => $q->where('ticket_id', $ticket->id))
        ->firstOrFail();
    expect($delivery->reply_channel)->toBe('both')
        ->and($delivery->status)->toBe(SocialReplyStatus::Pending)
        ->and($delivery->dm_status)->toBe(SocialReplyStatus::Pending);

    // Simulasikan komentar publik berhasil, namun DM gagal (mis. 551).
    $delivery->update([
        'status' => SocialReplyStatus::Sent,
        'platform_reply_id' => 'fb_comment_reply_1',
        'sent_at' => now(),
    ]);

    Http::fake([
        'https://graph.facebook.com/v19.0/1508992122294273?*' => Http::response([
            'id' => '1508992122294273',
            'access_token' => 'SECRET_PAGE_TOKEN_XYZ',
        ], 200),
        'https://graph.facebook.com/v19.0/1508992122294273/messages' => Http::response([
            'error' => ['code' => 551, 'message' => 'User unavailable'],
        ], 400),
    ]);

    (new SendSocialPrivateReplyJob($delivery->id))->handle(app(MetaPrivateReplyService::class));
    $delivery->refresh();

    expect($delivery->status)->toBe(SocialReplyStatus::Sent)
        ->and($delivery->platform_reply_id)->toBe('fb_comment_reply_1')
        ->and($delivery->dm_status)->toBe(SocialReplyStatus::Failed)
        ->and($delivery->dm_error_code)->toBe('551');
});

it('sends exact admin reply text as DM payload and never logs tokens', function () {
    configureMetaDmEnv();
    Log::spy();
    $admin = User::factory()->admin()->create();
    $ticket = seedDmTicket('instagram');
    $exactAdminReply = 'Silakan unduh data kemiskinan 2026 melalui palas.bps.go.id.';
    $delivery = seedDmDelivery($ticket, $admin, $exactAdminReply);

    Http::fake([
        'https://graph.facebook.com/v19.0/1508992122294273?*' => Http::response([
            'id' => '1508992122294273',
            'access_token' => 'SECRET_PAGE_TOKEN_XYZ',
        ], 200),
        'https://graph.facebook.com/v19.0/17841400008460056/messages' => Http::response([
            'error' => [
                'code' => 190,
                'message' => 'Invalid OAuth access token.',
                'type' => 'OAuthException',
            ],
        ], 400),
    ]);

    (new SendSocialPrivateReplyJob($delivery->id))->handle(app(MetaPrivateReplyService::class));

    Http::assertSent(function ($request) use ($exactAdminReply) {
        if (! str_contains($request->url(), '/messages')) {
            return false;
        }

        $body = $request->data();

        return $request->hasHeader('Authorization', 'Bearer SECRET_PAGE_TOKEN_XYZ')
            && ($body['message']['text'] ?? null) === $exactAdminReply
            && ($body['recipient']['comment_id'] ?? null) === '18118706663037719'
            && ! in_array($body['message']['text'] ?? '', ['Komentar', 'DM', 'Komentar + DM', 'Kirim lewat DM'], true);
    });

    Log::shouldNotHaveReceived('warning', fn ($msg, $ctx = []) => str_contains(json_encode($ctx).$msg, 'SECRET_META_USER_OR_PAGE_TOKEN'));
    Log::shouldNotHaveReceived('error', fn ($msg, $ctx = []) => str_contains(json_encode($ctx).$msg, 'SECRET_META_USER_OR_PAGE_TOKEN'));
    Log::shouldNotHaveReceived('info', fn ($msg, $ctx = []) => str_contains(json_encode($ctx).$msg, 'SECRET_META_USER_OR_PAGE_TOKEN'));
});

it('checks DM permissions via debug_token and disables DM when missing', function () {
    configureMetaDmEnv();

    Http::fake([
        'https://graph.facebook.com/v19.0/debug_token*' => Http::response([
            'data' => [
                'is_valid' => true,
                'scopes' => ['pages_manage_engagement', 'pages_read_engagement'],
            ],
        ], 200),
    ]);

    $service = app(MetaTokenService::class);
    $fbPerm = $service->dmPermissionFor('facebook');
    $igPerm = $service->dmPermissionFor('instagram');

    expect($fbPerm['granted'])->toBeFalse()
        ->and($fbPerm['reason'])->toContain('pages_messaging')
        ->and($igPerm['granted'])->toBeFalse()
        ->and($igPerm['reason'])->toContain('instagram');
});

it('uses resolved Page Access Token (not raw USER token) when sending Instagram private replies', function () {
    configureMetaDmEnv();
    $admin = User::factory()->admin()->create();
    $ticket = seedDmTicket('instagram');
    $delivery = seedDmDelivery($ticket, $admin, 'Balasan DM Instagram memakai Page token.');

    Http::fake([
        'https://graph.facebook.com/v19.0/1508992122294273?*' => Http::response([
            'id' => '1508992122294273',
            'access_token' => 'RESOLVED_IG_PAGE_TOKEN_777',
        ], 200),
        'https://graph.facebook.com/v19.0/17841400008460056/messages' => Http::response([
            'recipient_id' => 'igsid_resolved',
            'message_id' => 'm_ig_page_token_1',
        ], 200),
    ]);

    (new SendSocialPrivateReplyJob($delivery->id))->handle(app(MetaPrivateReplyService::class));
    $delivery->refresh();

    expect($delivery->dm_status)->toBe(SocialReplyStatus::Sent)
        ->and($delivery->dm_message_id)->toBe('m_ig_page_token_1');

    Http::assertSent(fn ($request) => str_contains($request->url(), '/17841400008460056/messages')
        && $request->hasHeader('Authorization', 'Bearer RESOLVED_IG_PAGE_TOKEN_777')
        && ! $request->hasHeader('Authorization', 'Bearer SECRET_META_USER_OR_PAGE_TOKEN'));
});
