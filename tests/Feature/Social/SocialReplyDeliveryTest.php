<?php

use App\Enums\SocialReplyStatus;
use App\Enums\UserRole;
use App\Events\TicketResponseSocialStatusUpdated;
use App\Jobs\SendSocialReplyJob;
use App\Models\AuditLog;
use App\Models\Channel;
use App\Models\SocialReplyDelivery;
use App\Models\Ticket;
use App\Models\TicketResponse;
use App\Models\User;
use App\Services\Social\NormalizedSocialComment;
use App\Services\Social\Reply\SocialCommentReplierResolver;
use App\Services\Social\SocialCommentImporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

use function Pest\Laravel\actingAs;

uses(RefreshDatabase::class);

function makeSocialTicket(string $platform = 'instagram', array $overrides = []): Ticket
{
    $channel = Channel::firstOrCreate(
        ['slug' => "sosial-media-{$platform}"],
        ['name' => ucfirst($platform), 'sort_order' => 1, 'is_active' => true],
    );

    static $seq = 1;

    return Ticket::create(array_merge([
        'ticket_number' => 'I-1400/122026/SR'.sprintf('%04d', $seq++),
        'period' => '2026-12',
        'sequence' => $seq,
        'classification' => 'permintaan_informasi',
        'title' => 'Tanya data dari '.$platform,
        'channel_id' => $channel->id,
        'reporter_name' => 'wargariau',
        'content' => 'Metadata itu apa min?',
        'status' => 'baru',
        'source_app' => "social_{$platform}",
        'external_id' => 'ig-comment-'.$seq,
        'external_parent_id' => 'ig-media-1',
        'assignment_mode' => 'free',
    ], $overrides));
}

test('replying to instagram ticket creates pending delivery and dispatches SendSocialReplyJob', function () {
    Queue::fake();

    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $ticket = makeSocialTicket('instagram');

    actingAs($admin)
        ->post(route('dashboard.admin.incoming-reports.responses.store', $ticket->id), [
            'response_type' => 'respon_awal',
            'response_message' => 'Terima kasih, pertanyaan Anda sedang kami proses.',
            'send_to_social' => true,
        ])
        ->assertRedirect();

    $response = TicketResponse::where('ticket_id', $ticket->id)->firstOrFail();
    $delivery = SocialReplyDelivery::where('ticket_response_id', $response->id)->first();

    expect($delivery)->not->toBeNull()
        ->and($delivery->platform)->toBe('instagram')
        ->and($delivery->status)->toBe(SocialReplyStatus::Pending)
        ->and($delivery->target_external_id)->toBe($ticket->external_id);

    Queue::assertPushed(SendSocialReplyJob::class, fn (SendSocialReplyJob $job): bool => $job->deliveryId === $delivery->id);
});

test('replying with send_to_social false or on website ticket does not create delivery', function () {
    Queue::fake();

    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $igTicket = makeSocialTicket('instagram');

    actingAs($admin)
        ->post(route('dashboard.admin.incoming-reports.responses.store', $igTicket->id), [
            'response_type' => 'respon_awal',
            'response_message' => 'Catatan internal balasan tanpa kirim ke Instagram.',
            'send_to_social' => false,
        ])
        ->assertRedirect();

    expect(SocialReplyDelivery::count())->toBe(0);
    Queue::assertNotPushed(SendSocialReplyJob::class);

    $webChannel = Channel::firstOrCreate(['slug' => 'website'], ['name' => 'Website', 'sort_order' => 1, 'is_active' => true]);
    $webTicket = Ticket::create([
        'ticket_number' => 'L-1400/122026/WB0001',
        'period' => '2026-12',
        'sequence' => 99,
        'classification' => 'pengaduan',
        'title' => 'Pengaduan Web',
        'channel_id' => $webChannel->id,
        'content' => 'Isi pengaduan website.',
        'status' => 'baru',
        'source_app' => 'web',
        'assignment_mode' => 'free',
    ]);

    actingAs($admin)
        ->post(route('dashboard.admin.incoming-reports.responses.store', $webTicket->id), [
            'response_type' => 'respon_awal',
            'response_message' => 'Terima kasih atas pengaduannya melalui website.',
        ])
        ->assertRedirect();

    expect(SocialReplyDelivery::count())->toBe(0);
    Queue::assertNotPushed(SendSocialReplyJob::class);
});

