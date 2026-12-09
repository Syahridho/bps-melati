<?php

use App\Enums\SocialReplyStatus;
use App\Jobs\SendSocialPrivateReplyJob;
use App\Jobs\SendSocialReplyJob;
use App\Models\Channel;
use App\Models\SocialReplyDelivery;
use App\Models\Ticket;
use App\Models\TicketResponse;
use App\Models\User;
use App\Services\Social\FacebookCommentFetcher;
use App\Services\Social\Reply\MetaPrivateReplyService;
use App\Services\Social\Reply\SocialCommentReplierResolver;
use App\Services\Social\SocialCommentImporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

function configureFbTagEnv(): void
{
    config()->set('services.meta.page_token', 'SECRET_META_TOKEN');
    config()->set('services.meta.page_id', '1508992122294273');
    config()->set('services.meta.ig_user_id', '17841400008460056');
    config()->set('services.meta.app_id', '1234567890');
    config()->set('services.meta.app_secret', 'SECRET_APP_SECRET');
    config()->set('services.meta.graph_version', 'v19.0');
    config()->set('services.meta.app_mode', 'development');

    Cache::forget('meta:page_token:1508992122294273');
    Cache::forget('meta:dm_scopes:'.md5('SECRET_META_TOKEN'));
}

function seedFbTagTicket(array $overrides = [], string $platform = 'facebook'): Ticket
{
    static $seq = 8800;
    $seq++;

    $isIg = $platform === 'instagram';
    $channel = Channel::query()->firstOrCreate(
        ['slug' => $isIg ? 'sosial-media-instagram' : 'sosial-media-facebook'],
        ['name' => $isIg ? 'Instagram' : 'Facebook', 'is_active' => true]
    );

    return Ticket::create(array_merge([
        'ticket_number' => sprintf('I-1400/122026/%s%d', $isIg ? 'IT' : 'FT', $seq),
        'period' => '2026-12',
        'sequence' => $seq,
        'classification' => 'permintaan_informasi',
        'title' => 'Tanya data BPS',
        'channel_id' => $channel->id,
        'reporter_name' => $isIg ? 'syahridhoa_' : 'Syahridho Pratama',
        'external_author_handle' => $isIg ? 'syahridhoa_' : '987654321098765',
        'ig_username' => $isIg ? 'syahridhoa_' : null,
        'ig_comment_id' => $isIg ? '181187066630377'.$seq : null,
        'content' => 'Halo min, cara cek data gimana?',
        'access_code' => Str::upper(Str::random(10)),
        'status' => 'baru',
        'is_read' => false,
        'source_app' => $isIg ? 'social_instagram' : 'social_facebook',
        'external_id' => $isIg ? '181187066630377'.$seq : '122095171419568782_161160157360'.$seq,
        'external_parent_id' => $isIg ? 'DgMNhM2ObwF' : '1508992122294273_122095171419568782',
    ], $overrides));
}

function seedFbTagDelivery(Ticket $ticket, User $admin, string $message, bool $tagRequested = true, string $channel = 'comment'): SocialReplyDelivery
{
    $response = TicketResponse::create([
        'ticket_id' => $ticket->id,
        'user_id' => $admin->id,
        'type' => 'respon_awal',
        'message' => $message,
        'is_internal' => false,
        'sent_at' => now(),
    ]);

    return SocialReplyDelivery::create([
        'ticket_response_id' => $response->id,
        'platform' => $ticket->socialPlatform() ?? 'facebook',
        'reply_channel' => $channel,
        'tag_requested' => $tagRequested,
        'target_external_id' => (string) $ticket->external_id,
        'status' => $channel === 'dm' ? SocialReplyStatus::Skipped : SocialReplyStatus::Pending,
        'dm_status' => in_array($channel, ['dm', 'both'], true) ? SocialReplyStatus::Pending : null,
        'queued_at' => now(),
    ]);
}

