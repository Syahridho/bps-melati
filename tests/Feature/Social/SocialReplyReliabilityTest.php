<?php

use App\Enums\SocialConnectionStatus;
use App\Enums\SocialReplyStatus;
use App\Enums\UserRole;
use App\Jobs\SendSocialReplyJob;
use App\Models\Channel;
use App\Models\SocialConnection;
use App\Models\SocialReplyDelivery;
use App\Models\Ticket;
use App\Models\TicketResponse;
use App\Models\User;
use App\Services\Social\DeliveryStatus;
use App\Services\Social\QueueHealthService;
use App\Services\Social\Reply\SocialCommentReplierResolver;
use App\Support\TicketResponsePayload;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

use function Pest\Laravel\actingAs;

uses(RefreshDatabase::class);

function reliabilityTicket(string $platform = 'youtube', array $overrides = []): Ticket
{
    $channel = Channel::firstOrCreate(
        ['slug' => "sosial-media-{$platform}"],
        ['name' => ucfirst($platform), 'sort_order' => 1, 'is_active' => true],
    );

    static $seq = 1;
    $n = $seq++;

    return Ticket::create(array_merge([
        'ticket_number' => 'I-1400/122026/RL'.sprintf('%04d', $n),
        'period' => '2026-12',
        'sequence' => $n,
        'classification' => 'permintaan_informasi',
        'title' => 'Laporan reliabilitas '.$n,
        'channel_id' => $channel->id,
        'reporter_name' => 'Pelapor '.$n,
        'content' => 'Pertanyaan pelapor '.$n,
        'status' => 'respon_awal',
        'source_app' => "social_{$platform}",
        'external_id' => 'rel-comment-'.$n,
        'external_parent_id' => 'rel-parent-'.$n,
        'assigned_to' => null,
        'assignment_mode' => 'free',
    ], $overrides));
}

function reliabilityDelivery(Ticket $ticket, ?User $actor = null, array $overrides = []): array
{
    $actor ??= User::factory()->create(['role' => UserRole::Admin]);

    $response = TicketResponse::create([
        'ticket_id' => $ticket->id,
        'user_id' => $actor->id,
        'type' => 'respon_awal',
        'message' => 'Jawaban resmi BPS Riau.',
        'sent_at' => now(),
    ]);

    $delivery = SocialReplyDelivery::create(array_merge([
        'ticket_response_id' => $response->id,
        'platform' => 'youtube',
        'status' => SocialReplyStatus::Pending,
        'target_external_id' => (string) $ticket->external_id,
        'attempts' => 0,
    ], $overrides));

    return [$response, $delivery];
}

test('job records sending timestamps and keeps the accepted reply idempotent', function () {
    $admin = User::factory()->create(['role' => UserRole::Admin]);

    SocialConnection::create([
        'provider' => 'youtube',
        'external_channel_id' => 'UC_RELIABILITY',
        'channel_title' => 'BPS Provinsi Riau',
        'access_token' => 'rel-access-token',
        'refresh_token' => 'rel-refresh-token',
        'expires_at' => now()->addHour(),
        'status' => SocialConnectionStatus::Connected,
        'connected_by' => $admin->id,
        'connected_at' => now(),
    ]);

    $ticket = reliabilityTicket();
    [$response, $delivery] = reliabilityDelivery($ticket, $admin);

    Http::fake([
        'https://www.googleapis.com/youtube/v3/comments*' => Http::response(['id' => 'rel-reply-1'], 200),
    ]);

    (new SendSocialReplyJob($delivery->id))->handle(app(SocialCommentReplierResolver::class));

    $delivery->refresh();

    expect($delivery->status)->toBe(SocialReplyStatus::Sent)
        ->and($delivery->attempts)->toBe(1)
        ->and($delivery->queued_at)->not->toBeNull()
        ->and($delivery->last_attempt_at)->not->toBeNull()
        ->and($delivery->platform_reply_id)->toBe('rel-reply-1');

    // Menjalankan ulang tidak boleh membuat komentar kedua.
    (new SendSocialReplyJob($delivery->id))->handle(app(SocialCommentReplierResolver::class));
    Http::assertSentCount(1);
});

test('failed hook stores a safe reason and never leaks the exception text', function () {
    $ticket = reliabilityTicket();
    [, $delivery] = reliabilityDelivery($ticket);

    (new SendSocialReplyJob($delivery->id))->failed(new RuntimeException('Guzzle token ya29.super-secret failed'));

    $delivery->refresh();

    expect($delivery->status)->toBe(SocialReplyStatus::Failed)
        ->and($delivery->last_error_code)->toBe('worker_timeout')
        ->and($delivery->last_error_message)->toContain('kirim ulang')
        ->and($delivery->last_error_message)->not->toContain('ya29');
});

test('a pending delivery past the threshold is displayed as stuck without rewriting history', function () {
    $ticket = reliabilityTicket();
    [$response, $delivery] = reliabilityDelivery($ticket, null, [
        'queued_at' => now()->subMinutes(10),
    ]);
    $delivery->forceFill(['created_at' => now()->subMinutes(10)])->save();

    expect($delivery->fresh()->status)->toBe(SocialReplyStatus::Pending)
        ->and(DeliveryStatus::value($delivery->fresh()))->toBe('stuck');

    $payload = TicketResponsePayload::from($response->fresh(), $ticket);
    expect($payload['social_delivery']['status'])->toBe('stuck');
});

