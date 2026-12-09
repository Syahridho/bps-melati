<?php

use App\Enums\SocialReplyStatus;
use App\Enums\UserRole;
use App\Jobs\SendSocialReplyJob;
use App\Models\Channel;
use App\Models\SocialReplyDelivery;
use App\Models\Ticket;
use App\Models\TicketResponse;
use App\Models\User;
use App\Services\Social\Reply\SocialCommentReplierResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

use function Pest\Laravel\actingAs;

uses(RefreshDatabase::class);

function instagramThreadTicket(string $commentId, ?string $parentId, string $username, string $content, ?string $media = 'ig-media-thread'): Ticket
{
    $channel = Channel::firstOrCreate(
        ['slug' => 'sosial-media-instagram'],
        ['name' => 'Instagram', 'sort_order' => 1, 'is_active' => true],
    );

    return Ticket::create([
        'ticket_number' => 'I-1400/122026/TH'.str_pad((string) random_int(1, 9999), 4, '0', STR_PAD_LEFT),
        'period' => '2026-12',
        'sequence' => random_int(1, 9999),
        'classification' => 'permintaan_informasi',
        'title' => 'Thread Instagram',
        'channel_id' => $channel->id,
        'reporter_name' => $username,
        'content' => $content,
        'status' => 'baru',
        'source_app' => 'social_instagram',
        'external_id' => $commentId,
        'external_parent_id' => $media,
        'external_author_handle' => $username,
        'external_occurred_at' => now(),
        'ig_comment_id' => $commentId,
        'ig_parent_id' => $parentId,
        'ig_username' => $username,
        'assignment_mode' => 'free',
    ]);
}

function postInstagramReply(User $admin, Ticket $ticket, string $message, array $extra = [])
{
    return actingAs($admin)->post(route('dashboard.admin.incoming-reports.responses.store', $ticket->id), array_merge([
        'response_type' => 'respon_awal',
        'response_message' => $message,
        'send_to_social' => true,
    ], $extra));
}

beforeEach(function () {
    Cache::flush();
    config([
        'services.meta.page_token' => 'meta-secret-token',
        'services.meta.graph_version' => 'v19.0',
        'services.meta.ig_username' => 'bps_palas',
    ]);
});

test('balas bubble B terkirim ke komentar induk A dan men-tag B', function () {
    Queue::fake();

    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $a = instagramThreadTicket('ig-a', null, 'user_a', 'Pertanyaan awal A');
    $b = instagramThreadTicket('ig-b', 'ig-a', 'user_b', 'Balasan B ke A');
    instagramThreadTicket('ig-c', 'ig-a', 'user_c', 'Balasan C ke A');

    postInstagramReply($admin, $a, 'Terima kasih B, sudah kami catat.', [
        'reply_to_comment_id' => $b->id,
    ])->assertRedirect()->assertSessionHasNoErrors();

    $delivery = SocialReplyDelivery::firstOrFail();
    expect($delivery->target_external_id)->toBe('ig-a')
        ->and($delivery->reply_to_ticket_id)->toBe($b->id)
        ->and($delivery->tag_username)->toBe('user_b');

    Http::fake([
        'https://graph.facebook.com/v19.0/ig-a/replies' => Http::response(['id' => 'ig-reply-b'], 200),
    ]);

    (new SendSocialReplyJob($delivery->id))->handle(app(SocialCommentReplierResolver::class));

    Http::assertSent(fn ($request): bool => $request->url() === 'https://graph.facebook.com/v19.0/ig-a/replies'
        && str_starts_with((string) $request['message'], '@user_b ')
        && str_contains((string) $request['message'], 'Terima kasih B'));
});

test('balas bubble C tetap ke induk A dengan tag C', function () {
    Queue::fake();

    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $a = instagramThreadTicket('ig-a', null, 'user_a', 'Pertanyaan awal A');
    instagramThreadTicket('ig-b', 'ig-a', 'user_b', 'Balasan B');
    $c = instagramThreadTicket('ig-c', 'ig-a', 'user_c', 'Balasan C');

    postInstagramReply($admin, $a, 'Jawaban untuk C yang berbeda.', [
        'reply_to_comment_id' => $c->id,
        'extra_tags' => ['user_b'],
    ])->assertRedirect()->assertSessionHasNoErrors();

    $delivery = SocialReplyDelivery::firstOrFail();
    Http::fake([
        'https://graph.facebook.com/v19.0/ig-a/replies' => Http::response(['id' => 'ig-reply-c'], 200),
    ]);

    (new SendSocialReplyJob($delivery->id))->handle(app(SocialCommentReplierResolver::class));

    Http::assertSent(fn ($request): bool => str_starts_with((string) $request['message'], '@user_c @user_b ')
        && $request->url() === 'https://graph.facebook.com/v19.0/ig-a/replies');
});

