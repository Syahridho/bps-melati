<?php

use App\Enums\DutyStatus;
use App\Enums\EmailStatus;
use App\Enums\SocialReplyStatus;
use App\Models\Channel;
use App\Models\DutySchedule;
use App\Models\SocialReplyDelivery;
use App\Models\Ticket;
use App\Models\TicketResponse;
use App\Models\User;
use App\Services\ReplyDeliveryPolicy;
use App\Support\DutyCache;
use App\Support\TicketResponsePayload;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-12-08 10:00:00', 'Asia/Jakarta'));
    DutyCache::forgetToday();
});

afterEach(function () {
    Carbon::setTestNow();
});

function createIncomingTicketForFilterTest(?User $pic = null): Ticket
{
    $channel = Channel::query()->firstOrCreate(
        ['slug' => 'website'],
        ['name' => 'Website', 'is_active' => true]
    );

    return Ticket::create([
        'ticket_number' => 'P-1400/122026/HM38',
        'period' => '2026-12',
        'sequence' => 38,
        'classification' => 'pengaduan',
        'title' => 'Laporan HM38',
        'channel_id' => $channel->id,
        'reporter_name' => 'Pelapor Uji',
        'content' => 'Isi pengaduan uji coba.',
        'access_code' => 'HM38CODE',
        'status' => 'baru',
        'assigned_to' => $pic?->id,
        'assignment_mode' => 'free',
        'source_app' => 'web',
    ]);
}

