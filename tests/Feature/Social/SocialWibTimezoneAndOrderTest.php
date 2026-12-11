<?php

use App\Models\Channel;
use App\Models\InstagramThread;
use App\Models\Ticket;
use App\Models\TicketResponse;
use App\Models\User;
use App\Services\Social\InstagramCommentFetcher;
use App\Services\Social\InstagramThreadService;
use App\Services\Social\NormalizedSocialComment;
use App\Services\Social\SocialCommentImporter;
use App\Support\WibDate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

it('parses Instagram UTC ISO-8601 timestamps to Asia/Jakarta (WIB) and formats with WIB suffix', function () {
    config()->set('app.timezone', 'Asia/Jakarta');

    $parsed = WibDate::parse('2026-12-10T01:06:00+0000');

    expect($parsed->timezoneName)->toBe('Asia/Jakarta')
        ->and($parsed->format('Y-m-d H:i:s'))->toBe('2026-12-10 08:06:00')
        ->and(WibDate::format('2026-12-10T01:06:00+0000'))->toEndWith(' WIB')
        ->and(WibDate::format('2026-12-10T01:06:00+0000'))->toContain('08.06');

    config()->set('services.meta.ig_user_id', '17841400008460056');
    config()->set('services.meta.page_token', 'test-token');
    config()->set('services.meta.graph_version', 'v19.0');

    Http::fake([
        'https://graph.facebook.com/v19.0/17841400008460056/media*' => Http::response([
            'data' => [
                ['id' => 'media_1', 'permalink' => 'https://instagram.com/p/1', 'timestamp' => '2026-12-10T01:00:00+0000'],
            ],
        ], 200),
        'https://graph.facebook.com/v19.0/media_1/comments*' => Http::response([
            'data' => [
                [
                    'id' => 'ig_c_1',
                    'text' => 'Bagaimana cara mendapatkan data kemiskinan?',
                    'username' => 'syahridhoa_',
                    'timestamp' => '2026-12-10T01:06:00+0000',
                ],
            ],
        ], 200),
    ]);

    $comments = app(InstagramCommentFetcher::class)->fetchNewComments(null);

    expect($comments)->toHaveCount(1)
        ->and($comments[0]->occurredAt->timezoneName)->toBe('Asia/Jakarta')
        ->and($comments[0]->occurredAt->format('H:i'))->toBe('08:06');
});

