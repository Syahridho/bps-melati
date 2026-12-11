<?php

use App\Enums\SocialReplyStatus;
use App\Jobs\SendSocialPrivateReplyJob;
use App\Jobs\SendSocialReplyJob;
use App\Models\Channel;
use App\Models\InstagramThread;
use App\Models\SocialReplyDelivery;
use App\Models\Ticket;
use App\Models\TicketResponse;
use App\Models\User;
use App\Services\Social\PrivateReplyEligibility;
use App\Services\Social\Reply\MetaPrivateReplyService;
use App\Services\Social\Reply\SocialCommentReplierResolver;
use App\Support\TicketResponsePayload;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

function configureIgTargetEnv(): void
{
    config()->set('services.meta.page_token', 'SECRET_META_TOKEN');
    config()->set('services.meta.page_id', '1508992122294273');
    config()->set('services.meta.ig_user_id', '17841400008460056');
    config()->set('services.meta.ig_username', 'bps_palas');
    config()->set('services.meta.app_id', '1234567890');
    config()->set('services.meta.app_secret', 'SECRET_APP_SECRET');
    config()->set('services.meta.graph_version', 'v19.0');
    config()->set('services.meta.app_mode', 'development');

    Cache::forget('meta:page_token:1508992122294273');
    Cache::forget('meta:dm_scopes:'.md5('SECRET_META_TOKEN'));
}

function seedIgThreadTicketWithFollowUp(): array
{
    $channel = Channel::query()->firstOrCreate(
        ['slug' => 'sosial-media-instagram'],
        ['name' => 'Instagram', 'is_active' => true]
    );
    $thread = InstagramThread::create([
        'media_id' => 'media_kh64',
        'top_level_comment_id' => '18118706663037719',
    ]);

    $ticket = Ticket::create([
        'ticket_number' => 'I-1400/122026/KH64',
        'period' => '2026-12',
        'sequence' => 9201,
        'classification' => 'permintaan_informasi',
        'title' => 'Tanya data BPS',
        'channel_id' => $channel->id,
        'reporter_name' => 'syahridhoa_',
        'external_author_handle' => 'syahridhoa_',
        'ig_username' => 'syahridhoa_',
        'ig_comment_id' => '18118706663037719',
        'ig_root_comment_id' => '18118706663037719',
        'instagram_thread_id' => $thread->id,
        'content' => 'Halo min, cara cek data gimana?',
        'access_code' => Str::upper(Str::random(10)),
        'status' => 'baru',
        'source_app' => 'social_instagram',
        'external_id' => '18118706663037719',
        'external_parent_id' => 'media_kh64',
        'external_occurred_at' => now()->subMinutes(40),
    ]);

    $robertoResponse = TicketResponse::create([
        'ticket_id' => $ticket->id,
        'instagram_thread_id' => $thread->id,
        'user_id' => null,
        'type' => 'balasan_pelapor',
        'message' => '@bps_palas update nya ada apa aja min?',
        'ig_username' => 'roberto_hamidi98',
        'ig_comment_id' => '18080719826761856',
        'is_internal' => false,
        'sent_at' => now()->subMinutes(10),
    ]);

    return [$ticket, $robertoResponse];
}

it('tags roberto_hamidi98 when replying to roberto bubble and posts to top-level parent comment', function () {
    configureIgTargetEnv();
    Queue::fake();
    $admin = User::factory()->admin()->create();
    [$ticket, $robertoResponse] = seedIgThreadTicketWithFollowUp();

    $this->actingAs($admin)->post(
        route('dashboard.admin.incoming-reports.responses.store', ['ticket' => $ticket->id]),
        [
            'response_type' => 'respon_awal',
            'response_message' => 'Silakan cek rilis terbaru di web resmi kami ya.',
            'idempotency_key' => Str::uuid()->toString(),
            'expected_version' => $ticket->version,
            'send_to_social' => true,
            'reply_channel' => 'comment',
            'reply_to_comment_id' => $ticket->id,
            'reply_to_id' => $robertoResponse->id,
        ]
    )->assertSessionHasNoErrors();

    $adminResponse = TicketResponse::where('ticket_id', $ticket->id)
        ->where('user_id', $admin->id)
        ->firstOrFail();

    expect($adminResponse->reply_to_id)->toBe($robertoResponse->id);

    $delivery = SocialReplyDelivery::where('ticket_response_id', $adminResponse->id)->firstOrFail();
    expect($delivery->tag_username)->toBe('roberto_hamidi98')
        ->and($delivery->target_external_id)->toBe('18118706663037719');

    Http::fake([
        'https://graph.facebook.com/v19.0/18118706663037719/replies' => Http::response([
            'id' => 'ig_reply_to_roberto_1',
        ], 200),
    ]);

    (new SendSocialReplyJob($delivery->id))->handle(app(SocialCommentReplierResolver::class));
    $delivery->refresh();

    expect($delivery->status)->toBe(SocialReplyStatus::Sent);
    Http::assertSent(fn ($request) => $request->url() === 'https://graph.facebook.com/v19.0/18118706663037719/replies'
        && $request['message'] === '@roberto_hamidi98 Silakan cek rilis terbaru di web resmi kami ya.');
});

