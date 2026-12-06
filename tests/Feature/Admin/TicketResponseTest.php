<?php

use App\Mail\TicketResponseSubmitted;
use App\Models\Channel;
use App\Models\Ticket;
use App\Models\TicketResponse;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

use function Pest\Laravel\actingAs;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->channel = Channel::firstOrCreate(
        ['slug' => 'website'],
        [
            'name' => 'Website',
            'sort_order' => 1,
            'is_active' => true,
        ]
    );

    $this->admin = User::factory()->create(['role' => 'admin']);
});

test('admin can respond to a ticket and email is queued to reporter', function () {
    Mail::fake();

    $ticket = Ticket::create([
        'ticket_number' => 'L-1400/092026/0001',
        'period' => '2026-09',
        'sequence' => 1,
        'classification' => 'pengaduan',
        'service_type' => 'pst',
        'channel_id' => $this->channel->id,
        'reporter_name' => 'Budi Santoso',
        'reporter_email' => 'budi@example.com',
        'content' => 'Laporan pengujian tanggapan admin dan pengiriman email.',
        'status' => 'baru',
    ]);

    actingAs($this->admin)
        ->post(route('dashboard.admin.incoming-reports.responses.store', $ticket), [
            'response_type' => 'respon_substantif',
            'response_message' => 'Terima kasih atas laporan Anda. Laporan telah kami tindak lanjuti.',
        ])
        ->assertRedirect();

    $this->assertDatabaseHas('tickets', [
        'id' => $ticket->id,
        'status' => 'respon_substantif',
    ]);

    $this->assertDatabaseHas('ticket_responses', [
        'ticket_id' => $ticket->id,
        'type' => 'respon_substantif',
        'message' => 'Terima kasih atas laporan Anda. Laporan telah kami tindak lanjuti.',
    ]);

    Mail::assertQueued(TicketResponseSubmitted::class, function ($mail) use ($ticket) {
        return $mail->hasTo('budi@example.com') &&
            $mail->ticket->id === $ticket->id;
    });
});

test('admin response includes attachments and updates redis cache', function () {
    Mail::fake();
    Storage::fake('public');

    $ticket = Ticket::create([
        'ticket_number' => 'L-1400/092026/0002',
        'period' => '2026-09',
        'sequence' => 2,
        'classification' => 'pengaduan',
        'service_type' => 'pst',
        'channel_id' => $this->channel->id,
        'reporter_name' => 'Siti Nurhaliza',
        'reporter_email' => 'siti@example.com',
        'content' => 'Laporan pengujian lampiran respon.',
        'status' => 'baru',
    ]);

    $file = UploadedFile::fake()->create('bukti_tindak_lanjut.pdf', 500, 'application/pdf');

    actingAs($this->admin)
        ->post(route('dashboard.admin.incoming-reports.responses.store', $ticket), [
            'response_type' => 'respon_awal',
            'response_message' => 'Respon awal dengan dokumen terlampir.',
            'response_attachments' => [$file],
        ])
        ->assertRedirect();

    $this->assertDatabaseHas('response_attachments', [
        'original_name' => 'bukti_tindak_lanjut.pdf',
    ]);

    $responseModel = $ticket->responses()->first();
    expect(Cache::has("response:{$responseModel->id}"))->toBeTrue();

    Mail::assertQueued(TicketResponseSubmitted::class);
});

test('response does not downgrade a higher ticket status', function () {
    Mail::fake();

    $ticket = Ticket::create([
        'ticket_number' => 'L-1400/092026/0003',
        'period' => '2026-09',
        'sequence' => 3,
        'classification' => 'pengaduan',
        'service_type' => 'pst',
        'channel_id' => $this->channel->id,
        'content' => 'Laporan pengujian status hierarchy.',
        'status' => 'respon_substantif',
        'completed_at' => now(),
    ]);

    actingAs($this->admin)
        ->post(route('dashboard.admin.incoming-reports.responses.store', $ticket), [
            'response_type' => 'respon_awal',
            'response_message' => 'Catatan tambahan tanpa menurunkan status tiket.',
        ])
        ->assertRedirect();

    expect($ticket->fresh()->status)->toBe('respon_substantif');
});

test('completed ticket cannot receive a new response', function () {
    Mail::fake();

    $ticket = Ticket::create([
        'ticket_number' => 'L-1400/092026/0004',
        'period' => '2026-09',
        'sequence' => 4,
        'classification' => 'pengaduan',
        'service_type' => 'pst',
        'channel_id' => $this->channel->id,
        'content' => 'Laporan pengujian tiket selesai.',
        'status' => 'selesai',
        'completed_at' => now(),
    ]);

    actingAs($this->admin)
        ->post(route('dashboard.admin.incoming-reports.responses.store', $ticket), [
            'response_type' => 'respon_substantif',
            'response_message' => 'Percobaan membalas tiket yang sudah selesai.',
        ])
        ->assertSessionHasErrors('response_message');

    expect($ticket->responses()->count())->toBe(0);
});

