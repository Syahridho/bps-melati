<?php

use App\Enums\SocialReplyStatus;
use App\Enums\UserRole;
use App\Jobs\SendSocialReplyJob;
use App\Jobs\SendTicketResponseNotification;
use App\Models\Channel;
use App\Models\SocialReplyDelivery;
use App\Models\Ticket;
use App\Models\TicketResponse;
use App\Models\User;
use App\Services\Social\InstagramThreadService;
use App\Services\Social\Reply\SocialCommentReplierResolver;
use App\Support\TicketResponsePayload;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

use function Pest\Laravel\actingAs;

uses(RefreshDatabase::class);

function makeIgThreadTicket(string $commentId, ?string $parentId, string $username, string $content, int $minutesAgo = 10, string $media = 'ig-media-unified'): Ticket
{
    $channel = Channel::firstOrCreate(
        ['slug' => 'sosial-media-instagram'],
        ['name' => 'Instagram', 'sort_order' => 1, 'is_active' => true],
    );

    static $seq = 1;
    $n = $seq++;

    return Ticket::create([
        'ticket_number' => 'I-1400/122026/UT'.sprintf('%04d', $n),
        'period' => '2026-12',
        'sequence' => $n,
        'classification' => 'permintaan_informasi',
        'title' => 'Thread IG '.$n,
        'channel_id' => $channel->id,
        'reporter_name' => $username,
        'content' => $content,
        'status' => 'baru',
        'source_app' => 'social_instagram',
        'external_id' => $commentId,
        'external_parent_id' => $media,
        'media_id' => $media,
        'external_author_handle' => $username,
        'external_occurred_at' => now()->subMinutes($minutesAgo),
        'ig_comment_id' => $commentId,
        'ig_parent_id' => $parentId,
        'ig_root_comment_id' => $parentId ?? $commentId,
        'ig_username' => $username,
        'assignment_mode' => 'free',
    ]);
}

beforeEach(function () {
    Cache::flush();
    config([
        'services.meta.page_token' => 'meta-secret-token',
        'services.meta.graph_version' => 'v19.0',
        'services.meta.ig_username' => 'bps_riau',
    ]);
});

test('instagram thread bubbles are ordered chronologically and child comments carry quote preview to parent', function () {
    $root = makeIgThreadTicket('ig-root-1', null, 'syahridhoa_', 'Komentar utama pertama', 30);
    $reply = makeIgThreadTicket('ig-child-1', 'ig-root-1', 'roberto_hamidi98', 'Ikut bertanya di thread yang sama', 10);

    $thread = app(InstagramThreadService::class)->forTicket($root);

    expect($thread)->not->toBeNull()
        ->and(array_column($thread['bubbles'], 'comment_id'))->toBe(['ig-root-1', 'ig-child-1'])
        ->and($thread['bubbles'][0]['reply_to'])->toBeNull()
        ->and($thread['bubbles'][1]['reply_to'])->toMatchArray([
            'kind' => 'ticket',
            'id' => $root->id,
            'author_name' => '@syahridhoa_',
            'anchor_id' => 'timeline-ig-'.$root->id,
        ]);
});