test('balas komentar akun sendiri tidak men-tag dan klien tidak bisa memaksa target', function () {
    Queue::fake();

    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $a = instagramThreadTicket('ig-a', null, 'user_a', 'Pertanyaan A');
    $own = instagramThreadTicket('ig-own', 'ig-a', 'bps_palas', 'Komentar admin sendiri');

    postInstagramReply($admin, $a, 'Tindak lanjut untuk komentar kami sendiri.', [
        'reply_to_comment_id' => $own->id,
        'reply_username' => 'evil_user',
        'target_external_id' => 'ig-evil-target',
    ])->assertRedirect()->assertSessionHasNoErrors();

    $delivery = SocialReplyDelivery::firstOrFail();
    expect($delivery->target_external_id)->toBe('ig-a')
        ->and($delivery->tag_username)->toBeNull();

    Http::fake([
        'https://graph.facebook.com/v19.0/ig-a/replies' => Http::response(['id' => 'ig-reply-own'], 200),
    ]);

    (new SendSocialReplyJob($delivery->id))->handle(app(SocialCommentReplierResolver::class));

    Http::assertSent(fn ($request): bool => ! str_contains((string) $request['message'], '@bps_palas')
        && ! str_contains((string) $request['message'], 'evil')
        && $request->url() === 'https://graph.facebook.com/v19.0/ig-a/replies');
});

test('reply_to_comment_id boleh berupa ID komentar Instagram', function () {
    Queue::fake();

    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $a = instagramThreadTicket('ig-id-a', null, 'user_a', 'Pertanyaan A');
    instagramThreadTicket('ig-id-b', 'ig-id-a', 'user_b', 'Balasan B');

    postInstagramReply($admin, $a, 'Balasan memakai ID komentar dari API.', [
        'reply_to_comment_id' => 'ig-id-b',
    ])->assertRedirect()->assertSessionHasNoErrors();

    $delivery = SocialReplyDelivery::firstOrFail();
    expect($delivery->reply_to_ticket_id)->not->toBeNull()
        ->and($delivery->tag_username)->toBe('user_b')
        ->and($delivery->target_external_id)->toBe('ig-id-a');
});

test('tag tambahan harus username dari thread yang sama', function () {
    Queue::fake();

    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $a = instagramThreadTicket('ig-a', null, 'user_a', 'Pertanyaan A');
    $b = instagramThreadTicket('ig-b', 'ig-a', 'user_b', 'Balasan B');

    postInstagramReply($admin, $a, 'Balasan dengan tag dari luar thread.', [
        'reply_to_comment_id' => $b->id,
        'extra_tags' => ['orang_luar'],
    ])->assertSessionHasErrors('extra_tags');

    expect(TicketResponse::count())->toBe(0)
        ->and(SocialReplyDelivery::count())->toBe(0);
});

test('target yang sudah dihapus ditandai gagal tanpa retry', function () {
    Queue::fake();

    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $a = instagramThreadTicket('ig-deleted-a', null, 'user_a', 'Pertanyaan A');
    $b = instagramThreadTicket('ig-deleted-b', 'ig-deleted-a', 'user_b', 'Balasan B');

    postInstagramReply($admin, $a, 'Balasan ke bubble yang akan dihapus.', [
        'reply_to_comment_id' => $b->id,
    ])->assertRedirect();

    $delivery = SocialReplyDelivery::firstOrFail();

    Http::fake([
        'https://graph.facebook.com/v19.0/ig-deleted-a/replies' => Http::response([
            'error' => ['code' => 100, 'error_subcode' => 33, 'message' => 'Object does not exist'],
        ], 400),
    ]);

    (new SendSocialReplyJob($delivery->id))->handle(app(SocialCommentReplierResolver::class));

    $delivery->refresh();
    expect($delivery->status)->toBe(SocialReplyStatus::Failed)
        ->and($delivery->attempts)->toBe(1)
        ->and($delivery->error_code)->toBe('100')
        ->and($delivery->error_message)->toContain('tidak dapat dibalas');

    (new SendSocialReplyJob($delivery->id))->handle(app(SocialCommentReplierResolver::class));
    Http::assertSentCount(1);
});

test('tag tidak digandakan bila teks sudah diawali username', function () {
    Queue::fake();

    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $a = instagramThreadTicket('ig-a', null, 'user_a', 'Pertanyaan A');
    $b = instagramThreadTicket('ig-b', 'ig-a', 'user_b', 'Balasan B');

    postInstagramReply($admin, $a, '@user_b Terima kasih, sudah kami catat.', [
        'reply_to_comment_id' => $b->id,
    ])->assertRedirect()->assertSessionHasNoErrors();

    $delivery = SocialReplyDelivery::firstOrFail();
    Http::fake([
        'https://graph.facebook.com/v19.0/ig-a/replies' => Http::response(['id' => 'ig-reply-dup'], 200),
    ]);

    (new SendSocialReplyJob($delivery->id))->handle(app(SocialCommentReplierResolver::class));

    Http::assertSent(fn ($request): bool => substr_count((string) $request['message'], '@user_b') === 1);
});