it('stores imported Instagram timestamps in WIB and preserves chronological order across reporter and admin messages', function () {
    config()->set('app.timezone', 'Asia/Jakarta');
    $admin = User::factory()->admin()->create(['name' => 'Administrator']);
    $channel = Channel::query()->firstOrCreate(
        ['slug' => 'sosial-media-instagram'],
        ['name' => 'Instagram', 'is_active' => true]
    );

    $comment = new NormalizedSocialComment(
        platform: 'instagram',
        externalId: 'ig_root_99',
        externalParentId: 'media_99',
        externalPermalink: 'https://instagram.com/p/99',
        externalAuthorHandle: 'syahridhoa_',
        authorName: 'syahridhoa_',
        content: 'Halo min, cara cek data gimana?',
        occurredAt: Carbon::parse('2026-12-10T01:06:00+0000'),
    );

    app(SocialCommentImporter::class)->import('instagram', $channel, [$comment]);

    $ticket = Ticket::where('external_id', 'ig_root_99')->firstOrFail();
    expect($ticket->external_occurred_at?->format('Y-m-d H:i:s'))->toBe('2026-12-10 08:06:00');

    // Admin membalas pukul 08:36 WIB, lalu pelapor lain membalas pukul 08:44 WIB.
    $adminReply = TicketResponse::create([
        'ticket_id' => $ticket->id,
        'user_id' => $admin->id,
        'type' => 'respon_awal',
        'message' => '@syahridhoa_ silakan cek web resmi kami.',
        'is_internal' => false,
        'sent_at' => Carbon::parse('2026-12-10 08:36:00', 'Asia/Jakarta'),
    ]);

    $reporterFollowUp = TicketResponse::create([
        'ticket_id' => $ticket->id,
        'user_id' => null,
        'type' => 'balasan_pelapor',
        'message' => '@bps_palas update nya ada apa aja min?',
        'ig_username' => 'roberto_hamidi98',
        'ig_comment_id' => 'ig_reply_88',
        'is_internal' => false,
        'sent_at' => WibDate::parse('2026-12-10T01:44:00+0000'),
    ]);

    $threadData = app(InstagramThreadService::class)->forTicket($ticket);
    $responses = app(InstagramThreadService::class)->threadResponses($ticket);

    $timeline = collect();
    foreach ($threadData['bubbles'] ?? [] as $bubble) {
        $timeline->push([
            'sender' => 'reporter',
            'at' => Carbon::parse($bubble['created_at'])->getTimestamp(),
            'hm' => Carbon::parse($bubble['created_at'])->timezone('Asia/Jakarta')->format('H:i'),
        ]);
    }
    foreach ($responses as $resp) {
        $at = $resp->sent_at ?? $resp->created_at;
        $timeline->push([
            'sender' => $resp->user_id !== null ? 'admin' : 'reporter',
            'at' => $at->getTimestamp(),
            'hm' => $at->copy()->timezone('Asia/Jakarta')->format('H:i'),
        ]);
    }

    $sorted = $timeline->sortBy('at')->values()->all();

    expect(array_column($sorted, 'hm'))->toBe(['08:06', '08:36', '08:44'])
        ->and(array_column($sorted, 'sender'))->toBe(['reporter', 'admin', 'reporter']);
});

it('fixes legacy raw UTC social timestamps idempotently via social:fix-utc-timestamps', function () {
    $channel = Channel::query()->firstOrCreate(
        ['slug' => 'sosial-media-instagram'],
        ['name' => 'Instagram', 'is_active' => true]
    );
    $thread = InstagramThread::create([
        'media_id' => 'media_legacy',
        'top_level_comment_id' => 'ig_legacy_1',
    ]);

    $ticket = Ticket::create([
        'ticket_number' => 'I-1400/122026/LG01',
        'period' => '2026-12',
        'sequence' => 9101,
        'classification' => 'permintaan_informasi',
        'title' => 'Legacy UTC test',
        'channel_id' => $channel->id,
        'reporter_name' => 'syahridhoa_',
        'content' => 'Tes legacy UTC',
        'access_code' => Str::upper(Str::random(10)),
        'status' => 'baru',
        'source_app' => 'social_instagram',
        'instagram_thread_id' => $thread->id,
        'external_id' => 'ig_legacy_1',
        'external_occurred_at' => '2026-12-10 01:06:13',
    ]);
    DB::table('tickets')->where('id', $ticket->id)->update([
        'created_at' => '2026-12-10 08:36:00',
        'external_occurred_at' => '2026-12-10 01:06:13',
    ]);

    // Dry-run tidak boleh mengubah data.
    $this->artisan('social:fix-utc-timestamps')->assertExitCode(0);
    expect(DB::table('tickets')->where('id', $ticket->id)->value('external_occurred_at'))->toBe('2026-12-10 01:06:13');

    // Execute menggeser +7 jam.
    $this->artisan('social:fix-utc-timestamps --execute')->assertExitCode(0);
    expect(DB::table('tickets')->where('id', $ticket->id)->value('external_occurred_at'))->toBe('2026-12-10 08:06:13');

    // Execute ulang bersifat idempoten (tidak menggeser lagi).
    $this->artisan('social:fix-utc-timestamps --execute')->assertExitCode(0);
    expect(DB::table('tickets')->where('id', $ticket->id)->value('external_occurred_at'))->toBe('2026-12-10 08:06:13');
});
