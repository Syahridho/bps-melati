<?php

use App\Enums\AssignmentMode;
use App\Enums\DutyStatus;
use App\Enums\HolidayType;
use App\Enums\UserRole;
use App\Models\Channel;
use App\Models\DutySchedule;
use App\Models\Holiday;
use App\Models\OperatorLoginLog;
use App\Models\Setting;
use App\Models\User;
use App\Models\UserAttendance;
use App\Notifications\LaporanNotification;
use App\Services\AttendanceService;
use App\Services\TicketAssignmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;

use function Pest\Laravel\actingAs;

uses(RefreshDatabase::class);

beforeEach(function () {
    Cache::flush();
    $this->admin = User::factory()->create(['role' => UserRole::Admin, 'is_active' => true]);
    $this->operatorA = User::factory()->create(['role' => UserRole::Operator, 'name' => 'Operator Alpha', 'is_active' => true, 'is_available' => true]);
    $this->operatorB = User::factory()->create(['role' => UserRole::Operator, 'name' => 'Operator Beta', 'is_active' => true, 'is_available' => true]);
    $this->channel = Channel::firstOrCreate(['slug' => 'website'], ['name' => 'Website', 'is_active' => true]);
});

test('kunjungan halaman penuh mencatat Hadir, sedangkan polling dan partial reload diabaikan', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-17 08:30:00', 'Asia/Jakarta'));

    // 1. Partial reload Inertia tidak dihitung.
    actingAs($this->operatorA)
        ->withHeaders([
            'X-Inertia' => 'true',
            'X-Inertia-Partial-Data' => 'tickets',
            'X-Inertia-Partial-Component' => 'dashboard/operator/index',
        ])
        ->get('/dashboard/operator');

    expect(UserAttendance::where('user_id', $this->operatorA->id)->count())->toBe(0);

    // 2. Request JSON/AJAX polling tidak dihitung.
    actingAs($this->operatorA)
        ->getJson('/dashboard/operator');

    expect(UserAttendance::where('user_id', $this->operatorA->id)->count())->toBe(0);

    // 3. Kunjungan halaman penuh dihitung Hadir.
    $this->flushHeaders();
    actingAs($this->operatorA)
        ->get('/dashboard/operator')
        ->assertOk();

    $att = UserAttendance::where('user_id', $this->operatorA->id)
        ->whereDate('date', '2026-12-17')
        ->first();

    expect($att)->not->toBeNull()
        ->and($att->status)->toBe(UserAttendance::STATUS_HADIR)
        ->and($att->first_activity_at?->timezone('Asia/Jakarta')->format('H:i'))->toBe('08:30');

    Carbon::setTestNow();
});

test('matriks menampilkan H langsung saat operator sudah login hari ini, B hanya untuk tanggal On Duty hari ini/mendatang, dan OFF untuk tanggal tanpa jadwal', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-17 16:00:00', 'Asia/Jakarta'));
    Setting::set(AttendanceService::TRACKING_START_SETTING_KEY, '2026-12-14');

    DutySchedule::withoutLockGuard(function (): void {
        // 13 Des (sebelum fitur aktif): On Duty -> no_data ("Tidak ada data")
        DutySchedule::create(['date' => '2026-12-13', 'user_id' => $this->operatorA->id, 'status' => DutyStatus::Active]);
        // 14 Des: On Duty tanpa aktivitas -> Tidak Hadir
        DutySchedule::create(['date' => '2026-12-14', 'user_id' => $this->operatorA->id, 'status' => DutyStatus::Active]);
        // 15 Des: Hari libur nasional, operatorB tidak On Duty -> OFF; operatorA On Duty -> TH
        Holiday::create(['date' => '2026-12-15', 'name' => 'Libur Uji', 'type' => HolidayType::Nasional]);
        DutySchedule::create(['date' => '2026-12-15', 'user_id' => $this->operatorA->id, 'status' => DutyStatus::Active]);
        // 17 Des (hari ini): operatorA On Duty & sudah login pukul 15.20 -> harus langsung H (bukan B)!
        DutySchedule::create(['date' => '2026-12-17', 'user_id' => $this->operatorA->id, 'status' => DutyStatus::Active]);
        // 18 Des (besok): operatorA On Duty -> B; operatorB tanpa jadwal -> OFF (bukan B)!
        DutySchedule::create(['date' => '2026-12-18', 'user_id' => $this->operatorA->id, 'status' => DutyStatus::Active]);
    });

    // Simulasikan bug: operatorA tercatat login pukul 15.20 di operator_login_logs.
    OperatorLoginLog::create([
        'user_id' => $this->operatorA->id,
        'date' => '2026-12-17',
        'logged_in_at' => Carbon::parse('2026-12-17 15:20:00', 'Asia/Jakarta'),
        'is_on_duty' => true,
        'late_minutes' => 0,
    ]);

    // Jalankan attendance:mark-absent 2x (idempotent).
    $this->artisan('attendance:mark-absent')->assertSuccessful();
    $this->artisan('attendance:mark-absent')->assertSuccessful();

    $matrix = app(AttendanceService::class)->monthlyMatrix('2026-12');
    $rowA = collect($matrix['users'])->firstWhere('id', $this->operatorA->id);
    $rowB = collect($matrix['users'])->firstWhere('id', $this->operatorB->id);

    expect($rowA['cells']['2026-12-13']['display_status'])->toBe('no_data')
        ->and($rowA['cells']['2026-12-14']['display_status'])->toBe('tidak_hadir')
        ->and($rowA['cells']['2026-12-15']['display_status'])->toBe('tidak_hadir')
        ->and($rowA['cells']['2026-12-17']['display_status'])->toBe('hadir')
        ->and($rowA['cells']['2026-12-17']['first_activity_time'])->toBe('15:20')
        ->and($rowA['summary']['hadir'])->toBe(1)
        ->and($rowA['cells']['2026-12-18']['display_status'])->toBe('belum')
        // Tanggal tanpa jadwal (baik hari ini maupun besok) harus OFF, bukan B!
        ->and($rowB['cells']['2026-12-15']['display_status'])->toBe('off')
        ->and($rowB['cells']['2026-12-17']['display_status'])->toBe('off')
        ->and($rowB['cells']['2026-12-18']['display_status'])->toBe('off');

    Carbon::setTestNow();
});

