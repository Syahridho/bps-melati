<?php

use App\Events\InboxUpdated;
use App\Events\TicketUpdated;
use App\Models\Channel;
use App\Models\InstagramThread;
use App\Models\Ticket;
use App\Models\TicketAttachment;
use App\Models\TicketResponse;
use App\Models\User;
use App\Services\Social\NormalizedSocialComment;
use App\Services\Social\SocialCommentImporter;
use App\Support\TicketResponsePayload;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

function igChannel(): Channel
{
    return Channel::query()->firstOrCreate(
        ['slug' => 'sosial-media-instagram'],
        ['name' => 'Instagram', 'is_active' => true]
    );
}

it('creates 1 ticket for top-level comment and attaches same-author and other-party replies as balasan_pelapor without creating new tickets', function () {
    config()->set('services.meta.ig_username', 'bps_palas');
    $channel = igChannel();
    $importer = app(SocialCommentImporter::class);

    // 1. Komentar tingkat atas -> 1 tiket.
    $top = new NormalizedSocialComment(
        platform: 'instagram',
        externalId: 'ig_top_1',
        externalParentId: 'media_1',
        externalPermalink: null,
        externalAuthorHandle: 'syahridhoa_',
        authorName: 'syahridhoa_',
        content: 'cara dapatkan info di palas gimana bg?',
        occurredAt: now()->subHours(3),
        parentCommentId: null,
    );

    // 2. Balasan dari akun yang sama -> tetap 1 tiket (+1 pesan).
    $replySame = new NormalizedSocialComment(
        platform: 'instagram',
        externalId: 'ig_rep_same',
        externalParentId: 'media_1',
        externalPermalink: null,
        externalAuthorHandle: 'syahridhoa_',
        authorName: 'syahridhoa_',
        content: '@bps_palas tolong infonya min',
        occurredAt: now()->subHours(2),
        parentCommentId: 'ig_top_1',
    );

    // 3. Balasan dari akun lain -> tetap 1 tiket (+1 pesan bertanda Pihak lain).
    $replyOther = new NormalizedSocialComment(
        platform: 'instagram',
        externalId: 'ig_rep_other',
        externalParentId: 'media_1',
        externalPermalink: null,
        externalAuthorHandle: 'roberto_hamidi98',
        authorName: 'roberto_hamidi98',
        content: '@bps_palas saya juga butuh formulirnya',
        occurredAt: now()->subHour(),
        parentCommentId: 'ig_top_1',
    );

    $importer->import('instagram', $channel, [$top, $replySame, $replyOther]);

    expect(Ticket::query()->where('source_app', 'social_instagram')->count())->toBe(1);
    $root = Ticket::query()->where('ig_comment_id', 'ig_top_1')->firstOrFail();

    $responses = TicketResponse::query()->where('ticket_id', $root->id)->orderBy('sent_at')->get();
    expect($responses)->toHaveCount(2);
    expect($responses[0]->type)->toBe('balasan_pelapor');
    expect($responses[0]->ig_username)->toBe('syahridhoa_');
    expect($responses[1]->type)->toBe('balasan_pelapor');
    expect($responses[1]->ig_username)->toBe('roberto_hamidi98');

    $payloadSame = TicketResponsePayload::from($responses[0], $root);
    $payloadOther = TicketResponsePayload::from($responses[1], $root);
    expect($payloadSame['is_other_party'])->toBeFalse();
    expect($payloadOther['is_other_party'])->toBeTrue();

    // 4. Impor ulang komentar yang sama tidak membuat pesan atau tiket ganda.
    $importer->import('instagram', $channel, [$top, $replySame, $replyOther]);
    expect(Ticket::query()->where('source_app', 'social_instagram')->count())->toBe(1);
    expect(TicketResponse::query()->where('ticket_id', $root->id)->count())->toBe(2);
});

it('creates 2 separate tickets for two distinct top-level mentions and ignores own-account comments', function () {
    config()->set('services.meta.ig_username', 'bps_palas');
    $channel = igChannel();
    $importer = app(SocialCommentImporter::class);

    $mention1 = new NormalizedSocialComment(
        platform: 'instagram',
        externalId: 'ig_top_a',
        externalParentId: 'media_1',
        externalPermalink: null,
        externalAuthorHandle: 'user_a',
        authorName: 'user_a',
        content: '@bps_palas cara dapatkan info data kemiskinan bagaimana?',
        occurredAt: now()->subHours(2),
        parentCommentId: null,
    );

    $mention2 = new NormalizedSocialComment(
        platform: 'instagram',
        externalId: 'ig_top_b',
        externalParentId: 'media_1',
        externalPermalink: null,
        externalAuthorHandle: 'user_b',
        authorName: 'user_b',
        content: '@bps_palas bagaimana cara melihat data pengangguran terbuka?',
        occurredAt: now()->subHour(),
        parentCommentId: null,
    );

    $ownComment = new NormalizedSocialComment(
        platform: 'instagram',
        externalId: 'ig_own_1',
        externalParentId: 'media_1',
        externalPermalink: null,
        externalAuthorHandle: 'bps_palas',
        authorName: 'bps_palas',
        content: 'Terima kasih sudah menghubungi BPS Palas.',
        occurredAt: now()->subMinutes(30),
        parentCommentId: 'ig_top_a',
    );

    $importer->import('instagram', $channel, [$mention1, $mention2, $ownComment]);

    expect(Ticket::query()->where('source_app', 'social_instagram')->count())->toBe(2);
    expect(TicketResponse::query()->where('ig_comment_id', 'ig_own_1')->exists())->toBeFalse();
});