it('sends real Facebook @[id] tag when user ID is available and Graph API accepts it', function () {
    configureFbTagEnv();
    Log::spy();
    $admin = User::factory()->admin()->create();
    $ticket = seedFbTagTicket();
    $adminText = 'Silakan akses data resmi melalui palas.bps.go.id ya.';
    $delivery = seedFbTagDelivery($ticket, $admin, $adminText, true);

    Http::fake([
        'https://graph.facebook.com/v19.0/1508992122294273?*' => Http::response([
            'id' => '1508992122294273',
            'access_token' => 'RESOLVED_PAGE_TOKEN',
        ], 200),
        'https://graph.facebook.com/v19.0/122095171419568782_161160157360'.$ticket->sequence.'/comments' => Http::response([
            'id' => '122095171419568782_555666777',
        ], 200),
    ]);

    (new SendSocialReplyJob($delivery->id))->handle(app(SocialCommentReplierResolver::class));
    $delivery->refresh();

    expect($delivery->status)->toBe(SocialReplyStatus::Sent)
        ->and($delivery->tag_requested)->toBeTrue()
        ->and($delivery->tag_mode)->toBe('real')
        ->and($delivery->tag_error_code)->toBeNull();

    Http::assertSent(fn ($request) => str_contains($request->url(), '/comments')
        && $request['message'] === '@[987654321098765] '.$adminText);

    Log::shouldNotHaveReceived('info', fn ($msg, $ctx = []) => str_contains(json_encode([$msg, $ctx]) ?: '', '987654321098765'));
});

it('falls back once to @Name text_only when Facebook rejects real @[id] tag', function () {
    configureFbTagEnv();
    $admin = User::factory()->admin()->create();
    $ticket = seedFbTagTicket();
    $adminText = 'Terima kasih, silakan datang ke kantor BPS Padang Lawas.';
    $delivery = seedFbTagDelivery($ticket, $admin, $adminText, true);

    $attempt = 0;
    Http::fake([
        'https://graph.facebook.com/v19.0/1508992122294273?*' => Http::response([
            'id' => '1508992122294273',
            'access_token' => 'RESOLVED_PAGE_TOKEN',
        ], 200),
        'https://graph.facebook.com/v19.0/122095171419568782_161160157360'.$ticket->sequence.'/comments' => function () use (&$attempt) {
            $attempt++;
            if ($attempt === 1) {
                return Http::response([
                    'error' => ['code' => 100, 'message' => 'Invalid mention target'],
                ], 400);
            }

            return Http::response([
                'id' => '122095171419568782_fallback_1',
            ], 200);
        },
    ]);

    (new SendSocialReplyJob($delivery->id))->handle(app(SocialCommentReplierResolver::class));
    $delivery->refresh();

    expect($attempt)->toBe(2)
        ->and($delivery->status)->toBe(SocialReplyStatus::Sent)
        ->and($delivery->tag_mode)->toBe('text_only')
        ->and($delivery->tag_error_code)->toBe('100');

    Http::assertSent(fn ($request) => str_contains($request->url(), '/comments')
        && $request['message'] === '@Syahridho Pratama '.$adminText);
});

it('falls back to @Name when user ID is missing and sends without tag when name is also missing', function () {
    configureFbTagEnv();
    $admin = User::factory()->admin()->create();

    $ticketWithNameOnly = seedFbTagTicket(['external_author_handle' => null, 'reporter_name' => 'Budi Santoso']);
    $deliveryNameOnly = seedFbTagDelivery($ticketWithNameOnly, $admin, 'Data tersedia pada publikasi daerah dalam angka.', true);

    $ticketNoIdentity = seedFbTagTicket(['external_author_handle' => null, 'reporter_name' => '']);
    $deliveryNoIdentity = seedFbTagDelivery($ticketNoIdentity, $admin, 'Silakan hubungi layanan kami pada hari kerja.', true);

    Http::fake([
        'https://graph.facebook.com/v19.0/1508992122294273?*' => Http::response([
            'id' => '1508992122294273',
            'access_token' => 'RESOLVED_PAGE_TOKEN',
        ], 200),
        'https://graph.facebook.com/v19.0/*/comments' => Http::response([
            'id' => '122095171419568782_ok',
        ], 200),
    ]);

    (new SendSocialReplyJob($deliveryNameOnly->id))->handle(app(SocialCommentReplierResolver::class));
    (new SendSocialReplyJob($deliveryNoIdentity->id))->handle(app(SocialCommentReplierResolver::class));

    $deliveryNameOnly->refresh();
    $deliveryNoIdentity->refresh();

    expect($deliveryNameOnly->tag_mode)->toBe('text_only')
        ->and($deliveryNoIdentity->tag_mode)->toBe('none');

    Http::assertSent(fn ($request) => str_contains($request->url(), '/comments')
        && $request['message'] === '@Budi Santoso Data tersedia pada publikasi daerah dalam angka.');
    Http::assertSent(fn ($request) => str_contains($request->url(), '/comments')
        && $request['message'] === 'Silakan hubungi layanan kami pada hari kerja.');
});

