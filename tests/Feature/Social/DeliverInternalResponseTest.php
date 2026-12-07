<?php

use App\Enums\DutyStatus;
use App\Enums\SocialReplyStatus;
use App\Enums\UserRole;
use App\Jobs\SendSocialReplyJob;
use App\Jobs\SendTicketResponseNotification;
use App\Models\Channel;
use App\Models\DutySchedule;
use App\Models\SocialReplyDelivery;
use App\Models\Ticket;
use App\Models\TicketResponse;
use App\Models\User;
use App\Services\Social\Reply\SocialCommentReplierResolver;
use App\Support\TicketResponsePayload;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

use function Pest\Laravel\actingAs;

uses(RefreshDatabase::class);

function makeInternalTicketWithNote(string $platform = 'youtube', array $ticketOverrides = [], array $noteOverrides = []): array
{
    $channel = Channel::firstOrCreate(
        ['slug' => $platform === 'website' ? 'website' : "sosial-media-{$platform}"],
        ['name' => ucfirst($platform), 'sort_order' => 1, 'is_active' => true],
    );

    static $seq = 1;
    $n = $seq++;

    $pic = User::factory()->create(['role' => UserRole::Operator]);

    $ticket = Ticket::create(array_merge([
        'ticket_number' => 'I-1400/122026/DI'.sprintf('%04d', $n),
        'period' => '2026-12',
        'sequence' => $n,
        'classification' => 'permintaan_informasi',
        'title' => 'Laporan '.$n,
        'channel_id' => $channel->id,
        'reporter_name' => 'Pelapor '.$n,
        'reporter_email' => $platform === 'website' ? 'pelapor@example.com' : null,
        'content' => 'Pertanyaan pelapor '.$n,
        'status' => 'respon_awal',
        'source_app' => $platform === 'website' ? 'web' : "social_{$platform}",
        'external_id' => $platform === 'website' ? null : 'ext-comment-'.$n,
        'external_parent_id' => $platform === 'website' ? null : 'ext-parent-'.$n,
        'assigned_to' => $pic->id,
        'assignment_mode' => 'round_robin',
    ], $ticketOverrides));

    $note = TicketResponse::create(array_merge([
        'ticket_id' => $ticket->id,
        'user_id' => $pic->id,
        'type' => 'respon_awal',
        'is_internal' => true,
        'message' => 'Draft jawaban internal dari PIC untuk pelapor.',
        'sent_at' => now(),
    ], $noteOverrides));

    return [$ticket, $note, $pic];
}

test('admin can deliver internal note as new non-internal response and dispatch social job while keeping original intact', function () {
    Queue::fake();

    $admin = User::factory()->create(['role' => UserRole::Admin]);
    [$ticket, $note] = makeInternalTicketWithNote('youtube');

    actingAs($admin)
        ->post(route('dashboard.admin.incoming-reports.responses.deliver-internal', [$ticket->id, $note->id]), [
            'body' => 'Jawaban resmi yang sudah disunting admin untuk pelapor.',
        ])
        ->assertRedirect();

    $note->refresh();
    $delivered = TicketResponse::where('source_response_id', $note->id)->first();

    expect((bool) $note->is_internal)->toBeTrue()
        ->and($note->message)->toBe('Draft jawaban internal dari PIC untuk pelapor.')
        ->and($delivered)->not->toBeNull()
        ->and((bool) $delivered->is_internal)->toBeFalse()
        ->and((int) $delivered->user_id)->toBe($admin->id)
        ->and($delivered->message)->toBe('Jawaban resmi yang sudah disunting admin untuk pelapor.')
        ->and($delivered->type)->toBe('respon_substantif');

    $delivery = SocialReplyDelivery::where('ticket_response_id', $delivered->id)->first();
    expect($delivery)->not->toBeNull()
        ->and($delivery->platform)->toBe('youtube');

    Queue::assertPushed(SendSocialReplyJob::class, fn (SendSocialReplyJob $job) => $job->deliveryId === $delivery->id);

    $payload = TicketResponsePayload::from($note->fresh(), $ticket);
    expect($payload['delivered_at'])->not->toBeNull()
        ->and($payload['delivered_by'])->toBe($admin->name);
});

