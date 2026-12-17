<?php

use App\Actions\AutoCloseTickets;
use App\Actions\ReplyFromReporter;
use App\Actions\ReplyToTicket;
use App\Enums\DutyStatus;
use App\Enums\UserRole;
use App\Events\InboxChanged;
use App\Events\TicketUpdated;
use App\Models\Channel;
use App\Models\DutySchedule;
use App\Models\Setting;
use App\Models\Ticket;
use App\Models\TicketSlaBreach;
use App\Models\User;
use App\Notifications\LaporanNotification;
use App\Services\OperatorPerformanceService;
use App\Services\TicketAssignmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->channel = Channel::firstOrCreate(['slug' => 'website'], ['name' => 'Website', 'is_active' => true]);
    $this->admin = User::factory()->create(['role' => UserRole::Admin, 'is_active' => true]);
    $this->picA = User::factory()->create(['role' => UserRole::Operator, 'name' => 'Operator A', 'is_active' => true]);
    $this->picB = User::factory()->create(['role' => UserRole::Operator, 'name' => 'Operator B', 'is_active' => true]);

    Setting::set('auto_close_pengaduan_days', '3');
    Setting::set('auto_close_aspirasi_days', '2');
    Setting::set('auto_close_permintaan_informasi_days', '5');
});

function makeSlaTicket(string $classification = 'pengaduan', string $status = 'baru', string $suffix = '01', ?int $assignedTo = null): Ticket
{
    return Ticket::create([
        'ticket_number' => strtoupper(substr($classification, 0, 1)).'-1400/122026/SL'.$suffix,
        'period' => '2026-12',
        'sequence' => random_int(1000, 999999),
        'classification' => $classification,
        'title' => 'Uji SLA '.$classification,
        'channel_id' => test()->channel->id,
        'content' => 'Isi laporan uji SLA.',
        'status' => $status,
        'assigned_to' => $assignedTo,
        'source_app' => 'web',
        'is_read' => true,
    ]);
}

test('alur 1 & 2: tiket baru belum menjalankan hitung mundur; operator balas mulai menunggu pelapor; pelapor diam jadi auto close BUKAN kedaluwarsa', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-10 09:00:00', 'Asia/Jakarta'));

    $ticket = makeSlaTicket('aspirasi', 'baru', '01', $this->picA->id);
    expect($ticket->sla_waiting_for)->toBeNull()
        ->and($ticket->sla_deadline_at)->toBeNull();

    // Operator balas -> hitung mundur menunggu pelapor (2 hari).
    $ticket->update(['status' => 'respon_awal']);
    $ticket->responses()->create([
        'user_id' => $this->picA->id,
        'type' => 'respon_awal',
        'message' => 'Terima kasih, mohon konfirmasi kembali.',
        'sent_at' => now(),
    ]);

    $fresh = $ticket->fresh();
    expect($fresh->sla_waiting_for)->toBe(AutoCloseTickets::WAITING_FOR_REPORTER)
        ->and($fresh->sla_deadline_at?->timezone('Asia/Jakarta')->format('Y-m-d H:i:s'))->toBe('2026-12-12 09:00:00');

    // Pelapor diam sampai lewat batas -> otomatis Selesai (auto_close), BUKAN kedaluwarsa & tidak ada breach.
    Carbon::setTestNow(Carbon::parse('2026-12-12 09:05:00', 'Asia/Jakarta'));
    $this->artisan('tickets:auto-close')->assertSuccessful();

    $closed = $ticket->fresh();
    expect($closed->status)->toBe('selesai')
        ->and($closed->closed_reason)->toBe('auto_close')
        ->and($closed->is_expired)->toBeFalse()
        ->and(TicketSlaBreach::where('ticket_id', $closed->id)->count())->toBe(0);

    Carbon::setTestNow();
});

