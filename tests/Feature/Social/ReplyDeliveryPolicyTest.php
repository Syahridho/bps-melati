<?php

use App\Enums\DutyStatus;
use App\Enums\SocialReplyStatus;
use App\Enums\UserRole;
use App\Events\TicketUpdated;
use App\Jobs\SendSocialReplyJob;
use App\Jobs\SendTicketResponseNotification;
use App\Models\Channel;
use App\Models\DutySchedule;
use App\Models\SocialReplyDelivery;
use App\Models\Ticket;
use App\Models\TicketResponse;
use App\Models\User;
use App\Support\DutyCache;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;

function createSocialTicketForReplyTest(?User $pic = null, string $assignmentMode = 'round_robin'): Ticket
{
    $parent = Channel::firstOrCreate(
        ['slug' => 'sosial-media'],
        ['name' => 'Sosial Media', 'is_active' => true]
    );

    $channel = Channel::firstOrCreate(
        ['slug' => 'sosial-media-instagram'],
        ['name' => 'Instagram', 'parent_id' => $parent->id, 'is_active' => true]
    );

    return Ticket::create([
        'ticket_number' => 'I-1400/122026/'.fake()->unique()->numerify('####'),
        'period' => '2026-12',
        'sequence' => fake()->unique()->numberBetween(100, 9999),
        'classification' => 'permintaan_informasi',
        'title' => 'Tanya data inflasi',
        'channel_id' => $channel->id,
        'external_platform' => 'instagram',
        'external_id' => 'ig-'.fake()->unique()->numerify('######'),
        'reporter_name' => 'Warga Riau',
        'reporter_email' => 'warga@example.com',
        'content' => 'Mohon info data inflasi terbaru.',
        'access_code' => str_repeat('a', 32),
        'status' => 'baru',
        'source_app' => 'social_instagram',
        'assignment_mode' => $assignmentMode,
        'assigned_to' => $pic?->id,
        'assigned_at' => $pic ? now() : null,
    ]);
}

function createTodayDuty(User $operator, DutyStatus $status = DutyStatus::Active, ?Carbon $date = null): DutySchedule
{
    $targetDate = ($date ?? DutyCache::today())->toDateString();

    $schedule = DutySchedule::factory()
        ->forOperator($operator)
        ->onDate($targetDate)
        ->state(['status' => $status->value])
        ->create();

    DutyCache::forgetToday($targetDate);

    return $schedule;
}

test('admin selalu mengirim balasan ke pelapor melalui kanal dan email', function () {
    Queue::fake();

    $admin = User::factory()->create(['role' => UserRole::Admin, 'is_active' => true]);
    $pic = User::factory()->create(['role' => UserRole::Operator, 'is_active' => true]);
    $ticket = createSocialTicketForReplyTest($pic);

    actingAs($admin)
        ->post(route('dashboard.admin.incoming-reports.responses.store', ['ticket' => $ticket->id]), [
            'response_type' => 'respon_awal',
            'response_message' => 'Terima kasih, sedang kami tindak lanjuti.',
            'send_to_social' => true,
            'idempotency_key' => Str::uuid()->toString(),
        ])
        ->assertRedirect();

    $response = TicketResponse::where('ticket_id', $ticket->id)->firstOrFail();
    expect($response->is_internal)->toBeFalse();

    Queue::assertPushed(SendTicketResponseNotification::class);
    Queue::assertPushed(SendSocialReplyJob::class);
});

test('operator bertugas hari ini mengirim balasan ke pelapor', function () {
    Queue::fake();

    $onDuty = User::factory()->create(['role' => UserRole::Operator, 'is_active' => true]);
    createTodayDuty($onDuty, DutyStatus::Active);
    $ticket = createSocialTicketForReplyTest($onDuty);

    actingAs($onDuty)
        ->post(route('dashboard.operator.incoming-reports.responses.store', ['ticket' => $ticket->id]), [
            'response_type' => 'respon_awal',
            'response_message' => 'Halo, berikut data yang Anda minta.',
            'send_to_social' => true,
            'idempotency_key' => Str::uuid()->toString(),
        ])
        ->assertRedirect();

    $response = TicketResponse::where('ticket_id', $ticket->id)->firstOrFail();
    expect($response->is_internal)->toBeFalse();

    Queue::assertPushed(SendTicketResponseNotification::class);
    Queue::assertPushed(SendSocialReplyJob::class);
});