test('on-duty operator can deliver internal note while off-duty pic and other operators receive 403', function () {
    Queue::fake();

    $onDuty = User::factory()->create(['role' => UserRole::Operator]);
    $otherOp = User::factory()->create(['role' => UserRole::Operator]);

    DutySchedule::create([
        'date' => now('Asia/Jakarta')->toDateString(),
        'user_id' => $onDuty->id,
        'status' => DutyStatus::Active,
    ]);

    [$ticket, $note, $offDutyPic] = makeInternalTicketWithNote('instagram');

    // PIC tidak bertugas -> 403
    actingAs($offDutyPic)
        ->post(route('dashboard.operator.incoming-reports.responses.deliver-internal', [$ticket->id, $note->id]), [
            'body' => 'Mencoba kirim dari PIC tidak bertugas.',
        ])
        ->assertForbidden();

    // Operator lain bukan PIC dan tidak bertugas -> 403
    actingAs($otherOp)
        ->post(route('dashboard.operator.incoming-reports.responses.deliver-internal', [$ticket->id, $note->id]), [
            'body' => 'Mencoba kirim dari operator lain.',
        ])
        ->assertForbidden();

    // Operator bertugas hari ini -> boleh (pada tiket unassigned/PIC-nya)
    $ticket->update(['assigned_to' => $onDuty->id]);

    actingAs($onDuty)
        ->post(route('dashboard.operator.incoming-reports.responses.deliver-internal', [$ticket->id, $note->id]), [
            'body' => 'Dikirim oleh operator bertugas hari ini.',
        ])
        ->assertRedirect();

    expect(TicketResponse::where('source_response_id', $note->id)->count())->toBe(1);
    Queue::assertPushed(SendSocialReplyJob::class);
});