test('alur 3, 4 & 5: pelapor balas mulai menunggu operator, pesan susulan tidak reset, lewat batas jadi Kedaluwarsa + keterlambatan PIC, tetap bisa dibalas dan catatan keterlambatan tidak dihapus', function () {
    Event::fake([InboxChanged::class, TicketUpdated::class]);
    Notification::fake();
    Carbon::setTestNow(Carbon::parse('2026-12-10 09:00:00', 'Asia/Jakarta'));

    $ticket = makeSlaTicket('aspirasi', 'respon_awal', '02', $this->picA->id);
    $ticket->responses()->create([
        'user_id' => $this->picA->id,
        'type' => 'respon_awal',
        'message' => 'Silakan jelaskan detailnya.',
        'sent_at' => now(),
    ]);

    // Pelapor membalas pada 10 Des 10:00 -> mulai hitung mundur menunggu operator (batas: 12 Des 10:00).
    Carbon::setTestNow(Carbon::parse('2026-12-10 10:00:00', 'Asia/Jakarta'));
    app(ReplyFromReporter::class)->handle($ticket->fresh(), 'Ini detail pertanyaan saya.');

    $afterReply1 = $ticket->fresh();
    expect($afterReply1->sla_waiting_for)->toBe(AutoCloseTickets::WAITING_FOR_OPERATOR)
        ->and($afterReply1->sla_deadline_at?->timezone('Asia/Jakarta')->format('Y-m-d H:i:s'))->toBe('2026-12-12 10:00:00');

    // Pesan susulan dari pelapor pada 11 Des 15:00 -> TIDAK mengulang hitungan (tetap 12 Des 10:00).
    Carbon::setTestNow(Carbon::parse('2026-12-11 15:00:00', 'Asia/Jakarta'));
    app(ReplyFromReporter::class)->handle($ticket->fresh(), 'Halo min, belum dibalas ya?');

    expect($ticket->fresh()->sla_deadline_at?->timezone('Asia/Jakarta')->format('Y-m-d H:i:s'))
        ->toBe('2026-12-12 10:00:00');

    // Operator tidak membalas sampai lewat batas (12 Des 10:05) -> jalankan scheduler 2x (harus idempotent).
    Carbon::setTestNow(Carbon::parse('2026-12-12 10:05:00', 'Asia/Jakarta'));
    $this->artisan('tickets:auto-close')->assertSuccessful();
    $this->artisan('tickets:auto-close')->assertSuccessful();

    $expired = $ticket->fresh();
    expect($expired->status)->toBe('respon_awal') // Tetap aktif, masih bisa dibalas!
        ->and($expired->is_expired)->toBeTrue()
        ->and($expired->expired_at)->not->toBeNull();

    // Tepat 1 catatan keterlambatan milik picA (scheduler 2x tidak menggandakan).
    $breaches = TicketSlaBreach::where('ticket_id', $expired->id)->get();
    expect($breaches)->toHaveCount(1)
        ->and($breaches[0]->pic_user_id)->toBe($this->picA->id)
        ->and($breaches[0]->responded_at)->toBeNull();

    // Event Reverb + Notifikasi ke PIC dan Admin terkirim.
    Event::assertDispatched(TicketUpdated::class);
    Event::assertDispatched(InboxChanged::class);
    Notification::assertSentTo($this->picA, LaporanNotification::class);
    Notification::assertSentTo($this->admin, LaporanNotification::class);

    // Cek API Android menampilkan status kedaluwarsa & waiting_for.
    config()->set('app.api_key', 'test-api-key');
    $this->withHeader('X-API-KEY', 'test-api-key')
        ->getJson('/api/check/'.$expired->ticket_number)
        ->assertOk()
        ->assertJsonPath('data.is_expired', true)
        ->assertJsonPath('data.sla_waiting_for', 'operator');

    // Cek kinerja operator mencatat lateness_count = 1 untuk picA.
    $perf = app(OperatorPerformanceService::class)->compute(['from' => 'semua', 'to' => 'semua']);
    $rowA = collect($perf['operators'])->firstWhere('id', $this->picA->id);
    expect($rowA['lateness_count'])->toBe(1);

    // Operator akhirnya membalas tiket kedaluwarsa lewat ReplyToTicket pada 13 Des 08:00 -> tiket aktif lagi,
    // hitung mundur menunggu pelapor dimulai, catatan keterlambatan TIDAK dihapus dan responded_at terisi.
    Carbon::setTestNow(Carbon::parse('2026-12-13 08:00:00', 'Asia/Jakarta'));
    DutySchedule::withoutLockGuard(function (): void {
        DutySchedule::create([
            'date' => '2026-12-13',
            'user_id' => $this->picA->id,
            'status' => DutyStatus::Active,
        ]);
    });
    $replyResult = app(ReplyToTicket::class)->handle($expired, $this->picA, [
        'type' => 'respon_substantif',
        'message' => 'Mohon maaf atas keterlambatan, berikut jawabannya.',
        'send_to_social' => false,
    ]);
    expect($replyResult->response->is_internal)->toBeFalse();

    $reactivated = $ticket->fresh();
    expect($reactivated->is_expired)->toBeFalse()
        ->and($reactivated->sla_waiting_for)->toBe(AutoCloseTickets::WAITING_FOR_REPORTER)
        ->and($reactivated->sla_deadline_at?->timezone('Asia/Jakarta')->format('Y-m-d H:i:s'))->toBe('2026-12-15 08:00:00');

    $breachAfter = TicketSlaBreach::where('ticket_id', $expired->id)->first();
    expect($breachAfter)->not->toBeNull()
        ->and($breachAfter->pic_user_id)->toBe($this->picA->id)
        ->and($breachAfter->responded_at?->timezone('Asia/Jakarta')->format('Y-m-d H:i:s'))->toBe('2026-12-13 08:00:00');

    Carbon::setTestNow();
});