test('pic yang tidak bertugas hari ini hanya menyimpan catatan internal tanpa dispatch job', function () {
    Queue::fake();
    Event::fake([TicketUpdated::class]);

    $onDuty = User::factory()->create(['role' => UserRole::Operator, 'is_active' => true]);
    $pic = User::factory()->create(['role' => UserRole::Operator, 'is_active' => true]);
    createTodayDuty($onDuty, DutyStatus::Active);
    $ticket = createSocialTicketForReplyTest($pic);

    actingAs($pic)
        ->post(route('dashboard.operator.incoming-reports.responses.store', ['ticket' => $ticket->id]), [
            'response_type' => 'respon_awal',
            'response_message' => 'Catatan internal PIC',
            'send_to_social' => true,
            // Flag palsu dari klien tidak boleh dipercaya.
            'is_internal' => false,
            'idempotency_key' => Str::uuid()->toString(),
        ])
        ->assertRedirect();

    $response = TicketResponse::where('ticket_id', $ticket->id)->firstOrFail();
    expect($response->is_internal)->toBeTrue()
        ->and($response->email_status->value)->toBe('skipped');

    Queue::assertNotPushed(SendTicketResponseNotification::class);
    Queue::assertNotPushed(SendSocialReplyJob::class);

    Event::assertDispatched(TicketUpdated::class, function (TicketUpdated $event): bool {
        return $event->response === null && ! array_key_exists('response', $event->broadcastWith());
    });
});

test('operator bukan pic dan tidak bertugas ditolak 403', function () {
    Queue::fake();

    $onDuty = User::factory()->create(['role' => UserRole::Operator, 'is_active' => true]);
    $pic = User::factory()->create(['role' => UserRole::Operator, 'is_active' => true]);
    $otherOperator = User::factory()->create(['role' => UserRole::Operator, 'is_active' => true]);
    createTodayDuty($onDuty, DutyStatus::Active);
    $ticket = createSocialTicketForReplyTest($pic);

    actingAs($otherOperator)
        ->post(route('dashboard.operator.incoming-reports.responses.store', ['ticket' => $ticket->id]), [
            'response_type' => 'respon_awal',
            'response_message' => 'Seharusnya ditolak',
            'idempotency_key' => Str::uuid()->toString(),
        ])
        ->assertForbidden();

    expect(TicketResponse::where('ticket_id', $ticket->id)->count())->toBe(0);
    Queue::assertNotPushed(SendTicketResponseNotification::class);
    Queue::assertNotPushed(SendSocialReplyJob::class);
});