test('operator bertugas hari ini dapat mengirim catatan internal milik PIC lain ke pelapor', function () {
    Queue::fake();

    $onDuty = User::factory()->create(['role' => UserRole::Operator]);

    DutySchedule::create([
        'date' => now('Asia/Jakarta')->toDateString(),
        'user_id' => $onDuty->id,
        'status' => DutyStatus::Active,
    ]);

    // PIC catatan tetap operator lain dan tidak diubah: hak operator bertugas
    // tidak bergantung pada PIC maupun mode penugasan.
    [$ticket, $note, $offDutyPic] = makeInternalTicketWithNote('youtube');
    $ticket->update(['assignment_mode' => 'claim']);

    expect((int) $ticket->assigned_to)->toBe($offDutyPic->id);

    actingAs($onDuty)
        ->post(route('dashboard.operator.incoming-reports.responses.deliver-internal', [$ticket->id, $note->id]), [
            'body' => 'Catatan PIC lain dikirim oleh operator bertugas hari ini.',
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $delivered = TicketResponse::where('source_response_id', $note->id)->firstOrFail();
    expect((bool) $delivered->is_internal)->toBeFalse()
        ->and((int) $delivered->user_id)->toBe($onDuty->id);

    Queue::assertPushed(SendSocialReplyJob::class);
});

test('delivering the same internal note twice is rejected and creates only one response', function () {
    Queue::fake();

    $admin = User::factory()->create(['role' => UserRole::Admin]);
    [$ticket, $note] = makeInternalTicketWithNote('youtube');

    actingAs($admin)
        ->post(route('dashboard.admin.incoming-reports.responses.deliver-internal', [$ticket->id, $note->id]), [
            'body' => 'Pengiriman pertama yang sah.',
        ])
        ->assertRedirect();

    actingAs($admin)
        ->post(route('dashboard.admin.incoming-reports.responses.deliver-internal', [$ticket->id, $note->id]), [
            'body' => 'Pengiriman kedua yang harus ditolak.',
        ])
        ->assertSessionHasErrors('body');

    expect(TicketResponse::where('source_response_id', $note->id)->count())->toBe(1);
});

test('internal note from another ticket or non-internal response is rejected', function () {
    $admin = User::factory()->create(['role' => UserRole::Admin]);
    [$ticketA] = makeInternalTicketWithNote('youtube');
    [$ticketB, $noteB] = makeInternalTicketWithNote('youtube');

    actingAs($admin)
        ->post(route('dashboard.admin.incoming-reports.responses.deliver-internal', [$ticketA->id, $noteB->id]), [
            'body' => 'Catatan milik tiket lain.',
        ])
        ->assertNotFound();

    $publicNote = TicketResponse::create([
        'ticket_id' => $ticketA->id,
        'user_id' => $admin->id,
        'type' => 'respon_substantif',
        'is_internal' => false,
        'message' => 'Bukan catatan internal.',
        'sent_at' => now(),
    ]);

    actingAs($admin)
        ->post(route('dashboard.admin.incoming-reports.responses.deliver-internal', [$ticketA->id, $publicNote->id]), [
            'body' => 'Mencoba kirim tanggapan non-internal.',
        ])
        ->assertStatus(422);
});

test('validation rejects empty, double-pasted repeated text, system alert text, and internal incoming-reports urls', function () {
    $admin = User::factory()->create(['role' => UserRole::Admin]);
    [$ticket, $note] = makeInternalTicketWithNote('youtube');

    // 1. Kosong
    actingAs($admin)
        ->post(route('dashboard.admin.incoming-reports.responses.deliver-internal', [$ticket->id, $note->id]), [
            'body' => '   ',
        ])
        ->assertSessionHasErrors('body');

    // 2. Teks berulang 2x persis (kasus GN1271)
    actingAs($admin)
        ->post(route('dashboard.admin.incoming-reports.responses.deliver-internal', [$ticket->id, $note->id]), [
            'body' => 'hallahhh gitu dioang pun, biar susah gimana bg?hallahhh gitu dioang pun, biar susah gimana bg?',
        ])
        ->assertSessionHasErrors('body');

    // 3. Teks alert sistem
    actingAs($admin)
        ->post(route('dashboard.admin.incoming-reports.responses.deliver-internal', [$ticket->id, $note->id]), [
            'body' => 'Anda bukan operator bertugas hari ini. Jawaban Anda hanya tersimpan sebagai catatan internal dan tidak dikirim ke pelapor.',
        ])
        ->assertSessionHasErrors('body');

    // 4. URL internal incoming-reports/...
    actingAs($admin)
        ->post(route('dashboard.admin.incoming-reports.responses.deliver-internal', [$ticket->id, $note->id]), [
            'body' => 'Silakan cek /dashboard/admin/incoming-reports/I-1400/122026/GN1271 sekarang.',
        ])
        ->assertSessionHasErrors('body');

    // Juga ditolak pada endpoint balas biasa (store)
    actingAs($admin)
        ->post(route('dashboard.admin.incoming-reports.responses.store', $ticket->id), [
            'response_type' => 'respon_substantif',
            'response_message' => 'hallahhh gitu dioang pun, biar susah gimana bg?hallahhh gitu dioang pun, biar susah gimana bg?',
        ])
        ->assertSessionHasErrors('response_message');

    expect(TicketResponse::where('source_response_id', $note->id)->exists())->toBeFalse();
});

test('when youtube is disconnected, delivered response is saved with failed social delivery and can be resent', function () {
    Event::fake();

    $admin = User::factory()->create(['role' => UserRole::Admin]);
    [$ticket, $note] = makeInternalTicketWithNote('youtube');

    actingAs($admin)
        ->post(route('dashboard.admin.incoming-reports.responses.deliver-internal', [$ticket->id, $note->id]), [
            'body' => 'Jawaban resmi saat YouTube belum terhubung.',
        ])
        ->assertRedirect();

    $delivered = TicketResponse::where('source_response_id', $note->id)->firstOrFail();
    $delivery = SocialReplyDelivery::where('ticket_response_id', $delivered->id)->firstOrFail();

    // Jalankan job saat YouTube belum terhubung.
    (new SendSocialReplyJob($delivery->id))->handle(app(SocialCommentReplierResolver::class));

    $delivery->refresh();
    expect($delivery->status)->toBe(SocialReplyStatus::Failed)
        ->and($delivery->last_error_message)->toContain('YouTube belum terhubung');

    // Kirim ulang manual bisa dijalankan.
    Queue::fake();
    actingAs($admin)
        ->post(route('dashboard.admin.incoming-reports.responses.resend-social', [$ticket->id, $delivered->id]))
        ->assertRedirect();

    expect($delivery->fresh()->status)->toBe(SocialReplyStatus::Pending);
    Queue::assertPushed(SendSocialReplyJob::class);
});

test('website ticket delivers internal note via email notification job and client cannot spoof is_internal', function () {
    Queue::fake();
    Mail::fake();

    $admin = User::factory()->create(['role' => UserRole::Admin]);
    [$ticket, $note, $offDutyPic] = makeInternalTicketWithNote('website');

    // PIC tidak bertugas mencoba memalsukan is_internal = false pada store -> tetap is_internal = true
    actingAs($offDutyPic)
        ->post(route('dashboard.operator.incoming-reports.responses.store', $ticket->id), [
            'response_type' => 'respon_substantif',
            'response_message' => 'Mencoba memalsukan flag internal dari klien.',
            'is_internal' => false,
        ])
        ->assertRedirect();

    $spoofAttempt = TicketResponse::where('ticket_id', $ticket->id)->where('user_id', $offDutyPic->id)->latest('id')->firstOrFail();
    expect((bool) $spoofAttempt->is_internal)->toBeTrue();
    Queue::assertNotPushed(SendTicketResponseNotification::class);

    // Admin mengirim catatan internal pada tiket website -> email job ter-dispatch
    actingAs($admin)
        ->post(route('dashboard.admin.incoming-reports.responses.deliver-internal', [$ticket->id, $note->id]), [
            'body' => 'Jawaban resmi melalui email untuk pelapor website.',
        ])
        ->assertRedirect();

    Queue::assertPushed(SendTicketResponseNotification::class);
});