test('replying to child IG comment sends to top-level parent comment with @username prefix and stores reply_to_ticket_id', function () {
    Queue::fake();
    Event::fake();

    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $root = makeIgThreadTicket('ig-root-2', null, 'syahridhoa_', 'Komentar utama', 20);
    $child = makeIgThreadTicket('ig-child-2', 'ig-root-2', 'roberto_hamidi98', 'Pertanyaan lanjutan', 10);

    actingAs($admin)
        ->post(route('dashboard.admin.incoming-reports.responses.store', $root->id), [
            'response_type' => 'respon_awal',
            'response_message' => 'Data lengkap tersedia di portal riau.bps.go.id.',
            'reply_to_comment_id' => $child->id,
            'send_to_social' => true,
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $response = TicketResponse::where('ticket_id', $root->id)->firstOrFail();
    expect($response->reply_to_ticket_id)->toBe($child->id);

    $payload = TicketResponsePayload::from($response->fresh(), $root);
    expect($payload['reply_to'])->toMatchArray([
        'kind' => 'ticket',
        'id' => $child->id,
        'author_name' => '@roberto_hamidi98',
        'anchor_id' => 'timeline-ig-'.$child->id,
    ]);

    $delivery = SocialReplyDelivery::where('ticket_response_id', $response->id)->firstOrFail();
    expect($delivery->target_external_id)->toBe('ig-root-2')
        ->and($delivery->reply_to_ticket_id)->toBe($child->id);

    Http::fake([
        'https://graph.facebook.com/v19.0/ig-root-2/replies' => Http::response(['id' => 'ig-reply-ok'], 200),
    ]);

    (new SendSocialReplyJob($delivery->id))->handle(app(SocialCommentReplierResolver::class));

    Http::assertSent(function ($request) {
        return $request->url() === 'https://graph.facebook.com/v19.0/ig-root-2/replies'
            && str_starts_with((string) $request['message'], '@roberto_hamidi98 ');
    });
});

test('explicit internal note with force_internal never dispatches Instagram or email jobs and saves reply_to_id', function () {
    Queue::fake();

    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $root = makeIgThreadTicket('ig-root-3', null, 'syahridhoa_', 'Komentar utama', 20);

    $first = TicketResponse::create([
        'ticket_id' => $root->id,
        'user_id' => $admin->id,
        'type' => 'respon_awal',
        'is_internal' => false,
        'message' => 'Balasan pertama ke pelapor.',
        'sent_at' => now(),
    ]);

    actingAs($admin)
        ->post(route('dashboard.admin.incoming-reports.responses.store', $root->id), [
            'response_type' => 'respon_substantif',
            'response_message' => 'Catatan koordinasi internal antar petugas.',
            'reply_to_id' => $first->id,
            'force_internal' => true,
            'send_to_social' => true,
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $internal = TicketResponse::where('ticket_id', $root->id)->where('is_internal', true)->firstOrFail();
    expect($internal->reply_to_id)->toBe($first->id)
        ->and(SocialReplyDelivery::where('ticket_response_id', $internal->id)->exists())->toBeFalse();

    Queue::assertNotPushed(SendSocialReplyJob::class);
    Queue::assertNotPushed(SendTicketResponseNotification::class);
});

test('resendSocial is idempotent and does not duplicate delivery or IG reply', function () {
    Event::fake();

    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $root = makeIgThreadTicket('ig-root-4', null, 'syahridhoa_', 'Komentar utama', 20);

    $response = TicketResponse::create([
        'ticket_id' => $root->id,
        'user_id' => $admin->id,
        'type' => 'respon_awal',
        'is_internal' => false,
        'message' => 'Silakan cek riau.bps.go.id.',
        'sent_at' => now(),
    ]);

    $delivery = SocialReplyDelivery::create([
        'ticket_response_id' => $response->id,
        'platform' => 'instagram',
        'status' => SocialReplyStatus::Failed,
        'target_external_id' => 'ig-root-4',
        'attempts' => 1,
        'last_error_code' => '500',
        'last_error_message' => 'Gangguan sementara.',
    ]);

    Queue::fake();
    actingAs($admin)
        ->post(route('dashboard.admin.incoming-reports.responses.resend-social', [$root->id, $response->id]))
        ->assertRedirect();

    expect(SocialReplyDelivery::where('ticket_response_id', $response->id)->count())->toBe(1)
        ->and($delivery->fresh()->status)->toBe(SocialReplyStatus::Pending);

    Http::fake([
        'https://graph.facebook.com/v19.0/ig-root-4/replies' => Http::response(['id' => 'ig-reply-unique'], 200),
    ]);

    (new SendSocialReplyJob($delivery->id))->handle(app(SocialCommentReplierResolver::class));
    // Panggil ulang job yang sama: idempoten, tidak mengirim kedua kali.
    (new SendSocialReplyJob($delivery->id))->handle(app(SocialCommentReplierResolver::class));

    Http::assertSentCount(1);
    expect($delivery->fresh()->status)->toBe(SocialReplyStatus::Sent)
        ->and($delivery->fresh()->platform_reply_id)->toBe('ig-reply-unique');
});

test('validation rejects repeated incoming-reports URLs and messages exceeding 2200 characters on IG', function () {
    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $root = makeIgThreadTicket('ig-root-5', null, 'syahridhoa_', 'Komentar utama', 20);

    $repeatedUrl = str_repeat('incoming-reports/I-1400/122026/XU1306', 3);

    actingAs($admin)
        ->post(route('dashboard.admin.incoming-reports.responses.store', $root->id), [
            'response_type' => 'respon_awal',
            'response_message' => $repeatedUrl,
            'send_to_social' => true,
        ])
        ->assertSessionHasErrors('response_message');

    actingAs($admin)
        ->post(route('dashboard.admin.incoming-reports.responses.store', $root->id), [
            'response_type' => 'respon_awal',
            'response_message' => str_repeat('a', 2201),
            'send_to_social' => true,
        ])
        ->assertSessionHasErrors('response_message');
});

test('instagram self-reply points quote preview to the same author root bubble and inertia page exposes left/right side flags', function () {
    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $root = makeIgThreadTicket('ig-root-self', null, 'syahridhoa_', 'Komentar awal saya', 30);
    $selfReply = makeIgThreadTicket('ig-child-self', 'ig-root-self', 'syahridhoa_', 'Tambahan dari saya sendiri', 20);

    $adminReply = TicketResponse::create([
        'ticket_id' => $root->id,
        'user_id' => $admin->id,
        'type' => 'respon_awal',
        'is_internal' => false,
        'message' => 'Terima kasih, sudah kami tindak lanjuti.',
        'sent_at' => now()->subMinutes(10),
    ]);

    $internalNote = TicketResponse::create([
        'ticket_id' => $root->id,
        'user_id' => $admin->id,
        'type' => 'respon_substantif',
        'is_internal' => true,
        'message' => 'Catatan internal admin.',
        'sent_at' => now()->subMinutes(5),
    ]);

    $thread = app(InstagramThreadService::class)->forTicket($root);
    expect($thread['bubbles'][1]['reply_to'])->toMatchArray([
        'kind' => 'ticket',
        'id' => $root->id,
        'author_name' => '@syahridhoa_',
        'anchor_id' => 'timeline-ig-'.$root->id,
    ]);

    actingAs($admin)
        ->get(route('dashboard.admin.incoming-reports.show', $root->ticket_number))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            // Komentar IG (sisi kanan / reporter) berada di instagramThread.bubbles
            ->has('instagramThread.bubbles', 2)
            // Balasan admin & catatan internal (sisi kiri / pihak aplikasi) memiliki is_reporter = false
            ->where('ticket.responses.0.id', $adminReply->id)
            ->where('ticket.responses.0.is_reporter', false)
            ->where('ticket.responses.0.is_internal', false)
            ->where('ticket.responses.1.id', $internalNote->id)
            ->where('ticket.responses.1.is_reporter', false)
            ->where('ticket.responses.1.is_internal', true)
        );
});