it('sends without tag when tag_reporter checkbox is unchecked', function () {
    configureFbTagEnv();
    $admin = User::factory()->admin()->create();
    $ticket = seedFbTagTicket();
    $adminText = 'Terima kasih telah menghubungi BPS Kabupaten Padang Lawas.';

    Queue::fake();

    $this->actingAs($admin)->post(
        route('dashboard.admin.incoming-reports.responses.store', ['ticket' => $ticket->id]),
        [
            'response_type' => 'respon_awal',
            'response_message' => $adminText,
            'idempotency_key' => Str::uuid()->toString(),
            'expected_version' => $ticket->version,
            'send_to_social' => true,
            'reply_channel' => 'comment',
            'tag_reporter' => false,
        ]
    )->assertSessionHasNoErrors();

    $delivery = SocialReplyDelivery::whereHas('ticketResponse', fn ($q) => $q->where('ticket_id', $ticket->id))->firstOrFail();
    expect($delivery->tag_requested)->toBeFalse();

    Http::fake([
        'https://graph.facebook.com/v19.0/1508992122294273?*' => Http::response([
            'id' => '1508992122294273',
            'access_token' => 'RESOLVED_PAGE_TOKEN',
        ], 200),
        'https://graph.facebook.com/v19.0/*/comments' => Http::response([
            'id' => '122095171419568782_plain',
        ], 200),
    ]);

    (new SendSocialReplyJob($delivery->id))->handle(app(SocialCommentReplierResolver::class));
    $delivery->refresh();

    expect($delivery->tag_mode)->toBe('none');
    Http::assertSent(fn ($request) => str_contains($request->url(), '/comments') && $request['message'] === $adminText);
});

it('keeps DM-only replies plain without tag and unaffected', function () {
    configureFbTagEnv();
    Queue::fake();
    $admin = User::factory()->admin()->create();
    $ticket = seedFbTagTicket();
    $adminText = 'Halo, berikut tautan unduhan data yang Anda minta.';

    Http::fake([
        'https://graph.facebook.com/v19.0/debug_token*' => Http::response([
            'data' => ['is_valid' => true, 'scopes' => ['pages_messaging', 'pages_manage_engagement', 'pages_read_engagement']],
        ], 200),
    ]);

    $this->actingAs($admin)->post(
        route('dashboard.admin.incoming-reports.responses.store', ['ticket' => $ticket->id]),
        [
            'response_type' => 'respon_awal',
            'response_message' => $adminText,
            'idempotency_key' => Str::uuid()->toString(),
            'expected_version' => $ticket->version,
            'send_to_social' => true,
            'reply_channel' => 'dm',
            'tag_reporter' => true,
        ]
    )->assertSessionHasNoErrors();

    $delivery = SocialReplyDelivery::whereHas('ticketResponse', fn ($q) => $q->where('ticket_id', $ticket->id))->firstOrFail();
    expect($delivery->tag_requested)->toBeFalse();

    Http::fake([
        'https://graph.facebook.com/v19.0/1508992122294273?*' => Http::response([
            'id' => '1508992122294273',
            'access_token' => 'RESOLVED_PAGE_TOKEN',
        ], 200),
        'https://graph.facebook.com/v19.0/1508992122294273/messages' => Http::response([
            'message_id' => 'm_dm_plain_1',
        ], 200),
    ]);

    (new SendSocialPrivateReplyJob($delivery->id))->handle(app(MetaPrivateReplyService::class));

    Http::assertSent(fn ($request) => str_contains($request->url(), '/messages')
        && ($request->data()['message']['text'] ?? null) === $adminText);
});

