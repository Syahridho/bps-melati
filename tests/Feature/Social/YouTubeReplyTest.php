<?php

use App\Enums\DutyStatus;
use App\Enums\SocialConnectionStatus;
use App\Enums\SocialReplyStatus;
use App\Enums\UserRole;
use App\Jobs\SendSocialReplyJob;
use App\Models\Channel;
use App\Models\DutySchedule;
use App\Models\SocialConnection;
use App\Models\SocialReplyDelivery;
use App\Models\Ticket;
use App\Models\TicketResponse;
use App\Models\User;
use App\Notifications\YouTubeNeedsReauthNotification;
use App\Services\Social\Reply\SocialCommentReplierResolver;
use App\Services\Social\Reply\YouTubeCommentReplier;
use App\Support\TicketResponsePayload;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;

use function Pest\Laravel\actingAs;

uses(RefreshDatabase::class);

function makeYouTubeTicket(array $overrides = []): Ticket
{
    $channel = Channel::firstOrCreate(
        ['slug' => 'sosial-media-youtube'],
        ['name' => 'YouTube', 'sort_order' => 3, 'is_active' => true],
    );

    static $seq = 1;
    $currentSeq = $seq++;

    return Ticket::create(array_merge([
        'ticket_number' => 'I-1400/122026/YT'.sprintf('%04d', $currentSeq),
        'period' => '2026-12',
        'sequence' => $currentSeq,
        'classification' => 'permintaan_informasi',
        'title' => 'Tanya data BPS di YouTube',
        'channel_id' => $channel->id,
        'reporter_name' => 'Penonton YouTube',
        'content' => 'Di mana unduh tabel kemiskinan Riau?',
        'status' => 'baru',
        'source_app' => 'social_youtube',
        'external_id' => 'UgxTopLevelComment'.$currentSeq,
        'external_parent_id' => 'dQw4w9WgXcQ',
        'external_permalink' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ&lc=UgxTopLevelComment'.$currentSeq,
        'assignment_mode' => 'free',
    ], $overrides));
}

function connectYouTube(User $admin): SocialConnection
{
    return SocialConnection::create([
        'provider' => 'youtube',
        'external_channel_id' => 'UC_MELATI_CHANNEL',
        'channel_title' => 'BPS Provinsi Riau',
        'access_token' => 'ya29.valid-youtube-token',
        'refresh_token' => '1//valid-refresh-token',
        'expires_at' => now()->addHour(),
        'status' => SocialConnectionStatus::Connected,
        'connected_by' => $admin->id,
        'connected_at' => now(),
    ]);
}

test('youtube replier sends comments.insert with parentId and textOriginal and normalizes nested reply id', function () {
    $admin = User::factory()->create(['role' => UserRole::Admin]);
    connectYouTube($admin);

    Http::fake([
        'https://www.googleapis.com/youtube/v3/comments*' => Http::response([
            'id' => 'UgxTopLevelComment123.Reply999',
        ], 200),
    ]);

    $replier = app(YouTubeCommentReplier::class);
    $result = $replier->reply('UgxTopLevelComment123.Child456', "Halo,\x00 silakan unduh di riau.bps.go.id.");

    expect($result->success)->toBeTrue()
        ->and($result->platformReplyId)->toBe('UgxTopLevelComment123.Reply999');

    Http::assertSent(function ($request) {
        return str_starts_with($request->url(), 'https://www.googleapis.com/youtube/v3/comments?part=snippet')
            && $request->hasHeader('Authorization', 'Bearer ya29.valid-youtube-token')
            && $request['snippet']['parentId'] === 'UgxTopLevelComment123'
            && $request['snippet']['textOriginal'] === 'Halo, silakan unduh di riau.bps.go.id.';
    });
});

test('youtube replier blocks empty, overly long, or system-alert/internal-url text', function () {
    $admin = User::factory()->create(['role' => UserRole::Admin]);
    connectYouTube($admin);

    Http::fake();
    $replier = app(YouTubeCommentReplier::class);

    expect($replier->reply('Ugx1', '   ')->success)->toBeFalse()
        ->and($replier->reply('Ugx1', str_repeat('a', 10001))->success)->toBeFalse()
        ->and($replier->reply('Ugx1', 'Lihat /dashboard/admin/incoming-reports/123')->success)->toBeFalse()
        ->and($replier->reply('Ugx1', 'Gagal mengirim ke YouTube: sesuatu')->success)->toBeFalse();

    Http::assertNothingSent();
});