test('admin selalu dapat mengirim ke pelapor pada laporan tanpa PIC maupun ber-PIC lain meski klien memalsukan is_internal', function () {
    Queue::fake();

    $admin = User::factory()->create(['role' => UserRole::Admin, 'is_active' => true]);
    $otherPic = User::factory()->create(['role' => UserRole::Operator, 'is_active' => true]);
    createTodayDuty($otherPic, DutyStatus::Active);

    $unassignedTicket = createSocialTicketForReplyTest(null, 'free');
    $assignedTicket = createSocialTicketForReplyTest($otherPic, 'round_robin');

    actingAs($admin)
        ->post(route('dashboard.admin.incoming-reports.responses.store', ['ticket' => $unassignedTicket->id]), [
            'response_type' => 'respon_awal',
            'response_message' => 'Balasan admin untuk laporan tanpa PIC.',
            'send_to_social' => true,
            'is_internal' => true,
            'idempotency_key' => Str::uuid()->toString(),
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $resp1 = TicketResponse::where('ticket_id', $unassignedTicket->id)->firstOrFail();
    expect($resp1->is_internal)->toBeFalse();

    actingAs($admin)
        ->post(route('dashboard.admin.incoming-reports.responses.store', ['ticket' => $assignedTicket->id]), [
            'response_type' => 'respon_awal',
            'response_message' => 'Balasan admin untuk laporan ber-PIC orang lain.',
            'send_to_social' => true,
            'is_internal' => true,
            'idempotency_key' => Str::uuid()->toString(),
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $resp2 = TicketResponse::where('ticket_id', $assignedTicket->id)->firstOrFail();
    expect($resp2->is_internal)->toBeFalse();

    Queue::assertPushed(SendTicketResponseNotification::class, 2);
    Queue::assertPushed(SendSocialReplyJob::class, 2);
});

test('pesan yang sama persis dengan teks alert atau error sistem ditolak 422', function () {
    Queue::fake();

    $pic = User::factory()->create(['role' => UserRole::Operator, 'is_active' => true]);
    $ticket = createSocialTicketForReplyTest($pic);

    actingAs($pic)
        ->post(route('dashboard.operator.incoming-reports.responses.store', ['ticket' => $ticket->id]), [
            'response_type' => 'respon_awal',
            'response_message' => 'Anda bukan operator bertugas hari ini. Jawaban Anda hanya tersimpan sebagai catatan internal dan tidak dikirim ke pelapor.',
            'idempotency_key' => Str::uuid()->toString(),
        ])
        ->assertSessionHasErrors([
            'response_message' => 'Isi pesan sama dengan teks pemberitahuan sistem. Tuliskan jawaban atau catatan Anda sendiri.',
        ]);

    expect(TicketResponse::where('ticket_id', $ticket->id)->count())->toBe(0);
    Queue::assertNotPushed(SendTicketResponseNotification::class);
    Queue::assertNotPushed(SendSocialReplyJob::class);
});

test('jadwal berstatus conflict tidak dihitung bertugas hari ini', function () {
    Queue::fake();

    $pic = User::factory()->create(['role' => UserRole::Operator, 'is_active' => true]);
    createTodayDuty($pic, DutyStatus::Conflict);
    $ticket = createSocialTicketForReplyTest($pic);

    actingAs($pic)
        ->post(route('dashboard.operator.incoming-reports.responses.store', ['ticket' => $ticket->id]), [
            'response_type' => 'respon_awal',
            'response_message' => 'Tetap jadi catatan internal saat jadwal conflict',
            'send_to_social' => true,
            'idempotency_key' => Str::uuid()->toString(),
        ])
        ->assertRedirect();

    $response = TicketResponse::where('ticket_id', $ticket->id)->firstOrFail();
    expect($response->is_internal)->toBeTrue();
    Queue::assertNotPushed(SendTicketResponseNotification::class);
    Queue::assertNotPushed(SendSocialReplyJob::class);
});

test('operator bertugas kemarin atau besok tidak dianggap bertugas hari ini pada batas tengah malam Asia/Jakarta', function () {
    Queue::fake();

    $pic = User::factory()->create(['role' => UserRole::Operator, 'is_active' => true]);
    $yesterday = DutyCache::today()->subDay();
    $tomorrow = DutyCache::today()->addDay();

    createTodayDuty($pic, DutyStatus::Active, $yesterday);
    createTodayDuty($pic, DutyStatus::Active, $tomorrow);

    $ticket = createSocialTicketForReplyTest($pic);

    actingAs($pic)
        ->post(route('dashboard.operator.incoming-reports.responses.store', ['ticket' => $ticket->id]), [
            'response_type' => 'respon_awal',
            'response_message' => 'Bukan tugas hari ini',
            'idempotency_key' => Str::uuid()->toString(),
        ])
        ->assertRedirect();

    $response = TicketResponse::where('ticket_id', $ticket->id)->firstOrFail();
    expect($response->is_internal)->toBeTrue();
    Queue::assertNotPushed(SendTicketResponseNotification::class);
    Queue::assertNotPushed(SendSocialReplyJob::class);
});

test('tanggapan internal tersembunyi di halaman cek pelapor dan tidak bisa di-resend', function () {
    $admin = User::factory()->create(['role' => UserRole::Admin, 'is_active' => true]);
    $pic = User::factory()->create(['role' => UserRole::Operator, 'is_active' => true]);
    $ticket = createSocialTicketForReplyTest($pic);

    $internal = TicketResponse::create([
        'ticket_id' => $ticket->id,
        'user_id' => $pic->id,
        'type' => 'respon_awal',
        'is_internal' => true,
        'message' => 'Rahasia internal petugas',
        'email_status' => 'failed',
        'sent_at' => now(),
    ]);

    $public = TicketResponse::create([
        'ticket_id' => $ticket->id,
        'user_id' => $admin->id,
        'type' => 'respon_substantif',
        'is_internal' => false,
        'message' => 'Jawaban resmi untuk pelapor',
        'email_status' => 'sent',
        'sent_at' => now(),
    ]);

    get(route('tickets.check', ['ticket_number' => $ticket->ticket_number]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('ticket.responses', 1)
            ->where('ticket.responses.0.id', $public->id)
        );

    actingAs($admin)
        ->post(route('dashboard.admin.incoming-reports.responses.resend', [
            'ticket' => $ticket->id,
            'response' => $internal->id,
        ]), ['reporter_email' => 'baru@example.com'])
        ->assertForbidden();

    $delivery = SocialReplyDelivery::create([
        'ticket_response_id' => $internal->id,
        'platform' => 'instagram',
        'status' => SocialReplyStatus::Failed,
        'target_external_id' => (string) $ticket->external_id,
        'attempts' => 1,
    ]);

    expect($delivery)->not->toBeNull();

    actingAs($admin)
        ->post(route('dashboard.admin.incoming-reports.responses.resend-social', [
            'ticket' => $ticket->id,
            'response' => $internal->id,
        ]))
        ->assertForbidden();
});

test('keputusan tetap akurat saat cache kosong dengan fallback database', function () {
    Queue::fake();

    $onDuty = User::factory()->create(['role' => UserRole::Operator, 'is_active' => true]);
    createTodayDuty($onDuty, DutyStatus::Active);
    Cache::flush();

    $ticket = createSocialTicketForReplyTest($onDuty);

    actingAs($onDuty)
        ->post(route('dashboard.operator.incoming-reports.responses.store', ['ticket' => $ticket->id]), [
            'response_type' => 'respon_awal',
            'response_message' => 'Fallback DB bekerja',
            'idempotency_key' => Str::uuid()->toString(),
        ])
        ->assertRedirect();

    $response = TicketResponse::where('ticket_id', $ticket->id)->firstOrFail();
    expect($response->is_internal)->toBeFalse();
    Queue::assertPushed(SendTicketResponseNotification::class);
});

test('tiga halaman detail mengirim props replyDelivery yang konsisten', function () {
    $admin = User::factory()->create(['role' => UserRole::Admin, 'is_active' => true]);
    $onDuty = User::factory()->create(['role' => UserRole::Operator, 'is_active' => true, 'name' => 'Operator Piket']);
    $pic = User::factory()->create(['role' => UserRole::Operator, 'is_active' => true]);
    createTodayDuty($onDuty, DutyStatus::Active);

    $incomingTicket = createSocialTicketForReplyTest($pic);
    $inputDataTicket = createSocialTicketForReplyTest($pic);
    $inputDataTicket->update(['source_app' => 'admin', 'created_by' => $pic->id]);

    // 1. Laporan Masuk (PIC tidak bertugas -> internal)
    actingAs($pic)
        ->get(route('dashboard.operator.incoming-reports.show', ['ticketNumber' => $incomingTicket->ticket_number]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('replyDelivery.mode', 'internal')
            ->where('replyDelivery.on_duty_name', 'Operator Piket')
        );

    // 2. Tugas Saya (PIC tidak bertugas -> internal)
    actingAs($pic)
        ->get(route('dashboard.operator.incoming-reports.show', ['ticketNumber' => $incomingTicket->ticket_number, 'origin' => 'my-reports']))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('replyDelivery.mode', 'internal')
            ->where('replyDelivery.on_duty_name', 'Operator Piket')
        );

    // 3. Input Data (Admin -> deliver; PIC tidak bertugas -> internal)
    actingAs($admin)
        ->get(route('dashboard.admin.input-data.show', ['ticketNumber' => $inputDataTicket->ticket_number]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('replyDelivery.mode', 'deliver')
            ->where('replyDelivery.on_duty_name', 'Operator Piket')
        );

    actingAs($pic)
        ->get(route('dashboard.operator.input-data.show', ['ticketNumber' => $inputDataTicket->ticket_number]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('replyDelivery.mode', 'internal')
        );
});

test('catatan internal dengan angka wajar seperti 10000000 lolos dan tidak false positive', function () {
    Queue::fake();

    $onDuty = User::factory()->create(['role' => UserRole::Operator, 'is_active' => true]);
    $pic = User::factory()->create(['role' => UserRole::Operator, 'is_active' => true]);
    createTodayDuty($onDuty, DutyStatus::Active);
    $ticket = createSocialTicketForReplyTest($pic);

    actingAs($pic)
        ->post(route('dashboard.operator.incoming-reports.responses.store', ['ticket' => $ticket->id]), [
            'response_type' => 'respon_awal',
            'response_message' => 'Total anggaran yang dicatat sebesar Rp 10000000 sesuai dokumen.',
            'idempotency_key' => Str::uuid()->toString(),
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $response = TicketResponse::where('ticket_id', $ticket->id)->firstOrFail();
    expect($response->is_internal)->toBeTrue();
    Queue::assertNotPushed(SendTicketResponseNotification::class);
    Queue::assertNotPushed(SendSocialReplyJob::class);
});

test('catatan internal dengan potongan teks berulang ditolak validasi field spesifik', function () {
    Queue::fake();

    $onDuty = User::factory()->create(['role' => UserRole::Operator, 'is_active' => true]);
    $pic = User::factory()->create(['role' => UserRole::Operator, 'is_active' => true]);
    createTodayDuty($onDuty, DutyStatus::Active);
    $ticket = createSocialTicketForReplyTest($pic);

    actingAs($pic)
        ->post(route('dashboard.operator.incoming-reports.responses.store', ['ticket' => $ticket->id]), [
            'response_type' => 'respon_awal',
            'response_message' => str_repeat('incoming-reports/I-1400/122026/XU1306 ', 5),
            'idempotency_key' => Str::uuid()->toString(),
        ])
        ->assertSessionHasErrors([
            'response_message' => 'Pesan tanggapan terdeteksi berisi potongan teks yang berulang. Periksa kembali isi balasan sebelum mengirim.',
        ]);

    expect(TicketResponse::where('ticket_id', $ticket->id)->count())->toBe(0);
    Queue::assertNotPushed(SendTicketResponseNotification::class);
    Queue::assertNotPushed(SendSocialReplyJob::class);
});

test('pesan yang sama dengan error sistem berkode acak juga ditolak dengan pesan field yang jelas', function () {
    Queue::fake();

    $pic = User::factory()->create(['role' => UserRole::Operator, 'is_active' => true]);
    $ticket = createSocialTicketForReplyTest($pic);

    actingAs($pic)
        ->post(route('dashboard.operator.incoming-reports.responses.store', ['ticket' => $ticket->id]), [
            'response_type' => 'respon_awal',
            'response_message' => 'Gagal menyimpan tanggapan (Kode: AB12CD34). Silakan coba lagi.',
            'idempotency_key' => Str::uuid()->toString(),
        ])
        ->assertSessionHasErrors([
            'response_message' => 'Isi pesan sama dengan teks pemberitahuan sistem. Tuliskan jawaban atau catatan Anda sendiri.',
        ]);

    expect(TicketResponse::where('ticket_id', $ticket->id)->count())->toBe(0);
    Queue::assertNotPushed(SendTicketResponseNotification::class);
});

test('operator bertugas hari ini mengirim ke pelapor pada laporan ber-PIC lain walau mode claim', function () {
    Queue::fake();

    $onDuty = User::factory()->create(['role' => UserRole::Operator, 'is_active' => true]);
    $pic = User::factory()->create(['role' => UserRole::Operator, 'is_active' => true]);
    createTodayDuty($onDuty, DutyStatus::Active);

    $takenTicket = createSocialTicketForReplyTest($pic, 'claim');

    actingAs($onDuty)
        ->post(route('dashboard.operator.incoming-reports.responses.store', ['ticket' => $takenTicket->id]), [
            'response_type' => 'respon_awal',
            'response_message' => 'Operator bertugas mengirim jawaban untuk tiket claim milik PIC lain.',
            'idempotency_key' => Str::uuid()->toString(),
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $response = TicketResponse::where('ticket_id', $takenTicket->id)->firstOrFail();
    expect($response->is_internal)->toBeFalse();

    Queue::assertPushed(SendTicketResponseNotification::class);
    Queue::assertPushed(SendSocialReplyJob::class);
});

test('operator bertugas hari ini menerima tombol balas dan composer deliver pada laporan PIC lain', function () {
    $onDuty = User::factory()->create(['role' => UserRole::Operator, 'is_active' => true]);
    $pic = User::factory()->create(['role' => UserRole::Operator, 'is_active' => true]);
    createTodayDuty($onDuty, DutyStatus::Active);

    $ticket = createSocialTicketForReplyTest($pic, 'claim');

    actingAs($onDuty)
        ->get(route('dashboard.operator.incoming-reports.show', ['ticketNumber' => $ticket->ticket_number]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('can.reply', true)
            ->where('can_deliver', true)
            ->where('replyDelivery.mode', 'deliver')
            ->where('replyDisabledReason', null)
        );
});

test('teks komposer dan nomor laporan berulang ditolak sebagai isi tanggapan', function () {
    Queue::fake();

    $pic = User::factory()->create(['role' => UserRole::Operator, 'is_active' => true]);
    $ticket = createSocialTicketForReplyTest($pic);
    $url = route('dashboard.operator.incoming-reports.responses.store', ['ticket' => $ticket->id]);

    // Teks judul + keterangan komposer yang ikut tersalin.
    actingAs($pic)
        ->post($url, [
            'response_type' => 'respon_substantif',
            'response_message' => "Tambah Catatan Internal\r\n\r\nCatatan hanya terlihat oleh petugas di Riwayat Tanggapan.\r\n\r\nPetugas hari ini: Operator",
        ])
        ->assertSessionHasErrors('response_message');

    // Nomor laporan ditempel tiga kali tanpa spasi.
    actingAs($pic)
        ->post($url, [
            'response_type' => 'respon_substantif',
            'response_message' => 'I-1400/122026/GN1271I-1400/122026/GN1271I-1400/122026/GN1271',
        ])
        ->assertSessionHasErrors('response_message');

    // Teks sama yang diulang dengan spasi di antaranya.
    actingAs($pic)
        ->post($url, [
            'response_type' => 'respon_substantif',
            'response_message' => 'hallahhh gitu dioang pun, biar susah gimana bg?   hallahhh gitu dioang pun, biar susah gimana bg?',
        ])
        ->assertSessionHasErrors('response_message');

    expect(TicketResponse::where('ticket_id', $ticket->id)->count())->toBe(0);
});

test('admin menerima composer_mode deliver di laporan masuk dan input data', function () {
    $admin = User::factory()->create(['role' => UserRole::Admin, 'is_active' => true]);
    $pic = User::factory()->create(['role' => UserRole::Operator, 'is_active' => true]);

    $incomingTicket = createSocialTicketForReplyTest($pic);
    $inputDataTicket = createSocialTicketForReplyTest($pic);
    $inputDataTicket->update(['source_app' => 'admin', 'created_by' => $pic->id]);

    actingAs($admin)
        ->get(route('dashboard.admin.incoming-reports.show', ['ticketNumber' => $incomingTicket->ticket_number]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('replyDelivery.mode', 'deliver')
            ->where('can.reply', true)
        );

    actingAs($admin)
        ->get(route('dashboard.admin.input-data.show', ['ticketNumber' => $inputDataTicket->ticket_number]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('replyDelivery.mode', 'deliver')
            ->where('can.reply', true)
        );
});