it('attaches reply arriving before root comment to 1 atomic root ticket (case a)', function () {
    config()->set('services.meta.page_token', 'test-token');
    config()->set('services.meta.ig_username', 'bps_palas');
    config()->set('services.meta.graph_version', 'v19.0');

    $channel = igChannel();

    Http::fake([
        'https://graph.facebook.com/v19.0/ig_root_early?*' => Http::response([
            'id' => 'ig_root_early',
            'text' => 'cara dapatkan info di palas gimana bg?',
            'username' => 'syahridhoa_',
            'timestamp' => now()->subHours(2)->toIso8601String(),
        ], 200),
    ]);

    $replyFirst = new NormalizedSocialComment(
        platform: 'instagram',
        externalId: 'ig_child_early',
        externalParentId: 'media_1',
        externalPermalink: null,
        externalAuthorHandle: 'roberto_hamidi98',
        authorName: 'roberto_hamidi98',
        content: 'saya juga mau tanya',
        occurredAt: now()->subHour(),
        parentCommentId: 'ig_root_early',
    );

    app(SocialCommentImporter::class)->import('instagram', $channel, [$replyFirst]);

    expect(Ticket::query()->where('source_app', 'social_instagram')->count())->toBe(1);
    $root = Ticket::query()->where('ig_comment_id', 'ig_root_early')->firstOrFail();
    expect(TicketResponse::query()->where('ticket_id', $root->id)->where('ig_comment_id', 'ig_child_early')->exists())->toBeTrue();
});

it('reopens completed root ticket and dispatches realtime events once per reply (case c)', function () {
    Event::fake([TicketUpdated::class, InboxUpdated::class]);
    config()->set('services.meta.ig_username', 'bps_palas');
    $channel = igChannel();

    $root = Ticket::create([
        'ticket_number' => 'I-1400/122026/XU9999',
        'period' => '2026-12',
        'sequence' => 9999,
        'classification' => 'permintaan_informasi',
        'title' => 'Tanya data',
        'channel_id' => $channel->id,
        'reporter_name' => 'syahridhoa_',
        'content' => 'cara dapatkan info di palas gimana bg?',
        'access_code' => 'CODE9999',
        'status' => 'selesai',
        'completed_at' => now()->subDay(),
        'closed_reason' => 'reporter',
        'is_read' => true,
        'source_app' => 'social_instagram',
        'external_id' => 'ig_done_root',
        'external_parent_id' => 'media_done',
        'media_id' => 'media_done',
        'ig_comment_id' => 'ig_done_root',
        'ig_root_comment_id' => 'ig_done_root',
        'ig_username' => 'syahridhoa_',
    ]);

    $reply = new NormalizedSocialComment(
        platform: 'instagram',
        externalId: 'ig_done_reply',
        externalParentId: 'media_done',
        externalPermalink: null,
        externalAuthorHandle: 'syahridhoa_',
        authorName: 'syahridhoa_',
        content: 'Masih butuh data tambahan min',
        occurredAt: now(),
        parentCommentId: 'ig_done_root',
    );

    app(SocialCommentImporter::class)->import('instagram', $channel, [$reply]);

    $root->refresh();
    expect($root->is_read)->toBeFalse();
    expect($root->completed_at)->toBeNull();
    expect($root->closed_reason)->toBeNull();
    expect($root->status)->toBe('respon_awal');

    Event::assertDispatchedTimes(TicketUpdated::class, 1);
    Event::assertDispatchedTimes(InboxUpdated::class, 1);
});