it('tags Facebook comment while keeping DM plain in Komentar + DM mode', function () {
    configureFbTagEnv();
    $admin = User::factory()->admin()->create();
    $ticket = seedFbTagTicket();
    $adminText = 'Kami telah mengirimkan dokumen panduan melalui DM.';
    $delivery = seedFbTagDelivery($ticket, $admin, $adminText, true, 'both');

    Http::fake([
        'https://graph.facebook.com/v19.0/1508992122294273?*' => Http::response([
            'id' => '1508992122294273',
            'access_token' => 'RESOLVED_PAGE_TOKEN',
        ], 200),
        'https://graph.facebook.com/v19.0/122095171419568782_161160157360'.$ticket->sequence.'/comments' => Http::response([
            'id' => '122095171419568782_tagged_1',
        ], 200),
        'https://graph.facebook.com/v19.0/1508992122294273/messages' => Http::response([
            'message_id' => 'm_both_dm_1',
        ], 200),
    ]);

    (new SendSocialReplyJob($delivery->id))->handle(app(SocialCommentReplierResolver::class));
    (new SendSocialPrivateReplyJob($delivery->id))->handle(app(MetaPrivateReplyService::class));

    $delivery->refresh();
    expect($delivery->status)->toBe(SocialReplyStatus::Sent)
        ->and($delivery->tag_mode)->toBe('real')
        ->and($delivery->dm_status)->toBe(SocialReplyStatus::Sent);

    Http::assertSent(fn ($request) => str_contains($request->url(), '/comments')
        && $request['message'] === '@[987654321098765] '.$adminText);
    Http::assertSent(fn ($request) => str_contains($request->url(), '/messages')
        && ($request->data()['message']['text'] ?? null) === $adminText);
});

it('sanitizes special characters in reporter name and avoids double tagging', function () {
    configureFbTagEnv();
    $admin = User::factory()->admin()->create();
    $ticket1 = seedFbTagTicket([
        'external_author_handle' => null,
        'reporter_name' => "[Admin] @Syahridho\nTest",
    ]);
    $delivery1 = seedFbTagDelivery($ticket1, $admin, 'Silakan cek kembali tabel statistik.', true);

    $ticket2 = seedFbTagTicket([
        'external_author_handle' => null,
        'reporter_name' => "[Admin] @Syahridho\nTest",
    ]);
    $delivery2 = seedFbTagDelivery($ticket2, $admin, '@Admin Syahridho Test silakan cek kembali tabel statistik.', true);

    Http::fake([
        'https://graph.facebook.com/v19.0/1508992122294273?*' => Http::response([
            'id' => '1508992122294273',
            'access_token' => 'RESOLVED_PAGE_TOKEN',
        ], 200),
        'https://graph.facebook.com/v19.0/*/comments' => Http::response([
            'id' => '122095171419568782_sanitized',
        ], 200),
    ]);

    (new SendSocialReplyJob($delivery1->id))->handle(app(SocialCommentReplierResolver::class));
    (new SendSocialReplyJob($delivery2->id))->handle(app(SocialCommentReplierResolver::class));

    Http::assertSent(fn ($request) => str_contains($request->url(), '/comments')
        && $request['message'] === '@Admin Syahridho Test Silakan cek kembali tabel statistik.');
    Http::assertSent(fn ($request) => str_contains($request->url(), '/comments')
        && $request['message'] === '@Admin Syahridho Test silakan cek kembali tabel statistik.');
});