test('laporan masuk detail lists responses oldest first', function () {
    $ticket = Ticket::create([
        'ticket_number' => 'L-1400/092026/0005',
        'period' => '2026-09',
        'sequence' => 5,
        'classification' => 'pengaduan',
        'service_type' => 'pst',
        'channel_id' => $this->channel->id,
        'content' => 'Laporan pengujian urutan riwayat tanggapan.',
        'status' => 'respon_substantif',
        'completed_at' => now(),
    ]);

    $older = TicketResponse::create([
        'ticket_id' => $ticket->id,
        'user_id' => $this->admin->id,
        'type' => 'respon_awal',
        'message' => 'Respon lama yang harus muncul di atas.',
        'sent_at' => now()->subHour(),
        'created_at' => now()->subHour(),
        'updated_at' => now()->subHour(),
    ]);

    $newer = TicketResponse::create([
        'ticket_id' => $ticket->id,
        'user_id' => $this->admin->id,
        'type' => 'respon_substantif',
        'message' => 'Respon baru yang harus muncul di bawah.',
        'sent_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    actingAs($this->admin)
        ->get(route('dashboard.admin.incoming-reports.show', ['ticketNumber' => $ticket->ticket_number]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('dashboard/admin/incoming-reports/show/index')
            ->where('ticket.responses.0.id', $older->id)
            ->where('ticket.responses.1.id', $newer->id)
        );
});

test('incoming reports detail still shows system and staff responses', function () {
    $ticket = Ticket::create([
        'ticket_number' => 'L-1400/092026/0998',
        'period' => '2026-09',
        'sequence' => 998,
        'classification' => 'pengaduan',
        'service_type' => 'pst',
        'channel_id' => $this->channel->id,
        'content' => 'Laporan pengujian riwayat tanggapan petugas.',
        'status' => 'respon_substantif',
    ]);

    $staff = TicketResponse::create([
        'ticket_id' => $ticket->id,
        'user_id' => $this->admin->id,
        'type' => 'respon_substantif',
        'is_system' => false,
        'message' => 'asdasdasdasdasdasdsad',
        'sent_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $system = TicketResponse::create([
        'ticket_id' => $ticket->id,
        'user_id' => $this->admin->id,
        'type' => 'respon_substantif',
        'is_system' => true,
        'message' => 'Laporan ditandai oleh Administrator. Catatan: asdasdasd',
        'sent_at' => now()->subMinute(),
        'created_at' => now()->subMinute(),
        'updated_at' => now()->subMinute(),
    ]);

    actingAs($this->admin)
        ->get(route('dashboard.admin.incoming-reports.show', ['ticketNumber' => $ticket->ticket_number]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('dashboard/admin/incoming-reports/show/index')
            ->where('ticket.responses', fn ($responses) => count($responses) === 2)
        );
});

test('response message containing URL and permission text is stored exactly once', function () {
    Mail::fake();

    $ticket = Ticket::create([
        'ticket_number' => 'I-1400/122026/XU1306',
        'period' => '2026-12',
        'sequence' => 1306,
        'classification' => 'permintaan_informasi',
        'channel_id' => $this->channel->id,
        'reporter_name' => 'Warga Uji',
        'reporter_email' => 'uji@example.com',
        'content' => 'Pertanyaan pengujian teks tanggapan.',
        'status' => 'baru',
    ]);

    $message = 'incoming-reports/I-1400/122026/XU1306 pages_manage_engagement';

    actingAs($this->admin)
        ->post(route('dashboard.admin.incoming-reports.responses.store', $ticket), [
            'response_type' => 'respon_awal',
            'response_message' => $message,
        ])
        ->assertRedirect();

    $responses = TicketResponse::where('ticket_id', $ticket->id)->get();

    expect($responses)->toHaveCount(1)
        ->and($responses->first()->message)->toBe($message);
});

test('reply message made of one repeated fragment is rejected before it is stored', function () {
    Mail::fake();

    $ticket = Ticket::create([
        'ticket_number' => 'L-1400/092026/0006',
        'period' => '2026-09',
        'sequence' => 6,
        'classification' => 'pengaduan',
        'service_type' => 'pst',
        'channel_id' => $this->channel->id,
        'content' => 'Laporan pengujian teks tanggapan berulang.',
        'status' => 'baru',
    ]);

    $message = str_repeat('pages_manage_engagement', 10);

    actingAs($this->admin)
        ->post(route('dashboard.admin.incoming-reports.responses.store', $ticket), [
            'response_type' => 'respon_awal',
            'response_message' => $message,
        ])
        ->assertSessionHasErrors([
            'response_message' => 'Pesan tanggapan terdeteksi berisi potongan teks yang berulang. Periksa kembali isi balasan sebelum mengirim.',
        ]);

    expect(TicketResponse::where('ticket_id', $ticket->id)->count())->toBe(0);
    Mail::assertNothingQueued();
});

test('reply message with a word repeated a few times is still accepted', function () {
    Mail::fake();

    $ticket = Ticket::create([
        'ticket_number' => 'L-1400/092026/0007',
        'period' => '2026-09',
        'sequence' => 7,
        'classification' => 'pengaduan',
        'service_type' => 'pst',
        'channel_id' => $this->channel->id,
        'content' => 'Laporan pengujian teks tanggapan wajar.',
        'status' => 'baru',
    ]);

    $message = 'Terima kasih, terima kasih. Laporan Anda sudah kami tindak lanjuti.';

    actingAs($this->admin)
        ->post(route('dashboard.admin.incoming-reports.responses.store', $ticket), [
            'response_type' => 'respon_awal',
            'response_message' => $message,
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    expect(TicketResponse::where('ticket_id', $ticket->id)->value('message'))->toBe($message);
});
