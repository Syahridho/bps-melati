<?php

use App\Enums\EmailStatus;
use App\Enums\SocialReplyStatus;
use App\Jobs\SendSocialReplyJob;
use App\Models\Channel;
use App\Models\SocialReplyDelivery;
use App\Models\Ticket;
use App\Models\TicketResponse;
use App\Models\User;
use App\Services\Social\MetaTokenService;
use App\Services\Social\Reply\FacebookCommentReplier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

function seedFacebookTicket(array $overrides = []): Ticket
{
    $channel = Channel::query()->firstOrCreate(
        ['slug' => 'sosial-media-facebook'],
        ['name' => 'Facebook', 'is_active' => true]
    );

    return Ticket::create(array_merge([
        'ticket_number' => 'I-1400/122026/DQ1289',
        'period' => '2026-12',
        'sequence' => 1289,
        'classification' => 'permintaan_informasi',
        'title' => 'Tanya data BPS Palas',
        'channel_id' => $channel->id,
        'reporter_name' => 'Pelapor FB',
        'content' => 'Halo min, bagaimana cara mendapatkan data?',
        'access_code' => 'FBACCESS1234',
        'status' => 'baru',
        'is_read' => false,
        'source_app' => 'social_facebook',
        'external_id' => '122095171419568782_1611601573605865',
        'external_parent_id' => '1508992122294273_122095171419568782',
    ], $overrides));
}

it('resolves and uses Page Access Token (not user token) when replying to Facebook comments', function () {
    config()->set('services.meta.page_token', 'SECRET_USER_TOKEN_XYZ');
    config()->set('services.meta.page_id', '1508992122294273');
    config()->set('services.meta.graph_version', 'v19.0');
    Cache::forget('meta:page_token:1508992122294273');

    Http::fake([
        'https://graph.facebook.com/v19.0/1508992122294273?*' => Http::response([
            'id' => '1508992122294273',
            'access_token' => 'SECRET_PAGE_TOKEN_ABC',
        ], 200),
        'https://graph.facebook.com/v19.0/122095171419568782_1611601573605865/comments' => Http::response([
            'id' => '122095171419568782_999999999',
        ], 200),
    ]);

    $result = app(FacebookCommentReplier::class)->reply(
        '122095171419568782_1611601573605865',
        'Terima kasih, silakan datang ke kantor BPS Padang Lawas.'
    );

    expect($result->success)->toBeTrue();
    expect($result->platformReplyId)->toBe('122095171419568782_999999999');

    Http::assertSent(function ($request) {
        if (! str_contains($request->url(), '/comments')) {
            return false;
        }

        return $request->hasHeader('Authorization', 'Bearer SECRET_PAGE_TOKEN_ABC');
    });
});

it('translates Meta code 3 to non-retryable permission message, invalidates cache on 190, retries transient errors, and never logs tokens', function () {
    config()->set('services.meta.page_token', 'SECRET_USER_TOKEN_XYZ');
    config()->set('services.meta.page_id', '1508992122294273');
    config()->set('services.meta.graph_version', 'v19.0');
    Cache::forget('meta:page_token:1508992122294273');

    Log::spy();

    Http::fake([
        'https://graph.facebook.com/v19.0/1508992122294273?*' => Http::response([
            'id' => '1508992122294273',
            'access_token' => 'SECRET_PAGE_TOKEN_ABC',
        ], 200),
        'https://graph.facebook.com/v19.0/comment_perm/comments' => Http::response([
            'error' => [
                'message' => '(#3) Application does not have the capability to make this API call.',
                'type' => 'OAuthException',
                'code' => 3,
                'fbtrace_id' => 'TRACE123',
            ],
        ], 400),
        'https://graph.facebook.com/v19.0/comment_temp/comments' => Http::response([
            'error' => [
                'message' => 'Temporarily unavailable',
                'type' => 'OAuthException',
                'code' => 2,
                'fbtrace_id' => 'TRACE456',
            ],
        ], 500),
        'https://graph.facebook.com/v19.0/comment_190/comments' => Http::response([
            'error' => [
                'message' => 'Error validating access token',
                'type' => 'OAuthException',
                'code' => 190,
                'fbtrace_id' => 'TRACE789',
            ],
        ], 401),
    ]);

    $replier = app(FacebookCommentReplier::class);

    $res3 = $replier->reply('comment_perm', 'Balasan uji coba izin');
    expect($res3->success)->toBeFalse();
    expect($res3->retryable)->toBeFalse();
    expect($res3->errorMessage)->toContain('pages_manage_engagement');

    $resTemp = $replier->reply('comment_temp', 'Balasan uji coba sementara');
    expect($resTemp->success)->toBeFalse();
    expect($resTemp->retryable)->toBeTrue();

    $res190 = $replier->reply('comment_190', 'Balasan uji coba token kedaluwarsa');
    expect($res190->success)->toBeFalse();
    expect($res190->retryable)->toBeFalse();
    expect(Cache::has('meta:page_token:1508992122294273'))->toBeFalse();

    // Pastikan nilai token tidak pernah tertulis ke log.
    Log::shouldNotHaveReceived('warning', function ($message, $context = []) {
        $serialized = json_encode($context);

        return str_contains((string) $serialized, 'SECRET_USER_TOKEN_XYZ')
            || str_contains((string) $serialized, 'SECRET_PAGE_TOKEN_ABC');
    });
});