test('admin dapat mengubah status Off Duty dan mengembalikan ke On Duty pada tanggal mendatang', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-17 09:00:00', 'Asia/Jakarta'));
    $futureWorkday = '2026-12-21'; // Senin

    // Set On Duty
    actingAs($this->admin)
        ->postJson(route('dashboard.admin.duty-schedules.set-on-duty'), [
            'user_id' => $this->operatorA->id,
            'date' => $futureWorkday,
        ])
        ->assertOk();

    expect(DutySchedule::whereDate('date', $futureWorkday)->where('user_id', $this->operatorA->id)->exists())->toBeTrue();

    // Set Off Duty -> menghapus jadwal On Duty dan menandai Off Duty
    actingAs($this->admin)
        ->postJson(route('dashboard.admin.duty-schedules.off-days.store'), [
            'user_id' => $this->operatorA->id,
            'date' => $futureWorkday,
            'note' => 'Off Duty uji',
        ])
        ->assertCreated();

    expect(DutySchedule::whereDate('date', $futureWorkday)->where('user_id', $this->operatorA->id)->exists())->toBeFalse();

    // Kembalikan ke On Duty
    actingAs($this->admin)
        ->postJson(route('dashboard.admin.duty-schedules.set-on-duty'), [
            'user_id' => $this->operatorA->id,
            'date' => $futureWorkday,
        ])
        ->assertOk();

    expect(DutySchedule::whereDate('date', $futureWorkday)->where('user_id', $this->operatorA->id)->exists())->toBeTrue();

    Carbon::setTestNow();
});

test('round robin hanya memilih operator yang On Duty hari ini dan memberi notifikasi admin bila tidak ada', function () {
    Notification::fake();
    Carbon::setTestNow(Carbon::parse('2026-12-17 09:00:00', 'Asia/Jakarta'));
    Setting::set('assignment_mode', AssignmentMode::RoundRobin->value);

    $service = app(TicketAssignmentService::class);

    // Tidak ada yang On Duty hari ini -> tiket tanpa PIC + admin dinotifikasi.
    $ticket1 = $service->createTicket([
        'ticket_number' => 'L-1400/122026/RR01',
        'period' => '2026-12',
        'sequence' => 501,
        'classification' => 'pengaduan',
        'title' => 'Uji RR tanpa On Duty',
        'channel_id' => $this->channel->id,
        'content' => 'Isi laporan uji RR.',
        'status' => 'baru',
        'source_app' => 'web',
    ]);

    expect($ticket1->assigned_to)->toBeNull();
    Notification::assertSentTo($this->admin, LaporanNotification::class);

    // Operator B dijadwalkan On Duty hari ini -> tiket jatuh ke Operator B.
    DutySchedule::withoutLockGuard(function (): void {
        DutySchedule::create(['date' => '2026-12-17', 'user_id' => $this->operatorB->id, 'status' => DutyStatus::Active]);
    });

    $ticket2 = $service->createTicket([
        'ticket_number' => 'L-1400/122026/RR02',
        'period' => '2026-12',
        'sequence' => 502,
        'classification' => 'pengaduan',
        'title' => 'Uji RR hanya On Duty',
        'channel_id' => $this->channel->id,
        'content' => 'Isi laporan uji RR On Duty.',
        'status' => 'baru',
        'source_app' => 'web',
    ]);

    expect($ticket2->assigned_to)->toBe($this->operatorB->id);

    Carbon::setTestNow();
});