test('alur 6: ganti PIC tidak mengulang hitungan dan tidak memindahkan catatan keterlambatan yang sudah ada', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-10 09:00:00', 'Asia/Jakarta'));

    $ticket = makeSlaTicket('aspirasi', 'respon_awal', '03', $this->picA->id);
    $ticket->responses()->create([
        'user_id' => $this->picA->id,
        'type' => 'respon_awal',
        'message' => 'Balasan awal.',
        'sent_at' => now(),
    ]);

    Carbon::setTestNow(Carbon::parse('2026-12-10 10:00:00', 'Asia/Jakarta'));
    app(ReplyFromReporter::class)->handle($ticket->fresh(), 'Pelapor membalas.');
    $originalDeadline = $ticket->fresh()->sla_deadline_at->toIso8601String();

    // Lewat batas -> keterlambatan tercatat untuk picA.
    Carbon::setTestNow(Carbon::parse('2026-12-12 10:05:00', 'Asia/Jakarta'));
    $this->artisan('tickets:auto-close')->assertSuccessful();

    // Admin ganti PIC ke picB.
    app(TicketAssignmentService::class)->reassign($ticket->fresh(), $this->picB, $this->admin, 'Alihkan PIC');

    $afterReassign = $ticket->fresh();
    expect($afterReassign->assigned_to)->toBe($this->picB->id)
        ->and($afterReassign->sla_deadline_at?->toIso8601String())->toBe($originalDeadline)
        ->and(TicketSlaBreach::where('ticket_id', $ticket->id)->value('pic_user_id'))->toBe($this->picA->id);

    Carbon::setTestNow();
});

test('batas hari 0 menonaktifkan hitung mundur untuk kedua arah', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-10 09:00:00', 'Asia/Jakarta'));
    Setting::set('auto_close_aspirasi_days', '0');

    $ticket = makeSlaTicket('aspirasi', 'respon_awal', '04', $this->picA->id);
    $ticket->responses()->create([
        'user_id' => $this->picA->id,
        'type' => 'respon_awal',
        'message' => 'Balasan saat batas 0.',
        'sent_at' => now(),
    ]);
    expect($ticket->fresh()->sla_deadline_at)->toBeNull()
        ->and($ticket->fresh()->sla_waiting_for)->toBeNull();

    app(ReplyFromReporter::class)->handle($ticket->fresh(), 'Balasan pelapor saat batas 0.');
    expect($ticket->fresh()->sla_deadline_at)->toBeNull()
        ->and($ticket->fresh()->sla_waiting_for)->toBeNull();

    Carbon::setTestNow();
});

test('backfill data lama tidak menghukum operator secara surut dan memberi batas baru dari waktu fitur aktif', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-17 10:00:00', 'Asia/Jakarta'));
    Setting::set('sla_breach_tracking_started_at', '2026-12-17T10:00:00+07:00');

    // Tiket lama yang pelapornya sudah membalas 10 hari lalu (sebelum fitur aktif).
    $oldWaitingOp = makeSlaTicket('aspirasi', 'respon_awal', '05', $this->picA->id);
    DB::table('tickets')->where('id', $oldWaitingOp->id)->update([
        'last_staff_response_at' => Carbon::parse('2026-12-05 09:00:00', 'Asia/Jakarta'),
        'sla_deadline_at' => null,
        'sla_waiting_for' => null,
    ]);
    DB::table('ticket_responses')->insert([
        'ticket_id' => $oldWaitingOp->id,
        'user_id' => null,
        'type' => 'balasan_pelapor',
        'is_internal' => false,
        'is_system' => false,
        'message' => 'Balasan pelapor lama.',
        'sent_at' => Carbon::parse('2026-12-07 09:00:00', 'Asia/Jakarta'),
        'created_at' => Carbon::parse('2026-12-07 09:00:00', 'Asia/Jakarta'),
        'updated_at' => Carbon::parse('2026-12-07 09:00:00', 'Asia/Jakarta'),
    ]);

    $this->artisan('tickets:backfill-sla-expiry --dry-run')->assertSuccessful();
    expect($oldWaitingOp->fresh()->sla_deadline_at)->toBeNull();

    $this->artisan('tickets:backfill-sla-expiry')->assertSuccessful();
    $fresh = $oldWaitingOp->fresh();
    expect($fresh->sla_waiting_for)->toBe(AutoCloseTickets::WAITING_FOR_OPERATOR)
        ->and($fresh->sla_deadline_at?->timezone('Asia/Jakarta')->format('Y-m-d H:i:s'))->toBe('2026-12-19 10:00:00')
        ->and($fresh->is_expired)->toBeFalse();

    Carbon::setTestNow();
});