test('SendSocialReplyJob sends youtube reply once and is idempotent on repeat', function () {
    Event::fake();

    $admin = User::factory()->create(['role' => UserRole::Admin]);
    connectYouTube($admin);
    $ticket = makeYouTubeTicket();

    $response = TicketResponse::create([
        'ticket_id' => $ticket->id,
        'user_id' => $admin->id,
        'type' => 'respon_awal',
        'message' => 'Data tersedia di portal resmi BPS Riau.',
        'sent_at' => now(),
    ]);

    $delivery = SocialReplyDelivery::create([
        'ticket_response_id' => $response->id,
        'platform' => 'youtube',
        'status' => SocialReplyStatus::Pending,
        'target_external_id' => $ticket->external_id,
        'attempts' => 0,
    ]);

    Http::fake([
        'https://www.googleapis.com/youtube/v3/comments*' => Http::response([
            'id' => 'UgxTopLevelComment123.Reply888',
        ], 200),
    ]);

    (new SendSocialReplyJob($delivery->id))->handle(app(SocialCommentReplierResolver::class));

    $delivery->refresh();
    expect($delivery->status)->toBe(SocialReplyStatus::Sent)
        ->and($delivery->platform_reply_id)->toBe('UgxTopLevelComment123.Reply888');

    $payload = TicketResponsePayload::from($response->fresh(), $ticket);
    expect($payload['social_delivery']['external_url'])
        ->toBe('https://www.youtube.com/watch?v=dQw4w9WgXcQ&lc=UgxTopLevelComment123.Reply888');

    // Jalankan job kedua kali: tidak boleh memanggil API lagi.
    (new SendSocialReplyJob($delivery->id))->handle(app(SocialCommentReplierResolver::class));
    Http::assertSentCount(1);
});

test('youtube error classification handles 401, quotaExceeded, commentsDisabled, 404, and 5xx + manual resend', function () {
    Event::fake();
    Notification::fake();

    $admin = User::factory()->create(['role' => UserRole::Admin, 'is_active' => true]);
    connectYouTube($admin);
    $replier = app(YouTubeCommentReplier::class);

    Http::fake([
        'https://www.googleapis.com/youtube/v3/comments*' => Http::sequence()
            ->push(['error' => ['code' => 401, 'errors' => [['reason' => 'authError']]]], 401)
            ->push(['error' => ['code' => 403, 'errors' => [['reason' => 'quotaExceeded']]]], 403)
            ->push(['error' => ['code' => 403, 'errors' => [['reason' => 'commentsDisabled']]]], 403)
            ->push(['error' => ['code' => 404, 'errors' => [['reason' => 'commentNotFound']]]], 404)
            ->push([], 500),
    ]);

    // 1. 401 -> needs_reauth + notify admin
    $r401 = $replier->reply('Ugx1', 'Tes');
    expect($r401->success)->toBeFalse()
        ->and($r401->retryable)->toBeFalse()
        ->and($r401->errorMessage)->toBe('YouTube perlu dihubungkan ulang.')
        ->and(SocialConnection::where('provider', 'youtube')->value('status'))->toBe(SocialConnectionStatus::NeedsReauth);
    Notification::assertSentTo($admin, YouTubeNeedsReauthNotification::class);

    // Pulihkan koneksi untuk tes berikutnya.
    SocialConnection::where('provider', 'youtube')->update(['status' => SocialConnectionStatus::Connected]);

    // 2. 403 quotaExceeded -> gagal tanpa retry cepat, pesan jelas
    $rQuota = $replier->reply('Ugx1', 'Tes');
    expect($rQuota->success)->toBeFalse()
        ->and($rQuota->retryable)->toBeFalse()
        ->and($rQuota->errorMessage)->toContain('Kuota YouTube harian habis');

    // 3. 403 commentsDisabled -> gagal permanen
    $rDisabled = $replier->reply('Ugx1', 'Tes');
    expect($rDisabled->success)->toBeFalse()
        ->and($rDisabled->retryable)->toBeFalse();

    // 4. 404 -> komentar asal dihapus
    $r404 = $replier->reply('Ugx1', 'Tes');
    expect($r404->success)->toBeFalse()
        ->and($r404->retryable)->toBeFalse()
        ->and($r404->errorMessage)->toBe('Komentar asal sudah dihapus.');

    // 5. 500 -> retryable
    $r500 = $replier->reply('Ugx1', 'Tes');
    expect($r500->success)->toBeFalse()
        ->and($r500->retryable)->toBeTrue();

    // 6. Manual resend endpoint berhasil menjadwalkan ulang delivery yang gagal.
    Queue::fake();
    $ticket = makeYouTubeTicket();
    $resp = TicketResponse::create([
        'ticket_id' => $ticket->id,
        'user_id' => $admin->id,
        'type' => 'respon_awal',
        'message' => 'Balasan ulang',
        'sent_at' => now(),
    ]);
    $delivery = SocialReplyDelivery::create([
        'ticket_response_id' => $resp->id,
        'platform' => 'youtube',
        'status' => SocialReplyStatus::Failed,
        'target_external_id' => $ticket->external_id,
        'last_error_code' => 'quotaExceeded',
        'last_error_message' => 'Kuota YouTube harian habis, coba lagi besok',
    ]);

    actingAs($admin)
        ->post(route('dashboard.admin.incoming-reports.responses.resend-social', [$ticket->id, $resp->id]))
        ->assertRedirect();

    expect($delivery->fresh()->status)->toBe(SocialReplyStatus::Pending);
    Queue::assertPushed(SendSocialReplyJob::class, fn (SendSocialReplyJob $job) => $job->deliveryId === $delivery->id);
});

