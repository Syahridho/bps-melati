<?php

use App\Actions\ReplyToTicket;
use App\Enums\DutyStatus;
use App\Enums\UserRole;
use App\Models\Channel;
use App\Models\DutySchedule;
use App\Models\Ticket;
use App\Models\TicketSlaBreach;
use App\Models\User;
use App\Support\LaporanCache;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-12-17 10:00:00', 'Asia/Jakarta'));
    LaporanCache::invalidate('incoming-reports');
    LaporanCache::invalidate('completed-reports');
    LaporanCache::invalidate('my-reports');

    $this->admin = User::factory()->create(['role' => UserRole::Admin, 'is_active' => true]);
    $this->operatorA = User::factory()->create(['role' => UserRole::Operator, 'is_active' => true]);
    $this->operatorB = User::factory()->create(['role' => UserRole::Operator, 'is_active' => true]);
    $this->operatorTim = User::factory()->create(['role' => UserRole::OperatorTim, 'is_active' => true]);

    $this->webChannel = Channel::firstOrCreate(['slug' => 'website'], ['name' => 'Website', 'is_active' => true, 'sort_order' => 1]);
    $this->igChannel = Channel::firstOrCreate(['slug' => 'instagram'], ['name' => 'Instagram', 'is_active' => true, 'sort_order' => 2]);
});

afterEach(function () {
    Carbon::setTestNow();
});

function makeFilterTestTicket(array $overrides = []): Ticket
{
    return Ticket::create(array_merge([
        'ticket_number' => 'I-1400/122026/KD'.random_int(10, 99),
        'period' => '2026-12',
        'sequence' => random_int(1000, 999999),
        'classification' => 'permintaan_informasi',
        'title' => 'Laporan uji filter kedaluwarsa',
        'channel_id' => test()->webChannel->id,
        'content' => 'Isi laporan uji.',
        'status' => 'respon_awal',
        'source_app' => 'web',
        'is_read' => true,
        'is_expired' => false,
    ], $overrides));
}