it('falls back to main reporter username when no reply_to_id is selected or target username is missing', function () {
    configureIgTargetEnv();
    Queue::fake();
    Log::spy();
    $admin = User::factory()->admin()->create();
    [$ticket, $robertoResponse] = seedIgThreadTicketWithFollowUp();

    $robertoResponse->update(['ig_username' => null]);

    $this->actingAs($admin)->post(
        route('dashboard.admin.incoming-reports.responses.store', ['ticket' => $ticket->id]),
        [
            'response_type' => 'respon_awal',
            'response_message' => 'Terima kasih sudah menghubungi BPS Padang Lawas.',
            'idempotency_key' => Str::uuid()->toString(),
            'expected_version' => $ticket->version,
            'send_to_social' => true,
            'reply_channel' => 'comment',
            'reply_to_comment_id' => $ticket->id,
            'reply_to_id' => $robertoResponse->id,
        ]
    )->assertSessionHasNoErrors();

    $delivery = SocialReplyDelivery::latest('id')->firstOrFail();
    expect($delivery->tag_username)->toBe('syahridhoa_');

    Log::shouldHaveReceived('warning')->atLeast()->once();
});

it('evaluates DM eligibility per target comment and sends DM to roberto comment id', function () {
    configureIgTargetEnv();
    $admin = User::factory()->admin()->create();
    [$ticket, $robertoResponse] = seedIgThreadTicketWithFollowUp();

    Http::fake([
        'https://graph.facebook.com/v19.0/debug_token*' => Http::response([
            'data' => ['is_valid' => true, 'scopes' => ['instagram_manage_messages']],
        ], 200),
    ]);

    // Tandai komentar utama @syahridhoa_ sudah pernah menerima DM.
    $rootAdminResp = TicketResponse::create([
        'ticket_id' => $ticket->id,
        'user_id' => $admin->id,
        'type' => 'respon_awal',
        'message' => 'DM ke syahridhoa_',
        'is_internal' => false,
        'sent_at' => now()->subMinutes(20),
    ]);
    SocialReplyDelivery::create([
        'ticket_response_id' => $rootAdminResp->id,
        'platform' => 'instagram',
        'reply_channel' => 'dm',
        'target_external_id' => '18118706663037719',
        'status' => SocialReplyStatus::Skipped,
        'dm_status' => SocialReplyStatus::Sent,
        'dm_message_id' => 'dm_root_1',
        'dm_sent_at' => now()->subMinutes(20),
    ]);

    $eligibilityService = app(PrivateReplyEligibility::class);
    $rootEligibility = $eligibilityService->forTicket($ticket);
    $robertoEligibility = $eligibilityService->forTicket($ticket, null, $robertoResponse);

    expect($rootEligibility['eligible'])->toBeFalse()
        ->and($rootEligibility['already_sent'])->toBeTrue()
        ->and($robertoEligibility['eligible'])->toBeTrue()
        ->and($robertoEligibility['already_sent'])->toBeFalse()
        ->and($robertoEligibility['target_external_id'])->toBe('18080719826761856');

    $robertoPayload = TicketResponsePayload::from($robertoResponse, $ticket);
    expect($robertoPayload['dm_already_sent'])->toBeFalse()
        ->and($robertoPayload['ig_comment_id'])->toBe('18080719826761856');

    // Pastikan pengiriman DM untuk target @roberto_hamidi98 memakai comment_id roberto.
    $adminReplyToRoberto = TicketResponse::create([
        'ticket_id' => $ticket->id,
        'user_id' => $admin->id,
        'reply_to_id' => $robertoResponse->id,
        'type' => 'respon_substantif',
        'message' => 'Berikut informasi lengkap untuk pertanyaan Anda.',
        'is_internal' => false,
        'sent_at' => now(),
    ]);
    $robertoDmDelivery = SocialReplyDelivery::create([
        'ticket_response_id' => $adminReplyToRoberto->id,
        'platform' => 'instagram',
        'reply_channel' => 'dm',
        'target_external_id' => '18118706663037719',
        'status' => SocialReplyStatus::Skipped,
        'dm_status' => SocialReplyStatus::Pending,
    ]);

    Http::fake([
        'https://graph.facebook.com/v19.0/1508992122294273?*' => Http::response([
            'id' => '1508992122294273',
            'access_token' => 'RESOLVED_PAGE_TOKEN',
        ], 200),
        'https://graph.facebook.com/v19.0/17841400008460056/messages' => Http::response([
            'recipient_id' => 'igsid_roberto',
            'message_id' => 'm_dm_roberto_1',
        ], 200),
    ]);

    (new SendSocialPrivateReplyJob($robertoDmDelivery->id))->handle(app(MetaPrivateReplyService::class));
    $robertoDmDelivery->refresh();

    expect($robertoDmDelivery->dm_status)->toBe(SocialReplyStatus::Sent)
        ->and($robertoDmDelivery->dm_message_id)->toBe('m_dm_roberto_1');

    Http::assertSent(fn ($request) => str_contains($request->url(), '/messages')
        && ($request->data()['recipient']['comment_id'] ?? null) === '18080719826761856');
});