it('keeps Instagram mention behavior unchanged and preserves tag_requested on Facebook retry', function () {
    configureFbTagEnv();
    $admin = User::factory()->admin()->create();

    $igTicket = seedFbTagTicket([], 'instagram');
    $igDelivery = seedFbTagDelivery($igTicket, $admin, 'Silakan cek bio kami ya kak.', false);
    $igDelivery->update(['tag_username' => 'syahridhoa_']);

    Http::fake([
        'https://graph.facebook.com/v19.0/1508992122294273?*' => Http::response([
            'id' => '1508992122294273',
            'access_token' => 'RESOLVED_PAGE_TOKEN',
        ], 200),
        'https://graph.facebook.com/v19.0/'.$igTicket->external_id.'/replies' => Http::response([
            'id' => 'ig_reply_999',
        ], 200),
    ]);

    (new SendSocialReplyJob($igDelivery->id))->handle(app(SocialCommentReplierResolver::class));
    $igDelivery->refresh();
    expect($igDelivery->status)->toBe(SocialReplyStatus::Sent)
        ->and($igDelivery->tag_mode)->toBeNull();

    Http::assertSent(fn ($request) => str_contains($request->url(), '/replies')
        && $request['message'] === '@syahridhoa_ Silakan cek bio kami ya kak.');

    // Retry Facebook mempertahankan tag_requested = true.
    Queue::fake();
    $fbTicket = seedFbTagTicket();
    $fbDelivery = seedFbTagDelivery($fbTicket, $admin, 'Silakan kunjungi kantor kami.', true);
    $fbDelivery->update([
        'status' => SocialReplyStatus::Failed,
        'last_error_code' => '4',
        'last_error_message' => 'Rate limit',
    ]);

    $this->actingAs($admin)->post(
        route('dashboard.admin.incoming-reports.responses.resend-social', [
            'ticket' => $fbTicket->id,
            'response' => $fbDelivery->ticket_response_id,
        ]),
        ['channel' => 'comment']
    )->assertSessionHasNoErrors();

    $fbDelivery->refresh();
    expect($fbDelivery->status)->toBe(SocialReplyStatus::Pending)
        ->and($fbDelivery->tag_requested)->toBeTrue();
});

it('imports Facebook comments with from{id,name} populated and handles missing from gracefully as Anonim', function () {
    configureFbTagEnv();
    $channel = Channel::query()->firstOrCreate(
        ['slug' => 'sosial-media-facebook'],
        ['name' => 'Facebook', 'is_active' => true]
    );

    Http::fake([
        'https://graph.facebook.com/v19.0/1508992122294273?*' => Http::response([
            'id' => '1508992122294273',
            'access_token' => 'RESOLVED_PAGE_TOKEN',
        ], 200),
        'https://graph.facebook.com/v19.0/1508992122294273/posts*' => Http::response([
            'data' => [
                ['id' => '1508992122294273_post_1', 'created_time' => now()->toIso8601String()],
            ],
        ], 200),
        'https://graph.facebook.com/v19.0/1508992122294273_post_1/comments*' => Http::response([
            'data' => [
                [
                    'id' => '1508992122294273_c_with_from',
                    'message' => 'Bagaimana cara mendapatkan data inflasi?',
                    'from' => ['id' => '555666777888', 'name' => "Syahridhoo\nTest"],
                    'created_time' => now()->toIso8601String(),
                ],
                [
                    'id' => '1508992122294273_c_without_from',
                    'message' => 'Dimana alamat kantor BPS Padang Lawas?',
                    'created_time' => now()->toIso8601String(),
                ],
            ],
        ], 200),
    ]);

    $comments = app(FacebookCommentFetcher::class)->fetchNewComments(null);
    app(SocialCommentImporter::class)->import('facebook', $channel, $comments);

    $withFrom = Ticket::where('external_id', '1508992122294273_c_with_from')->firstOrFail();
    $withoutFrom = Ticket::where('external_id', '1508992122294273_c_without_from')->firstOrFail();

    expect($withFrom->reporter_name)->toBe('Syahridhoo Test')
        ->and($withFrom->external_author_handle)->toBe('555666777888')
        ->and($withoutFrom->reporter_name)->toBeNull()
        ->and($withoutFrom->external_author_handle)->toBeNull();
});