test('endpoint matriks kehadiran, set On/Off Duty hanya untuk admin dan route pengajuan cuti sudah dihapus', function () {
    actingAs($this->operatorA)
        ->getJson(route('dashboard.admin.duty-schedules.attendance-matrix', ['month' => '2026-12']))
        ->assertForbidden();

    actingAs($this->operatorA)
        ->postJson(route('dashboard.admin.duty-schedules.set-on-duty'), [
            'user_id' => $this->operatorA->id,
            'date' => '2026-12-22',
        ])
        ->assertForbidden();

    actingAs($this->operatorA)
        ->postJson('/dashboard/operator/leave-requests', [])
        ->assertNotFound();

    actingAs($this->admin)
        ->getJson(route('dashboard.admin.duty-schedules.attendance-matrix', ['month' => '2026-12']))
        ->assertOk()
        ->assertJsonStructure(['month', 'month_label', 'tracking_started_at', 'days', 'users']);
});

test('matriks kehadiran mendukung bulan mendatang 2027 (B untuk On Duty, OFF lainnya, tidak ada TH) serta Set On/Off Duty berfungsi', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-17 10:00:00', 'Asia/Jakarta'));

    // Set On Duty pada Senin 4 Januari 2027 lewat endpoint admin.
    actingAs($this->admin)
        ->postJson(route('dashboard.admin.duty-schedules.set-on-duty'), [
            'user_id' => $this->operatorA->id,
            'date' => '2027-01-04',
        ])
        ->assertOk();

    $res = actingAs($this->admin)
        ->getJson(route('dashboard.admin.duty-schedules.attendance-matrix', ['month' => '2027-01']))
        ->assertOk();

    $rowA = collect($res->json('users'))->firstWhere('id', $this->operatorA->id);

    expect($res->json('month'))->toBe('2027-01')
        ->and($rowA['summary']['tidak_hadir'])->toBe(0)
        ->and($rowA['cells']['2027-01-04']['schedule'])->toBe('on_duty')
        ->and($rowA['cells']['2027-01-04']['display_status'])->toBe('belum')
        ->and($rowA['cells']['2027-01-05']['schedule'])->toBe('off_duty')
        ->and($rowA['cells']['2027-01-05']['display_status'])->toBe('off');

    // Set Off Duty pada 4 Januari 2027 menghapus jadwal On Duty dan mengubah sel menjadi off.
    actingAs($this->admin)
        ->postJson(route('dashboard.admin.duty-schedules.off-days.store'), [
            'user_id' => $this->operatorA->id,
            'date' => '2027-01-04',
        ])
        ->assertCreated();

    $resAfter = actingAs($this->admin)
        ->getJson(route('dashboard.admin.duty-schedules.attendance-matrix', ['month' => '2027-01']))
        ->assertOk();

    $rowAAfter = collect($resAfter->json('users'))->firstWhere('id', $this->operatorA->id);
    expect($rowAAfter['cells']['2027-01-04']['schedule'])->toBe('off_duty')
        ->and($rowAAfter['cells']['2027-01-04']['display_status'])->toBe('off');

    Carbon::setTestNow();
});

test('matriks dan detail user mengirim data hari libur (Des 2026 & Jan 2027) serta penanda akhir pekan', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-17 10:00:00', 'Asia/Jakarta'));

    Holiday::create(['date' => '2026-12-25', 'name' => 'Hari Raya Natal', 'type' => HolidayType::Nasional]);
    Holiday::create(['date' => '2027-01-01', 'name' => 'Tahun Baru 2027 Masehi', 'type' => HolidayType::Nasional]);

    $decRes = actingAs($this->admin)
        ->getJson(route('dashboard.admin.duty-schedules.attendance-matrix', ['month' => '2026-12']))
        ->assertOk();

    $dec25 = collect($decRes->json('days'))->firstWhere('date', '2026-12-25');
    $dec26 = collect($decRes->json('days'))->firstWhere('date', '2026-12-26'); // Sabtu

    expect($dec25['is_holiday'])->toBeTrue()
        ->and($dec25['holiday_name'])->toBe('Hari Raya Natal')
        ->and($dec26['is_weekend'])->toBeTrue()
        ->and($dec26['is_holiday'])->toBeFalse();

    $janDetail = actingAs($this->admin)
        ->getJson(route('dashboard.admin.duty-schedules.attendance-user-detail', ['user' => $this->operatorA->id, 'month' => '2027-01']))
        ->assertOk();

    $jan01 = collect($janDetail->json('rows'))->firstWhere('date', '2027-01-01');
    $jan02 = collect($janDetail->json('rows'))->firstWhere('date', '2027-01-02'); // Sabtu

    expect($jan01['is_holiday'])->toBeTrue()
        ->and($jan01['holiday_name'])->toBe('Tahun Baru 2027 Masehi')
        ->and($jan02['is_weekend'])->toBeTrue();

    Carbon::setTestNow();
});