it('does not flag reply to roberto as duplicate when admin only replied to syahridhoa_, but flags second reply to same target and honors confirm_duplicate', function () {
    configureIgTargetEnv();
    Queue::fake();
    $admin = User::factory()->admin()->create();
    [$ticket, $robertoResponse] = seedIgThreadTicketWithFollowUp();

    // Admin sudah membalas komentar utama @syahridhoa_ lebih dulu.
    TicketResponse::create([
        'ticket_id' => $ticket->id,
        'user_id' => $admin->id,
        'type' => 'respon_awal',
        'message' => '@syahridhoa_ halooo bisa update kapan ajaa',
        'is_internal' => false,
        'sent_at' => now()->subMinutes(15),
    ]);

    Http::fake([
        'https://graph.facebook.com/v19.0/*' => Http::response(['data' => []], 200),
    ]);

    // 1. Membalas @roberto_hamidi98: BUKAN duplikat, langsung berhasil tanpa peringatan!
    $resRoberto1 = $this->actingAs($admin)->postJson(
        route('dashboard.admin.incoming-reports.responses.store', ['ticket' => $ticket->id]),
        [
            'response_type' => 'respon_substantif',
            'response_message' => 'Untuk update data bisa langsung cek web kami ya.',
            'idempotency_key' => Str::uuid()->toString(),
            'expected_version' => $ticket->fresh()->version,
            'send_to_social' => true,
            'reply_channel' => 'comment',
            'reply_to_comment_id' => $ticket->id,
            'reply_to_id' => $robertoResponse->id,
        ]
    );
    $resRoberto1->assertCreated();

    $robertoReply = TicketResponse::latest('id')->firstOrFail();
    expect($robertoReply->reply_to_id)->toBe($robertoResponse->id);

    // 2. Membalas @roberto_hamidi98 kedua kalinya -> 409 duplicate_social_reply menyebut @roberto_hamidi98.
    $resRoberto2 = $this->actingAs($admin)->postJson(
        route('dashboard.admin.incoming-reports.responses.store', ['ticket' => $ticket->id]),
        [
            'response_type' => 'respon_substantif',
            'response_message' => 'Tambahan informasi untuk Anda.',
            'idempotency_key' => Str::uuid()->toString(),
            'expected_version' => $ticket->fresh()->version,
            'send_to_social' => true,
            'reply_channel' => 'comment',
            'reply_to_comment_id' => $ticket->id,
            'reply_to_id' => $robertoResponse->id,
        ]
    );
    $resRoberto2->assertStatus(409)
        ->assertJsonPath('data.code', 'duplicate_social_reply')
        ->assertJsonPath('data.existing_reply.target_username', 'roberto_hamidi98');

    // Dengan confirm_duplicate=true -> berhasil!
    $resRobertoConfirmed = $this->actingAs($admin)->postJson(
        route('dashboard.admin.incoming-reports.responses.store', ['ticket' => $ticket->id]),
        [
            'response_type' => 'respon_substantif',
            'response_message' => 'Tambahan informasi untuk Anda.',
            'idempotency_key' => Str::uuid()->toString(),
            'expected_version' => $ticket->fresh()->version,
            'send_to_social' => true,
            'reply_channel' => 'comment',
            'reply_to_comment_id' => $ticket->id,
            'reply_to_id' => $robertoResponse->id,
            'confirm_duplicate' => true,
        ]
    );
    $resRobertoConfirmed->assertCreated();

    // 3. Membalas @syahridhoa_ lagi -> 409 duplicate_social_reply menyebut @syahridhoa_, dan dengan confirm_duplicate=true berhasil.
    $resSyahridhoDup = $this->actingAs($admin)->postJson(
        route('dashboard.admin.incoming-reports.responses.store', ['ticket' => $ticket->id]),
        [
            'response_type' => 'respon_substantif',
            'response_message' => 'Balasan tambahan untuk syahridhoa_.',
            'idempotency_key' => Str::uuid()->toString(),
            'expected_version' => $ticket->fresh()->version,
            'send_to_social' => true,
            'reply_channel' => 'comment',
            'reply_to_comment_id' => $ticket->id,
        ]
    );
    $resSyahridhoDup->assertStatus(409)
        ->assertJsonPath('data.code', 'duplicate_social_reply')
        ->assertJsonPath('data.existing_reply.target_username', 'syahridhoa_');

    $resSyahridhoConfirmed = $this->actingAs($admin)->postJson(
        route('dashboard.admin.incoming-reports.responses.store', ['ticket' => $ticket->id]),
        [
            'response_type' => 'respon_substantif',
            'response_message' => 'Balasan tambahan untuk syahridhoa_.',
            'idempotency_key' => Str::uuid()->toString(),
            'expected_version' => $ticket->fresh()->version,
            'send_to_social' => true,
            'reply_channel' => 'comment',
            'reply_to_comment_id' => $ticket->id,
            'confirm_duplicate' => true,
        ]
    );
    $resSyahridhoConfirmed->assertCreated();
});