it('sets can.filter_delivery true only for operators scheduled on duty today (including non-PIC) and false for unscheduled, admin, operator_tim, and other days', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $operatorTim = User::factory()->create(['role' => 'operator_tim']);
    $onDutyOp = User::factory()->create(['role' => 'operator', 'is_active' => true]);
    $offDutyPic = User::factory()->create(['role' => 'operator', 'is_active' => true]);

    DutySchedule::withoutLockGuard(function () use ($admin, $onDutyOp, $offDutyPic): void {
        // Kemarin & besok milik $offDutyPic, hari ini milik $onDutyOp.
        DutySchedule::create(['date' => '2026-12-07', 'user_id' => $offDutyPic->id, 'assigned_by' => $admin->id, 'status' => DutyStatus::Active]);
        DutySchedule::create(['date' => '2026-12-08', 'user_id' => $onDutyOp->id, 'assigned_by' => $admin->id, 'status' => DutyStatus::Active]);
        DutySchedule::create(['date' => '2026-12-09', 'user_id' => $offDutyPic->id, 'assigned_by' => $admin->id, 'status' => DutyStatus::Active]);
    });

    $ticket = createIncomingTicketForFilterTest($offDutyPic);

    // Operator bertugas hari ini (walau bukan PIC) -> true.
    $this->actingAs($onDutyOp)
        ->get(route('dashboard.operator.incoming-reports.show', ['ticketNumber' => $ticket->ticket_number]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('can.filter_delivery', true));

    // Operator PIC yang TIDAK bertugas hari ini (hanya kemarin/besok) -> false.
    $this->actingAs($offDutyPic)
        ->get(route('dashboard.operator.incoming-reports.show', ['ticketNumber' => $ticket->ticket_number]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('can.filter_delivery', false));

    // Admin -> false.
    $this->actingAs($admin)
        ->get(route('dashboard.admin.incoming-reports.show', ['ticketNumber' => $ticket->ticket_number]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('can.filter_delivery', false));

    // Operator Tim -> tidak punya akses Laporan Masuk (403) dan bukan petugas jadwal hari ini.
    $this->actingAs($operatorTim)
        ->get(route('dashboard.operator.incoming-reports.show', ['ticketNumber' => $ticket->ticket_number]))
        ->assertForbidden();
    expect(app(ReplyDeliveryPolicy::class)->isOnDutyToday($operatorTim))->toBeFalse();
});

it('updates can.filter_delivery accurately across midnight WIB boundary', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $op8 = User::factory()->create(['role' => 'operator', 'is_active' => true]);
    $op9 = User::factory()->create(['role' => 'operator', 'is_active' => true]);

    DutySchedule::withoutLockGuard(function () use ($admin, $op8, $op9): void {
        DutySchedule::create(['date' => '2026-12-08', 'user_id' => $op8->id, 'assigned_by' => $admin->id, 'status' => DutyStatus::Active]);
        DutySchedule::create(['date' => '2026-12-09', 'user_id' => $op9->id, 'assigned_by' => $admin->id, 'status' => DutyStatus::Active]);
    });

    $ticket = createIncomingTicketForFilterTest($op8);

    // 23:59:59 WIB 8 Des -> op8 true, op9 false.
    Carbon::setTestNow(Carbon::parse('2026-12-08 23:59:59', 'Asia/Jakarta'));
    DutyCache::forgetToday('2026-12-08');

    $this->actingAs($op8)
        ->get(route('dashboard.operator.incoming-reports.show', ['ticketNumber' => $ticket->ticket_number]))
        ->assertInertia(fn (Assert $page) => $page->where('can.filter_delivery', true));

    $this->actingAs($op9)
        ->get(route('dashboard.operator.incoming-reports.show', ['ticketNumber' => $ticket->ticket_number]))
        ->assertInertia(fn (Assert $page) => $page->where('can.filter_delivery', false));

    // 00:00:01 WIB 9 Des -> op8 false, op9 true.
    Carbon::setTestNow(Carbon::parse('2026-12-09 00:00:01', 'Asia/Jakarta'));
    DutyCache::forgetToday('2026-12-09');

    $this->actingAs($op8)
        ->get(route('dashboard.operator.incoming-reports.show', ['ticketNumber' => $ticket->ticket_number]))
        ->assertInertia(fn (Assert $page) => $page->where('can.filter_delivery', false));

    $this->actingAs($op9)
        ->get(route('dashboard.operator.incoming-reports.show', ['ticketNumber' => $ticket->ticket_number]))
        ->assertInertia(fn (Assert $page) => $page->where('can.filter_delivery', true));
});

it('maps delivery_state accurately for all response types and delivery statuses', function () {
    $staff = User::factory()->create(['role' => 'operator', 'is_active' => true]);
    $ticket = createIncomingTicketForFilterTest($staff);

    // 1. Catatan internal belum dikirim -> pending.
    $internalPending = TicketResponse::create([
        'ticket_id' => $ticket->id,
        'user_id' => $staff->id,
        'type' => 'respon_substantif',
        'is_internal' => true,
        'message' => 'Ringkasan AI internal.',
        'email_status' => EmailStatus::Skipped,
    ]);
    expect(TicketResponsePayload::deliveryState($internalPending))->toBe('pending');

    // 2. Catatan internal yang sudah dikirim ke pelapor -> sent.
    $internalDeliveredSource = TicketResponse::create([
        'ticket_id' => $ticket->id,
        'user_id' => $staff->id,
        'type' => 'respon_substantif',
        'is_internal' => true,
        'message' => 'Catatan awal.',
        'email_status' => EmailStatus::Skipped,
    ]);
    TicketResponse::create([
        'ticket_id' => $ticket->id,
        'source_response_id' => $internalDeliveredSource->id,
        'user_id' => $staff->id,
        'type' => 'respon_substantif',
        'is_internal' => false,
        'message' => 'Dikirim ke pelapor.',
        'email_status' => EmailStatus::Sent,
        'sent_at' => now(),
    ]);
    expect(TicketResponsePayload::deliveryState($internalDeliveredSource))->toBe('sent');

    // 3. Social delivery: pending, stuck, failed -> pending; sent -> sent.
    foreach ([
        ['status' => SocialReplyStatus::Pending, 'queued_at' => now(), 'expected' => 'pending'],
        ['status' => SocialReplyStatus::Pending, 'queued_at' => now()->subMinutes(5), 'expected' => 'pending'], // stuck
        ['status' => SocialReplyStatus::Failed, 'queued_at' => now(), 'expected' => 'pending'],
        ['status' => SocialReplyStatus::Sent, 'queued_at' => now(), 'expected' => 'sent'],
    ] as $case) {
        $resp = TicketResponse::create([
            'ticket_id' => $ticket->id,
            'user_id' => $staff->id,
            'type' => 'respon_substantif',
            'is_internal' => false,
            'message' => 'Balasan sosial.',
            'email_status' => EmailStatus::Skipped,
        ]);
        SocialReplyDelivery::create([
            'ticket_response_id' => $resp->id,
            'platform' => 'instagram',
            'target_external_id' => 'c_1',
            'status' => $case['status'],
            'queued_at' => $case['queued_at'],
        ]);
        expect(TicketResponsePayload::deliveryState($resp))->toBe($case['expected']);
    }

    // 4. Email status: failed / pending -> pending; sent -> sent.
    $emailFailed = TicketResponse::create([
        'ticket_id' => $ticket->id,
        'user_id' => $staff->id,
        'type' => 'respon_substantif',
        'is_internal' => false,
        'message' => 'Balasan email gagal.',
        'email_status' => EmailStatus::Failed,
    ]);
    expect(TicketResponsePayload::deliveryState($emailFailed))->toBe('pending');

    $emailSent = TicketResponse::create([
        'ticket_id' => $ticket->id,
        'user_id' => $staff->id,
        'type' => 'respon_substantif',
        'is_internal' => false,
        'message' => 'Balasan email terkirim.',
        'email_status' => EmailStatus::Sent,
        'sent_at' => now(),
    ]);
    expect(TicketResponsePayload::deliveryState($emailSent))->toBe('sent');

    // 5. Balasan pelapor & sistem -> sent.
    $reporterReply = TicketResponse::create([
        'ticket_id' => $ticket->id,
        'user_id' => null,
        'type' => 'balasan_pelapor',
        'is_internal' => false,
        'message' => 'Terima kasih.',
        'email_status' => EmailStatus::Skipped,
    ]);
    expect(TicketResponsePayload::deliveryState($reporterReply))->toBe('sent');

    $systemMsg = TicketResponse::create([
        'ticket_id' => $ticket->id,
        'user_id' => null,
        'type' => 'respon_substantif',
        'is_internal' => false,
        'is_system' => true,
        'message' => 'Ditutup otomatis.',
        'email_status' => EmailStatus::Skipped,
    ]);
    expect(TicketResponsePayload::deliveryState($systemMsg))->toBe('sent');
});