test('SendSocialReplyJob marks delivery sent, stores platform_reply_id, broadcasts, and logs audit', function () {
    Event::fake([TicketResponseSocialStatusUpdated::class]);
    config([
        'services.meta.page_token' => 'secret-token',
        'services.meta.graph_version' => 'v19.0',
    ]);

    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $ticket = makeSocialTicket('instagram', ['external_id' => 'ig-target-100']);
    $response = TicketResponse::create([
        'ticket_id' => $ticket->id,
        'user_id' => $admin->id,
        'type' => 'respon_awal',
        'message' => 'Balasan resmi BPS Riau.',
        'sent_at' => now(),
    ]);
    $delivery = SocialReplyDelivery::create([
        'ticket_response_id' => $response->id,
        'platform' => 'instagram',
        'status' => SocialReplyStatus::Pending,
        'target_external_id' => 'ig-target-100',
    ]);

    Http::fake([
        'https://graph.facebook.com/v19.0/ig-target-100/replies' => Http::response(['id' => 'ig-reply-777'], 200),
    ]);

    (new SendSocialReplyJob($delivery->id))->handle(app(SocialCommentReplierResolver::class));

    $delivery->refresh();
    expect($delivery->status)->toBe(SocialReplyStatus::Sent)
        ->and($delivery->platform_reply_id)->toBe('ig-reply-777')
        ->and($delivery->attempts)->toBe(1)
        ->and($delivery->sent_at)->not->toBeNull();

    Event::assertDispatched(TicketResponseSocialStatusUpdated::class);
    expect(AuditLog::where('event_type', 'social_reply.sent')->count())->toBe(1);

    // Idempotent: running again does NOT call HTTP again
    Http::fake();
    (new SendSocialReplyJob($delivery->id))->handle(app(SocialCommentReplierResolver::class));
    Http::assertNothingSent();
});

test('SendSocialReplyJob marks permanent failure as failed without losing response', function () {
    Event::fake([TicketResponseSocialStatusUpdated::class]);
    config([
        'services.meta.page_token' => 'secret-token',
        'services.meta.graph_version' => 'v19.0',
    ]);

    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $ticket = makeSocialTicket('instagram', ['external_id' => 'ig-missing-100']);
    $response = TicketResponse::create([
        'ticket_id' => $ticket->id,
        'user_id' => $admin->id,
        'type' => 'respon_awal',
        'message' => 'Balasan resmi BPS Riau.',
        'sent_at' => now(),
    ]);
    $delivery = SocialReplyDelivery::create([
        'ticket_response_id' => $response->id,
        'platform' => 'instagram',
        'status' => SocialReplyStatus::Pending,
        'target_external_id' => 'ig-missing-100',
    ]);

    Http::fake([
        'https://graph.facebook.com/v19.0/ig-missing-100/replies' => Http::response([
            'error' => ['code' => 100, 'error_subcode' => 33, 'message' => 'Object does not exist'],
        ], 400),
    ]);

    (new SendSocialReplyJob($delivery->id))->handle(app(SocialCommentReplierResolver::class));

    $delivery->refresh();
    expect($delivery->status)->toBe(SocialReplyStatus::Failed)
        ->and($delivery->last_error_code)->toBe('100')
        ->and($delivery->last_error_message)->toContain('tidak dapat dibalas')
        ->and(TicketResponse::find($response->id))->not->toBeNull();

    Event::assertDispatched(TicketResponseSocialStatusUpdated::class);
    expect(AuditLog::where('event_type', 'social_reply.failed')->count())->toBe(1);
});

test('resend-social enforces authorization, rejects already sent, and dispatches job for failed', function () {
    Queue::fake();

    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $operatorTim = User::factory()->create(['role' => UserRole::OperatorTim]);
    $ticket = makeSocialTicket('instagram');
    $response = TicketResponse::create([
        'ticket_id' => $ticket->id,
        'user_id' => $admin->id,
        'type' => 'respon_awal',
        'message' => 'Balasan resmi.',
        'sent_at' => now(),
    ]);
    $delivery = SocialReplyDelivery::create([
        'ticket_response_id' => $response->id,
        'platform' => 'instagram',
        'status' => SocialReplyStatus::Failed,
        'target_external_id' => $ticket->external_id,
        'last_error_message' => 'Gagal sementara',
    ]);

    // Non-admin/operator_tim ditolak
    actingAs($operatorTim)
        ->post(route('dashboard.operator.incoming-reports.responses.resend-social', ['ticket' => $ticket->id, 'response' => $response->id]))
        ->assertForbidden();

    // Admin resend berhasil
    actingAs($admin)
        ->post(route('dashboard.admin.incoming-reports.responses.resend-social', ['ticket' => $ticket->id, 'response' => $response->id]))
        ->assertRedirect();

    expect($delivery->fresh()->status)->toBe(SocialReplyStatus::Pending);
    Queue::assertPushed(SendSocialReplyJob::class, 1);

    // Sudah sent tidak boleh dikirim ulang
    Queue::fake();
    $delivery->update(['status' => SocialReplyStatus::Sent, 'platform_reply_id' => 'ig-sent-1']);

    actingAs($admin)
        ->post(route('dashboard.admin.incoming-reports.responses.resend-social', ['ticket' => $ticket->id, 'response' => $response->id]))
        ->assertSessionHasErrors('social_delivery');

    Queue::assertNotPushed(SendSocialReplyJob::class);
});