it('keeps resend idempotent when a reply already has a platform_reply_id', function () {
    config()->set('services.meta.page_token', 'SECRET_USER_TOKEN_XYZ');
    config()->set('services.meta.page_id', '1508992122294273');

    $admin = User::factory()->create(['role' => 'admin']);
    $ticket = seedFacebookTicket(['status' => 'respon_awal']);

    $response = TicketResponse::create([
        'ticket_id' => $ticket->id,
        'user_id' => $admin->id,
        'type' => 'respon_awal',
        'is_internal' => false,
        'is_system' => false,
        'message' => 'Terima kasih, laporan sudah kami proses.',
        'email_status' => EmailStatus::Skipped,
        'sent_at' => now(),
    ]);

    $delivery = SocialReplyDelivery::create([
        'ticket_response_id' => $response->id,
        'platform' => 'facebook',
        'target_external_id' => $ticket->external_id,
        'status' => SocialReplyStatus::Sent,
        'platform_reply_id' => 'fb_reply_already_sent_1',
    ]);

    Http::fake();

    SendSocialReplyJob::dispatchSync($delivery->id);

    Http::assertNothingSent();
});

it('rejects single-token junk like strict-origin-when-cross-origin and <10 char replies on public social channels, allows internal notes, and blocks resending junk', function () {
    Queue::fake();

    $admin = User::factory()->create(['role' => 'admin']);
    $ticket = seedFacebookTicket();

    // Pesan satu token tanpa spasi (30 karakter) ditolak di server untuk balasan publik.
    $this->actingAs($admin)
        ->postJson(route('dashboard.admin.incoming-reports.responses.store', ['ticket' => $ticket->id]), [
            'response_type' => 'respon_awal',
            'response_message' => 'strict-origin-when-cross-origin',
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors('response_message');

    // Pesan < 10 karakter ditolak.
    $this->actingAs($admin)
        ->postJson(route('dashboard.admin.incoming-reports.responses.store', ['ticket' => $ticket->id]), [
            'response_type' => 'respon_awal',
            'response_message' => 'halo kak',
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors('response_message');

    // Catatan internal tetap diperbolehkan.
    $this->actingAs($admin)
        ->postJson(route('dashboard.admin.incoming-reports.responses.store', ['ticket' => $ticket->id]), [
            'response_type' => 'respon_awal',
            'response_message' => 'strict-origin-when-cross-origin',
            'force_internal' => true,
        ])
        ->assertSuccessful();

    // Tanggapan #35 lama yang terlanjur berisi teks sampah tidak boleh dikirim ulang ke Facebook, tetapi tidak dihapus.
    $junkResponse = TicketResponse::create([
        'ticket_id' => $ticket->id,
        'user_id' => $admin->id,
        'type' => 'respon_substantif',
        'is_internal' => false,
        'is_system' => false,
        'message' => 'strict-origin-when-cross-origin',
        'email_status' => EmailStatus::Skipped,
        'sent_at' => now(),
    ]);

    SocialReplyDelivery::create([
        'ticket_response_id' => $junkResponse->id,
        'platform' => 'facebook',
        'target_external_id' => $ticket->external_id,
        'status' => SocialReplyStatus::Failed,
        'error_code' => '3',
        'error_message' => 'Gagal membalas komentar Facebook (kode 3).',
    ]);

    $this->actingAs($admin)
        ->post(route('dashboard.admin.incoming-reports.responses.resend-social', ['ticket' => $ticket->id, 'response' => $junkResponse->id]))
        ->assertSessionHasErrors('social_delivery');

    expect($junkResponse->fresh())->not->toBeNull();
});

it('reports Facebook required permissions and App ID/Secret warning separately in MetaTokenService::check', function () {
    config()->set('services.meta.page_token', 'SECRET_USER_TOKEN_XYZ');
    config()->set('services.meta.page_id', '1508992122294273');
    config()->set('services.meta.app_id', '');
    config()->set('services.meta.app_secret', '');
    config()->set('services.meta.graph_version', 'v19.0');
    Cache::forget('meta:page_token:1508992122294273');
    Cache::forget('meta:diagnostics');

    Http::fake([
        'https://graph.facebook.com/v19.0/me/permissions*' => Http::response([
            'data' => [
                ['permission' => 'pages_manage_engagement', 'status' => 'granted'],
                ['permission' => 'pages_read_engagement', 'status' => 'granted'],
                ['permission' => 'pages_show_list', 'status' => 'granted'],
                ['permission' => 'pages_read_user_content', 'status' => 'granted'],
                ['permission' => 'instagram_basic', 'status' => 'granted'],
                ['permission' => 'instagram_manage_comments', 'status' => 'granted'],
            ],
        ], 200),
        'https://graph.facebook.com/v19.0/1508992122294273?*' => Http::response([
            'id' => '1508992122294273',
            'access_token' => 'SECRET_PAGE_TOKEN_ABC',
        ], 200),
    ]);

    $summary = app(MetaTokenService::class)->check(notify: false);

    expect($summary['app_credentials_warning'])->toContain('App ID/Secret belum dikonfigurasi');
    expect($summary['facebook']['ok'])->toBeTrue();
    expect($summary['facebook']['page_token_resolved'])->toBeTrue();
    expect($summary['instagram']['ok'])->toBeTrue();
});