test('reply delivery policy dispatches youtube job for on-duty operator and blocks internal replies for off-duty pic', function () {
    Queue::fake();

    $onDuty = User::factory()->create(['role' => UserRole::Operator]);
    $offDutyPic = User::factory()->create(['role' => UserRole::Operator]);

    DutySchedule::create([
        'date' => now('Asia/Jakarta')->toDateString(),
        'user_id' => $onDuty->id,
        'status' => DutyStatus::Active,
    ]);

    $ticket = makeYouTubeTicket([
        'assigned_to' => $offDutyPic->id,
        'assignment_mode' => 'round_robin',
    ]);

    // PIC tidak bertugas -> internal_only, walau klien mencoba mengirim send_to_social=true.
    actingAs($offDutyPic)
        ->post(route('dashboard.operator.incoming-reports.responses.store', $ticket->id), [
            'response_type' => 'respon_awal',
            'response_message' => 'Catatan internal PIC.',
            'send_to_social' => true,
        ])
        ->assertRedirect();

    $internalResponse = TicketResponse::where('ticket_id', $ticket->id)->where('user_id', $offDutyPic->id)->firstOrFail();
    expect((bool) $internalResponse->is_internal)->toBeTrue()
        ->and(SocialReplyDelivery::where('ticket_response_id', $internalResponse->id)->exists())->toBeFalse();
    Queue::assertNotPushed(SendSocialReplyJob::class);

    $onDutyTicket = makeYouTubeTicket([
        'assigned_to' => $onDuty->id,
        'assignment_mode' => 'round_robin',
    ]);

    // Operator bertugas hari ini -> deliver_to_reporter + SendSocialReplyJob ter-dispatch.
    actingAs($onDuty)
        ->post(route('dashboard.operator.incoming-reports.responses.store', $onDutyTicket->id), [
            'response_type' => 'respon_awal',
            'response_message' => 'Balasan resmi untuk YouTube.',
            'send_to_social' => true,
        ])
        ->assertRedirect();

    $publicResponse = TicketResponse::where('ticket_id', $onDutyTicket->id)->where('user_id', $onDuty->id)->firstOrFail();
    expect((bool) $publicResponse->is_internal)->toBeFalse()
        ->and(SocialReplyDelivery::where('ticket_response_id', $publicResponse->id)->where('platform', 'youtube')->exists())->toBeTrue();
    Queue::assertPushed(SendSocialReplyJob::class);
});