it('persists the final composed @mention message identical to Instagram payload, avoids double-tagging, and supports legacy responses without target', function () {
    configureIgTargetEnv();
    Queue::fake();
    $admin = User::factory()->admin()->create();
    [$ticket, $robertoResponse] = seedIgThreadTicketWithFollowUp();

    // 1. Tanpa awalan @mention -> server menyimpan '@roberto_hamidi98 ada fitur baru' di DB dan mengirim teks identik.
    $this->actingAs($admin)->postJson(
        route('dashboard.admin.incoming-reports.responses.store', ['ticket' => $ticket->id]),
        [
            'response_type' => 'respon_awal',
            'response_message' => 'ada fitur baru dan item baru pokoknya seruu',
            'idempotency_key' => Str::uuid()->toString(),
            'expected_version' => $ticket->version,
            'send_to_social' => true,
            'reply_channel' => 'comment',
            'reply_to_comment_id' => $ticket->id,
            'reply_to_id' => $robertoResponse->id,
        ]
    )->assertCreated();

    $saved = TicketResponse::where('ticket_id', $ticket->id)->where('user_id', $admin->id)->firstOrFail();
    expect($saved->message)->toBe('@roberto_hamidi98 ada fitur baru dan item baru pokoknya seruu')
        ->and($saved->target_username)->toBe('roberto_hamidi98')
        ->and($saved->reply_to_id)->toBe($robertoResponse->id);

    $payload = TicketResponsePayload::from($saved, $ticket);
    expect($payload['reply_target_username'])->toBe('roberto_hamidi98')
        ->and($payload['reply_to']['author_name'])->toBe('@roberto_hamidi98');

    $delivery = SocialReplyDelivery::where('ticket_response_id', $saved->id)->firstOrFail();
    Http::fake([
        'https://graph.facebook.com/v19.0/18118706663037719/replies' => Http::response(['id' => 'ig_ok_1'], 200),
    ]);
    (new SendSocialReplyJob($delivery->id))->handle(app(SocialCommentReplierResolver::class));
    Http::assertSent(fn ($req) => $req['message'] === $saved->message);

    // 2. Idempoten: sudah diawali @roberto_hamidi98 -> tidak digandakan.
    $this->actingAs($admin)->postJson(
        route('dashboard.admin.incoming-reports.responses.store', ['ticket' => $ticket->id]),
        [
            'response_type' => 'respon_substantif',
            'response_message' => '@roberto_hamidi98 info tambahan untuk Anda ya.',
            'idempotency_key' => Str::uuid()->toString(),
            'expected_version' => $ticket->fresh()->version,
            'send_to_social' => true,
            'reply_channel' => 'comment',
            'reply_to_comment_id' => $ticket->id,
            'reply_to_id' => $robertoResponse->id,
            'confirm_duplicate' => true,
        ]
    )->assertCreated();

    $saved2 = TicketResponse::latest('id')->firstOrFail();
    expect($saved2->message)->toBe('@roberto_hamidi98 info tambahan untuk Anda ya.');

    // 3. Data lama tanpa target_username & reply_to_id tetap aman dirender + backfill command idempoten.
    $legacy = TicketResponse::create([
        'ticket_id' => $ticket->id,
        'user_id' => $admin->id,
        'type' => 'respon_substantif',
        'message' => '@syahridhoa_ pesan lama tanpa target kolom',
        'is_internal' => false,
        'sent_at' => now(),
    ]);
    $legacyPayload = TicketResponsePayload::from($legacy, $ticket);
    expect($legacyPayload['message'])->toBe('@syahridhoa_ pesan lama tanpa target kolom');

    $this->artisan('social:backfill-reply-targets')->assertExitCode(0);
    expect($legacy->fresh()->target_username)->toBeNull();

    $this->artisan('social:backfill-reply-targets --execute')->assertExitCode(0);
    expect($legacy->fresh()->target_username)->toBe('syahridhoa_');
});