test('Laporan Masuk: filter kedaluwarsa, gabungan search/kanal/tanggal, pagination server, dan keluar setelah dibalas', function () {
    $exp1 = makeFilterTestTicket([
        'ticket_number' => 'I-1400/122026/KD01',
        'title' => 'Inflasi Riau Kedaluwarsa Satu',
        'channel_id' => $this->webChannel->id,
        'assigned_to' => $this->operatorA->id,
        'is_expired' => true,
        'expired_at' => now()->subHour(),
    ]);
    $exp2 = makeFilterTestTicket([
        'ticket_number' => 'I-1400/122026/KD02',
        'title' => 'Inflasi Riau Kedaluwarsa Dua',
        'channel_id' => $this->igChannel->id,
        'assigned_to' => $this->operatorB->id,
        'is_expired' => true,
        'expired_at' => now()->subMinutes(30),
    ]);
    // Tiket tidak kedaluwarsa (tidak boleh muncul di tab kedaluwarsa).
    makeFilterTestTicket([
        'ticket_number' => 'I-1400/122026/KD03',
        'title' => 'Laporan Normal',
        'assigned_to' => $this->operatorA->id,
        'is_expired' => false,
    ]);

    // Tambahkan 9 tiket kedaluwarsa lagi (total 11) untuk menguji pagination server (per_page = 10, page = 2 -> 1 item).
    for ($i = 4; $i <= 12; $i++) {
        makeFilterTestTicket([
            'ticket_number' => sprintf('I-1400/122026/KD%02d', $i),
            'title' => "Laporan Kedaluwarsa {$i}",
            'channel_id' => $this->webChannel->id,
            'assigned_to' => $this->operatorA->id,
            'is_expired' => true,
            'expired_at' => now()->subHours($i),
        ]);
    }

    // 1. Tab kedaluwarsa + pagination server (per_page=10, page=2)
    $this->actingAs($this->admin)
        ->get(route('dashboard.admin.incoming-reports.index', [
            'filter' => 'kedaluwarsa',
            'per_page' => 10,
            'page' => 2,
        ]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('filters.filter', 'kedaluwarsa')
            ->where('counts.kedaluwarsa', 11)
            ->where('tickets.total', 11)
            ->where('tickets.current_page', 2)
            ->where('tickets.last_page', 2)
            ->has('tickets.data', 1)
        );

    // 2. Gabungan filter kedaluwarsa + search + kanal + tanggal
    $this->actingAs($this->admin)
        ->get(route('dashboard.admin.incoming-reports.index', [
            'filter' => 'kedaluwarsa',
            'search' => 'Inflasi',
            'channels' => [$this->igChannel->id],
            'from' => '2026-12-17',
            'to' => '2026-12-17',
        ]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('tickets.total', 1)
            ->where('tickets.data.0.id', $exp2->id)
        );

    // 3. Setelah operatorA membalas $exp1 -> $exp1 keluar dari filter kedaluwarsa!
    DutySchedule::withoutLockGuard(function (): void {
        DutySchedule::create(['date' => '2026-12-17', 'user_id' => $this->operatorA->id, 'status' => DutyStatus::Active]);
    });

    app(ReplyToTicket::class)->handle($exp1, $this->operatorA, [
        'type' => 'respon_substantif',
        'message' => 'Berikut jawaban lengkap untuk laporan Anda.',
        'send_to_social' => false,
    ]);

    LaporanCache::invalidate('incoming-reports');

    $this->actingAs($this->admin)
        ->get(route('dashboard.admin.incoming-reports.index', ['filter' => 'kedaluwarsa']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('counts.kedaluwarsa', 10)
            ->where('tickets.total', 10)
        );

    expect($exp1->fresh()->is_expired)->toBeFalse();
});

test('Laporan Saya: operator hanya melihat tiket kedaluwarsa miliknya sendiri dan non-operator ditolak', function () {
    $mine = makeFilterTestTicket([
        'ticket_number' => 'I-1400/122026/MY01',
        'assigned_to' => $this->operatorA->id,
        'is_expired' => true,
        'expired_at' => now()->subHour(),
    ]);
    // Tiket kedaluwarsa milik operator lain -> tidak boleh muncul.
    makeFilterTestTicket([
        'ticket_number' => 'I-1400/122026/MY02',
        'assigned_to' => $this->operatorB->id,
        'is_expired' => true,
        'expired_at' => now()->subHour(),
    ]);

    $this->actingAs($this->operatorA)
        ->get(route('dashboard.operator.my-reports.index', ['filter' => 'kedaluwarsa']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('counts.kedaluwarsa', 1)
            ->where('tickets.total', 1)
            ->where('tickets.data.0.id', $mine->id)
        );

    // Hak akses: admin & operator_tim ditolak di my-reports.
    $this->actingAs($this->admin)
        ->get(route('dashboard.operator.my-reports.index', ['filter' => 'kedaluwarsa']))
        ->assertForbidden();

    $this->actingAs($this->operatorTim)
        ->get(route('dashboard.operator.my-reports.index', ['filter' => 'kedaluwarsa']))
        ->assertForbidden();
});

test('Laporan Selesai: menampilkan tiket yang pernah kedaluwarsa di ticket_sla_breaches walau sudah dibalas + cek hak akses', function () {
    // Tiket selesai yang PERNAH kedaluwarsa (punya breach, tapi is_expired = false karena akhirnya dibalas).
    $everExpired = makeFilterTestTicket([
        'ticket_number' => 'I-1400/122026/SL01',
        'status' => 'selesai',
        'is_expired' => false,
        'completed_at' => now()->subHour(),
        'assigned_to' => $this->operatorA->id,
    ]);
    TicketSlaBreach::create([
        'ticket_id' => $everExpired->id,
        'pic_user_id' => $this->operatorA->id,
        'deadline_at' => now()->subDays(2),
        'expired_at' => now()->subDays(2),
        'responded_at' => now()->subDay(),
    ]);

    // Tiket selesai normal tanpa breach -> tidak boleh muncul di filter kedaluwarsa.
    makeFilterTestTicket([
        'ticket_number' => 'I-1400/122026/SL02',
        'status' => 'selesai',
        'is_expired' => false,
        'completed_at' => now()->subHour(),
        'assigned_to' => $this->operatorA->id,
    ]);

    // Admin melihat tiket pernah kedaluwarsa dengan flag has_ever_expired = true.
    $this->actingAs($this->admin)
        ->get(route('dashboard.admin.completed-reports.index', ['filter' => 'kedaluwarsa']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('counts.kedaluwarsa', 1)
            ->where('tickets.total', 1)
            ->where('tickets.data.0.id', $everExpired->id)
            ->where('tickets.data.0.has_ever_expired', true)
        );

    // Operator boleh akses route operator completed-reports, tetapi ditolak di route admin completed-reports.
    $this->actingAs($this->operatorA)
        ->get(route('dashboard.operator.completed-reports.index', ['filter' => 'kedaluwarsa']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('counts.kedaluwarsa', 1)
            ->where('tickets.data.0.id', $everExpired->id)
        );

    $this->actingAs($this->operatorA)
        ->get(route('dashboard.admin.completed-reports.index', ['filter' => 'kedaluwarsa']))
        ->assertForbidden();

    $this->actingAs($this->operatorTim)
        ->get(route('dashboard.operator.completed-reports.index', ['filter' => 'kedaluwarsa']))
        ->assertForbidden();
});

test('Input Data: filter kedaluwarsa bekerja untuk semua role (admin, operator, operator_tim) sesuai cakupan visibilitasnya', function () {
    LaporanCache::invalidate('input-data');

    // Tiket Input Data kedaluwarsa buatan admin
    $adminExpired = makeFilterTestTicket([
        'ticket_number' => 'I-1400/122026/ID01',
        'source_app' => 'admin',
        'created_by' => $this->admin->id,
        'assigned_to' => $this->admin->id,
        'is_expired' => true,
        'expired_at' => now()->subHour(),
    ]);

    // Tiket Input Data kedaluwarsa buatan operator_tim
    $timExpired = makeFilterTestTicket([
        'ticket_number' => 'I-1400/122026/ID02',
        'source_app' => 'admin',
        'created_by' => $this->operatorTim->id,
        'assigned_to' => $this->operatorTim->id,
        'is_expired' => true,
        'expired_at' => now()->subMinutes(30),
    ]);

    // Tiket Input Data normal (tidak kedaluwarsa)
    makeFilterTestTicket([
        'ticket_number' => 'I-1400/122026/ID03',
        'source_app' => 'admin',
        'created_by' => $this->operatorTim->id,
        'assigned_to' => $this->operatorTim->id,
        'is_expired' => false,
    ]);

    // 1. Admin melihat kedua tiket kedaluwarsa Input Data (total 2) + payload is_expired = true.
    $this->actingAs($this->admin)
        ->get(route('dashboard.admin.input-data.index', ['filter' => 'kedaluwarsa']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('filters.filter', 'kedaluwarsa')
            ->where('counts.kedaluwarsa', 2)
            ->where('tickets.total', 2)
            ->where('tickets.data.0.is_expired', true)
        );

    // 2. Operator melihat kedua tiket kedaluwarsa Input Data (total 2).
    $this->actingAs($this->operatorA)
        ->get(route('dashboard.operator.input-data.index', ['filter' => 'kedaluwarsa']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('filters.filter', 'kedaluwarsa')
            ->where('counts.kedaluwarsa', 2)
            ->where('tickets.total', 2)
        );

    // 3. Operator Tim hanya melihat tiket kedaluwarsa miliknya sendiri (isolasi visibleTo -> total 1).
    $this->actingAs($this->operatorTim)
        ->get(route('dashboard.operator.input-data.index', ['filter' => 'kedaluwarsa']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('filters.filter', 'kedaluwarsa')
            ->where('counts.kedaluwarsa', 1)
            ->where('tickets.total', 1)
            ->where('tickets.data.0.id', $timExpired->id)
            ->where('tickets.data.0.id', fn ($id) => $id !== $adminExpired->id)
        );
});