it('redirects merged old ticket numbers to root ticket without 404', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $channel = igChannel();

    $root = Ticket::create([
        'ticket_number' => 'I-1400/122026/XU1306',
        'period' => '2026-12',
        'sequence' => 1306,
        'classification' => 'permintaan_informasi',
        'title' => 'Root',
        'channel_id' => $channel->id,
        'content' => 'Root comment',
        'access_code' => 'ROOT1306',
        'status' => 'baru',
        'source_app' => 'social_instagram',
        'external_id' => 'ig_r_1306',
        'ig_comment_id' => 'ig_r_1306',
        'ig_root_comment_id' => 'ig_r_1306',
    ]);

    $merged = Ticket::create([
        'ticket_number' => 'I-1400/122026/BS1308',
        'period' => '2026-12',
        'sequence' => 1308,
        'classification' => 'permintaan_informasi',
        'title' => 'Merged',
        'channel_id' => $channel->id,
        'content' => 'Child comment',
        'access_code' => 'MERGED1308',
        'status' => 'baru',
        'source_app' => 'social_instagram',
        'external_id' => 'ig_c_1308',
        'ig_comment_id' => 'ig_c_1308',
        'ig_root_comment_id' => 'ig_r_1306',
        'merged_into_id' => $root->id,
    ]);
    $merged->delete();

    $this->actingAs($admin)
        ->get(route('dashboard.admin.incoming-reports.show', ['ticketNumber' => 'I-1400/122026/BS1308']))
        ->assertRedirect(route('dashboard.admin.incoming-reports.show', ['ticketNumber' => 'I-1400/122026/XU1306']));
});

it('runs tickets:merge-instagram-threads dry-run without changing data and executes merge idempotently', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $pic = User::factory()->create(['role' => 'operator', 'is_active' => true]);
    $channel = igChannel();

    $thread = InstagramThread::create([
        'media_id' => 'media_17',
        'top_level_comment_id' => '18118706663037719',
        'own_username' => 'bps_palas',
    ]);

    $root = Ticket::create([
        'ticket_number' => 'I-1400/122026/XU1306',
        'period' => '2026-12',
        'sequence' => 1306,
        'classification' => 'permintaan_informasi',
        'title' => 'Root',
        'channel_id' => $channel->id,
        'content' => 'cara dapatkan info di palas gimana bg?',
        'access_code' => 'R1306',
        'status' => 'respon_substantif',
        'assigned_to' => $pic->id,
        'source_app' => 'social_instagram',
        'external_id' => '18118706663037719',
        'ig_comment_id' => '18118706663037719',
        'ig_root_comment_id' => '18118706663037719',
        'instagram_thread_id' => $thread->id,
        'ig_username' => 'syahridhoa_',
    ]);

    $dup = Ticket::create([
        'ticket_number' => 'I-1400/122026/BS1308',
        'period' => '2026-12',
        'sequence' => 1308,
        'classification' => 'permintaan_informasi',
        'title' => 'Dup',
        'channel_id' => $channel->id,
        'content' => '@bps_palas terus gimana caranya mendapatkan formulis nya?',
        'access_code' => 'D1308',
        'status' => 'baru',
        'is_flagged' => true,
        'flagged_by' => $admin->id,
        'flagged_at' => now(),
        'flag_note' => 'Penting',
        'source_app' => 'social_instagram',
        'external_id' => '17916660204592215',
        'ig_comment_id' => '17916660204592215',
        'ig_parent_id' => '18118706663037719',
        'ig_root_comment_id' => '18118706663037719',
        'instagram_thread_id' => $thread->id,
        'ig_username' => 'roberto_hamidi98',
    ]);

    TicketAttachment::create([
        'ticket_id' => $dup->id,
        'path' => 'ticket_attachments/sample.png',
        'original_name' => 'sample.png',
        'mime_type' => 'image/png',
        'size' => 1024,
    ]);

    // 1. Dry-run tidak mengubah data.
    $this->artisan('tickets:merge-instagram-threads', ['--thread' => (string) $thread->id])
        ->assertExitCode(0);

    expect($dup->fresh()->trashed())->toBeFalse();
    expect($dup->fresh()->merged_into_id)->toBeNull();

    // 2. Execute menggabungkan pesan, lampiran, flag, PIC akar dipertahankan, dan idempoten saat dijalankan 2x.
    $this->artisan('tickets:merge-instagram-threads', ['--thread' => (string) $thread->id, '--execute' => true])
        ->assertExitCode(0);
    $this->artisan('tickets:merge-instagram-threads', ['--thread' => (string) $thread->id, '--execute' => true])
        ->assertExitCode(0);

    expect($dup->fresh()->trashed())->toBeTrue();
    expect($dup->fresh()->merged_into_id)->toBe($root->id);
    expect($root->fresh()->assigned_to)->toBe($pic->id);
    expect($root->fresh()->is_flagged)->toBeTrue();
    expect(TicketAttachment::query()->where('ticket_id', $root->id)->count())->toBe(1);
    expect(TicketResponse::query()->where('ticket_id', $root->id)->where('ig_comment_id', '17916660204592215')->count())->toBe(1);
});