test('stuck command notifies admins once per delivery and records the timestamp', function () {
    $admin = User::factory()->create(['role' => UserRole::Admin, 'is_active' => true]);
    $ticket = reliabilityTicket();
    [, $delivery] = reliabilityDelivery($ticket, $admin, [
        'queued_at' => now()->subMinutes(10),
    ]);
    $delivery->forceFill(['created_at' => now()->subMinutes(10)])->save();

    Artisan::call('social:mark-stuck-replies');
    Artisan::call('social:mark-stuck-replies');

    expect(DB::table('notifications')->where('type', 'social_reply_stuck')->count())->toBe(1)
        ->and($delivery->fresh()->stuck_notified_at)->not->toBeNull();
});

test('queue health endpoint is admin-only and uses the worker heartbeat', function () {
    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $operator = User::factory()->create(['role' => UserRole::Operator]);

    actingAs($operator)->get(route('dashboard.admin.queue-health'))->assertForbidden();

    actingAs($admin)->get(route('dashboard.admin.queue-health'))
        ->assertOk()
        ->assertJsonPath('data.worker_active', false);

    app(QueueHealthService::class)->touchHeartbeat();

    actingAs($admin)->get(route('dashboard.admin.queue-health'))
        ->assertOk()
        ->assertJsonPath('data.worker_active', true)
        ->assertJsonStructure(['data' => ['pending_jobs', 'oldest_pending_at', 'failed_jobs', 'stuck', 'failed', 'affected']]);
});

test('resend rejects a fresh pending delivery, accepts stuck, and never resends a sent reply', function () {
    Queue::fake();

    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $ticket = reliabilityTicket();

    [$response, $delivery] = reliabilityDelivery($ticket, $admin, [
        'queued_at' => now()->subMinutes(10),
    ]);
    $delivery->forceFill(['created_at' => now()->subMinutes(10)])->save();

    actingAs($admin)
        ->post(route('dashboard.admin.incoming-reports.responses.resend-social', [$ticket->id, $response->id]))
        ->assertRedirect();

    expect($delivery->fresh()->status)->toBe(SocialReplyStatus::Pending)
        ->and($delivery->fresh()->queued_at->isFuture())->toBeFalse();
    Queue::assertPushed(SendSocialReplyJob::class, 1);

    // Masih pending dan baru -> tidak boleh dikirim ulang.
    Queue::fake();
    actingAs($admin)
        ->post(route('dashboard.admin.incoming-reports.responses.resend-social', [$ticket->id, $response->id]))
        ->assertSessionHasErrors('social_delivery');
    Queue::assertNotPushed(SendSocialReplyJob::class);

    // Sudah punya ID balasan eksternal -> tidak boleh dikirim ulang.
    $delivery->update([
        'status' => SocialReplyStatus::Failed,
        'platform_reply_id' => 'existing-platform-reply',
    ]);

    actingAs($admin)
        ->post(route('dashboard.admin.incoming-reports.responses.resend-social', [$ticket->id, $response->id]))
        ->assertSessionHasErrors('social_delivery');
    Queue::assertNotPushed(SendSocialReplyJob::class);
});

test('deliver internal returns informative conflict payload for JSON double submit', function () {
    Queue::fake();

    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $ticket = reliabilityTicket();
    $note = TicketResponse::create([
        'ticket_id' => $ticket->id,
        'user_id' => $admin->id,
        'type' => 'respon_awal',
        'is_internal' => true,
        'message' => 'Draft internal yang akan dikirim ke pelapor.',
        'sent_at' => now(),
    ]);

    $url = route('dashboard.admin.incoming-reports.responses.deliver-internal', [$ticket->id, $note->id]);

    $first = $this->actingAs($admin)
        ->withHeaders(['Accept' => 'application/json'])
        ->post($url, ['body' => 'Jawaban resmi pertama untuk pelapor.'])
        ->assertCreated();

    $firstId = $first->json('data.response_id');
    expect($firstId)->not->toBeNull();

    $second = $this->actingAs($admin)
        ->withHeaders(['Accept' => 'application/json'])
        ->post($url, ['body' => 'Percobaan kedua.'])
        ->assertStatus(409)
        ->assertJsonPath('data.code', 'already_delivered')
        ->assertJsonPath('data.response_id', $firstId);

    expect($second->json('message'))->toContain('sudah pernah dikirim')
        ->and(TicketResponse::where('source_response_id', $note->id)->count())->toBe(1);
});

test('deliver internal exposes source_flagged for system-looking notes and skips it for normal notes', function () {
    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $ticket = reliabilityTicket();

    $broken = TicketResponse::create([
        'ticket_id' => $ticket->id,
        'user_id' => $admin->id,
        'type' => 'respon_awal',
        'is_internal' => true,
        'message' => 'Tambah Catatan Internal Catatan hanya terlihat oleh petugas di Riwayat Tanggapan. Petugas hari ini: Operator',
        'sent_at' => now(),
    ]);

    $normal = TicketResponse::create([
        'ticket_id' => $ticket->id,
        'user_id' => $admin->id,
        'type' => 'respon_substantif',
        'is_internal' => true,
        'message' => 'Data kemiskinan Riau dapat diunduh di portal resmi BPS.',
        'sent_at' => now(),
    ]);

    expect(TicketResponsePayload::from($broken, $ticket)['source_flagged'])->toBeTrue()
        ->and(TicketResponsePayload::from($normal, $ticket)['source_flagged'])->toBeFalse();
});
