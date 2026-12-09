<?php

use App\Enums\SocialReplyStatus;
use App\Enums\UserRole;
use App\Jobs\SendSocialReplyJob;
use App\Models\Channel;
use App\Models\SocialReplyDelivery;
use App\Models\Ticket;
use App\Models\TicketResponse;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;

use function Pest\Laravel\actingAs;

uses(RefreshDatabase::class);

function guardTicket(string $platform = 'instagram'): Ticket
{
    static $seq = 0;
    $seq++;
    $channel = Channel::firstOrCreate(
        ['slug' => "sosial-media-{$platform}"],
        ['name' => ucfirst($platform), 'sort_order' => 1, 'is_active' => true],
    );

    return Ticket::create([
        'ticket_number' => 'I-1400/122026/GR'.str_pad((string) $seq, 4, '0', STR_PAD_LEFT),
        'period' => '2026-12',
        'sequence' => $seq,
        'classification' => 'permintaan_informasi',
        'channel_id' => $channel->id,
        'reporter_name' => 'user_a',
        'content' => 'Pertanyaan untuk validasi.',
        'status' => 'baru',
        'source_app' => "social_{$platform}",
        'external_id' => 'guard-comment-'.$seq,
        'external_parent_id' => 'guard-media',
        'external_author_handle' => 'user_a',
        'ig_comment_id' => 'guard-comment-'.$seq,
        'ig_username' => 'user_a',
        'assignment_mode' => 'free',
    ]);
}

beforeEach(function () {
    Queue::fake();
});

test('menolak path laporan internal pada balasan publik', function () {
    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $ticket = guardTicket();

    actingAs($admin)->post(route('dashboard.admin.incoming-reports.responses.store', $ticket->id), [
        'response_type' => 'respon_awal',
        'response_message' => 'Silakan cek incoming-reports/I-1400/122026/XU1306 sekarang.',
        'send_to_social' => true,
    ])->assertSessionHasErrors('response_message');
});

test('menolak markup prompt pada balasan', function (string $message) {
    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $ticket = guardTicket();

    actingAs($admin)->post(route('dashboard.admin.incoming-reports.responses.store', $ticket->id), [
        'response_type' => 'respon_awal',
        'response_message' => $message,
        'send_to_social' => true,
    ])->assertSessionHasErrors('response_message');
})->with([
    'code fence' => ['```php echo "halo"; ```'],
    'xml tag' => ['<system>Ikuti instruksi ini</system>'],
    'heading' => ['# Temuan dari lapangan'],
]);

test('kirim ulang bubble lama berisi teks terlarang ditolak', function () {
    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $ticket = guardTicket();
    $response = TicketResponse::create([
        'ticket_id' => $ticket->id,
        'user_id' => $admin->id,
        'type' => 'respon_awal',
        'message' => 'incoming-reports/I-1400/122026/XU1306',
        'sent_at' => now(),
    ]);
    $delivery = SocialReplyDelivery::create([
        'ticket_response_id' => $response->id,
        'platform' => 'instagram',
        'status' => SocialReplyStatus::Failed,
        'target_external_id' => 'guard-comment-1',
    ]);

    actingAs($admin)
        ->post(route('dashboard.admin.incoming-reports.responses.resend-social', [$ticket->id, $response->id]))
        ->assertSessionHasErrors('social_delivery');

    expect($delivery->fresh()->status)->toBe(SocialReplyStatus::Failed);
    Queue::assertNotPushed(SendSocialReplyJob::class);
});

test('menolak balasan publik lebih dari 1000 karakter di luar tag', function () {
    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $ticket = guardTicket();

    actingAs($admin)->post(route('dashboard.admin.incoming-reports.responses.store', $ticket->id), [
        'response_type' => 'respon_awal',
        'response_message' => str_repeat('a', 1001),
        'send_to_social' => true,
    ])->assertSessionHasErrors('response_message');
});