test('social import skips own replies and case-insensitive instagram own account to prevent loop', function () {
    Cache::flush();
    config(['services.meta.ig_username' => 'bpsriau_official']);

    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $ticket = makeSocialTicket('instagram');
    $channel = $ticket->channel;

    $response = TicketResponse::create([
        'ticket_id' => $ticket->id,
        'user_id' => $admin->id,
        'type' => 'respon_awal',
        'message' => 'Balasan kami.',
        'sent_at' => now(),
    ]);

    SocialReplyDelivery::create([
        'ticket_response_id' => $response->id,
        'platform' => 'instagram',
        'status' => SocialReplyStatus::Sent,
        'target_external_id' => $ticket->external_id,
        'platform_reply_id' => 'ig-own-reply-555',
        'sent_at' => now(),
    ]);

    $stats = app(SocialCommentImporter::class)->importWithStats('instagram', $channel, [
        // 1. Komentar dengan ID sama seperti platform_reply_id (walau handle berbeda) -> own_reply
        new NormalizedSocialComment(
            platform: 'instagram',
            externalId: 'ig-own-reply-555',
            externalParentId: 'ig-media-1',
            externalPermalink: 'https://instagram.com/p/1',
            externalAuthorHandle: 'other_handle',
            authorName: 'Other',
            content: 'Metadata sensus itu apa min?',
            occurredAt: now()->subMinute(),
        ),
        // 2. Komentar dari akun Instagram instansi dengan huruf besar & prefix @ -> own_account
        new NormalizedSocialComment(
            platform: 'instagram',
            externalId: 'ig-own-acct-556',
            externalParentId: 'ig-media-1',
            externalPermalink: 'https://instagram.com/p/1',
            externalAuthorHandle: '@BPSRIAU_Official',
            authorName: 'BPS Riau',
            content: 'Metadata sensus adalah penjelasan teknis data.',
            occurredAt: now()->subMinute(),
        ),
    ]);

    expect($stats['created'])->toBe(0)
        ->and($stats['skipped'])->toBe(2)
        ->and($stats['skipped_reasons'])->toBe([
            'own_reply' => 1,
            'own_account' => 1,
        ]);
});

test('facebook ticket reply targets the full Graph comment id and stores platform_reply_id', function () {
    Event::fake([TicketResponseSocialStatusUpdated::class]);
    config([
        'services.meta.page_id' => '1508992122294273',
        'services.meta.page_token' => 'secret-token',
        'services.meta.graph_version' => 'v19.0',
    ]);
    Cache::forget('meta:page_token:1508992122294273');

    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $commentId = '122095171419568782_1611601573605865';
    $ticket = makeSocialTicket('facebook', ['external_id' => $commentId]);
    $response = TicketResponse::create([
        'ticket_id' => $ticket->id,
        'user_id' => $admin->id,
        'type' => 'respon_awal',
        'message' => 'Terima kasih, pertanyaan Anda kami jawab.',
        'sent_at' => now(),
    ]);
    $delivery = SocialReplyDelivery::create([
        'ticket_response_id' => $response->id,
        'platform' => 'facebook',
        'status' => SocialReplyStatus::Pending,
        'target_external_id' => $commentId,
    ]);

    Http::fake([
        'https://graph.facebook.com/v19.0/1508992122294273?*' => Http::response([
            'id' => '1508992122294273',
            'access_token' => 'secret-page-token',
        ], 200),
        'https://graph.facebook.com/v19.0/'.$commentId.'/comments' => Http::response([
            'id' => '122095171419568782_9988776655443322',
        ], 200),
    ]);

    (new SendSocialReplyJob($delivery->id))->handle(app(SocialCommentReplierResolver::class));

    $delivery->refresh();
    expect($delivery->status)->toBe(SocialReplyStatus::Sent)
        ->and($delivery->platform_reply_id)->toBe('122095171419568782_9988776655443322');

    Http::assertSent(fn ($request): bool => $request->url() === 'https://graph.facebook.com/v19.0/'.$commentId.'/comments'
        && $request['message'] === 'Terima kasih, pertanyaan Anda kami jawab.');

    // Menjalankan job lagi tidak boleh mengirim balasan kedua.
    Http::fake();
    (new SendSocialReplyJob($delivery->id))->handle(app(SocialCommentReplierResolver::class));
    Http::assertNothingSent();
});

test('double submit with the same idempotency key creates one response and one delivery', function () {
    Queue::fake();

    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $ticket = makeSocialTicket('facebook');
    $key = (string) Str::uuid();
    $payload = [
        'response_type' => 'respon_awal',
        'response_message' => 'Terima kasih, pertanyaan Anda sudah kami catat.',
        'idempotency_key' => $key,
        'send_to_social' => true,
    ];

    actingAs($admin)
        ->post(route('dashboard.admin.incoming-reports.responses.store', $ticket->id), $payload)
        ->assertRedirect();

    actingAs($admin)
        ->post(route('dashboard.admin.incoming-reports.responses.store', $ticket->id), $payload)
        ->assertRedirect();

    expect(TicketResponse::where('ticket_id', $ticket->id)->count())->toBe(1)
        ->and(SocialReplyDelivery::count())->toBe(1);

    Queue::assertPushed(SendSocialReplyJob::class, 1);
});
