<?php

use App\Enums\DutyStatus;
use App\Enums\UserRole;
use App\Models\AuthLog;
use App\Models\DutySchedule;
use App\Models\DutyScheduleOverride;
use App\Models\User;
use App\Support\AuthLogger;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use PhpOffice\PhpSpreadsheet\IOFactory;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->admin = User::factory()->create([
        'name' => 'Admin Utama',
        'email' => 'admin@bps.go.id',
        'password' => Hash::make('Rahasia123!'),
        'role' => UserRole::Admin,
        'is_active' => true,
    ]);
    $this->operator = User::factory()->create([
        'name' => 'Operator Satu',
        'email' => 'operator@bps.go.id',
        'password' => Hash::make('Rahasia123!'),
        'role' => UserRole::Operator,
        'is_active' => true,
    ]);
    $this->operatorTim = User::factory()->create([
        'name' => 'Operator Tim',
        'email' => 'tim@bps.go.id',
        'password' => Hash::make('Rahasia123!'),
        'role' => UserRole::OperatorTim,
        'is_active' => true,
    ]);
});

test('login berhasil semua role tercatat sekali tanpa duplikat, session_id di-hash, dan logout mengisi waktu logout', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-17 09:00:00', 'Asia/Jakarta'));

    // Login lewat form web (AuthenticateUser)
    $this->withServerVariables(['HTTP_USER_AGENT' => 'Mozilla/5.0 (Windows NT 10.0) Chrome/120.0'])
        ->post('/login', [
            'email' => 'operator@bps.go.id',
            'password' => 'Rahasia123!',
        ])
        ->assertRedirect();

    $logs = AuthLog::where('event', AuthLogger::LOGIN_SUCCESS)
        ->where('user_id', $this->operator->id)
        ->get();

    // Tepat 1 baris (tidak dobel antara AuthenticateUser & listener Login).
    expect($logs)->toHaveCount(1);
    $log = $logs->first();
    $rawSessionId = $this->operator->fresh()->current_session_id;

    expect($log->role)->toBe('operator')
        ->and($log->session_id_hash)->not->toBeNull()
        ->and($log->session_id_hash)->not->toBe($rawSessionId)
        ->and($log->session_id_hash)->toBe(AuthLogger::hashSessionId($rawSessionId))
        ->and($log->logged_in_at)->not->toBeNull()
        ->and($log->logged_out_at)->toBeNull();

    // Saat sesi masih aktif -> kolom logout tampil "Aktif".
    $resActive = $this->actingAs($this->admin)
        ->getJson(route('dashboard.admin.duty-schedules.login-logs.index', ['user_id' => $this->operator->id]))
        ->assertOk();

    expect($resActive->json('data.0.logout_display'))->toBe('Aktif')
        ->and($resActive->json('data.0.logout_state'))->toBe('active')
        ->and($resActive->json('data.0.status_label'))->toBe('Berhasil')
        ->and($resActive->json('data.0.role_label'))->toBe('Operator');

    // Logout normal -> mengisi logged_out_at pada baris yang sama (tanpa duplikasi).
    Carbon::setTestNow(Carbon::parse('2026-12-17 11:30:00', 'Asia/Jakarta'));
    $this->actingAs($this->operator)->post('/logout')->assertRedirect();

    $afterLogout = $log->fresh();
    expect($afterLogout->logged_out_at)->not->toBeNull()
        ->and($afterLogout->logout_reason)->toBe('logout');

    $resLogout = $this->actingAs($this->admin)
        ->getJson(route('dashboard.admin.duty-schedules.login-logs.index', ['user_id' => $this->operator->id]))
        ->assertOk();

    expect($resLogout->json('data.0.logout_state'))->toBe('logged_out')
        ->and($resLogout->json('data.0.logout_display'))->toContain('11.30 WIB');

    // Event Login langsung untuk role operator_tim juga tercatat.
    Event::dispatch(new Login('web', $this->operatorTim, false));
    expect(AuthLog::where('event', AuthLogger::LOGIN_SUCCESS)->where('user_id', $this->operatorTim->id)->count())->toBe(1);

    Carbon::setTestNow();
});

test('login gagal akun tak dikenal tercatat dengan user_id null dan password tidak pernah disimpan', function () {
    $secretPassword = 'PasswordSangatRahasia999!';

    $this->post('/login', [
        'email' => 'tidak.ada@contoh.id',
        'password' => $secretPassword,
    ])->assertSessionHasErrors('email');

    $failed = AuthLog::where('event', AuthLogger::LOGIN_FAILED)->first();

    expect($failed)->not->toBeNull()
        ->and($failed->user_id)->toBeNull()
        ->and($failed->role)->toBeNull()
        ->and($failed->email_masked)->toBe('t***@contoh.id')
        ->and(json_encode($failed->toArray()))->not->toContain($secretPassword);

    // Event Failed langsung dari guard juga tidak menyimpan password.
    Event::dispatch(new Failed('web', null, ['email' => 'tamu@contoh.id', 'password' => $secretPassword]));
    $allFailed = AuthLog::where('event', AuthLogger::LOGIN_FAILED)->get();
    expect($allFailed)->toHaveCount(2);
    expect(json_encode($allFailed->toArray()))->not->toContain($secretPassword);

    // Di endpoint admin, akun tak dikenal tampil dengan role "-" dan status "Gagal".
    $res = $this->actingAs($this->admin)
        ->getJson(route('dashboard.admin.duty-schedules.login-logs.index', ['user_id' => 'unknown', 'status' => 'failed']))
        ->assertOk();

    expect($res->json('meta.total'))->toBe(2)
        ->and($res->json('data.0.role_label'))->toBe('-')
        ->and($res->json('data.0.logout_display'))->toBe('-')
        ->and($res->json('data.0.status_label'))->toBe('Gagal');
});

test('sesi habis tanpa logout tampil Berakhir tanpa logout dan data lama tanpa role/logout tampil -', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-17 08:00:00', 'Asia/Jakarta'));

    // Simulasikan sesi aktif yang lalu basi dan dibersihkan oleh sessions:cleanup.
    $this->operator->forceFill([
        'current_session_id' => 'stale-session-xyz',
        'last_activity_at' => Carbon::parse('2026-12-17 08:10:00', 'Asia/Jakarta'),
    ])->saveQuietly();

    $staleLog = AuthLog::create([
        'user_id' => $this->operator->id,
        'role' => 'operator',
        'event' => AuthLogger::LOGIN_SUCCESS,
        'session_id_hash' => AuthLogger::hashSessionId('stale-session-xyz'),
        'logged_in_at' => Carbon::parse('2026-12-17 08:00:00', 'Asia/Jakarta'),
        'ip_address' => '10.0.0.1',
        'user_agent' => 'Mozilla/5.0 (Windows NT 10.0) Firefox/121.0',
    ]);

    // Data lama (tanpa role, tanpa session_id_hash, tanpa logged_out_at).
    $legacyLog = AuthLog::create([
        'user_id' => $this->admin->id,
        'role' => null,
        'event' => AuthLogger::LOGIN_SUCCESS,
        'session_id_hash' => null,
        'logged_in_at' => null,
        'logged_out_at' => null,
        'ip_address' => '127.0.0.1',
        'user_agent' => null,
    ]);

    Carbon::setTestNow(Carbon::parse('2026-12-17 10:00:00', 'Asia/Jakarta'));
    $this->artisan('sessions:cleanup')->assertSuccessful();

    expect($staleLog->fresh()->logout_reason)->toBe('expired');

    $res = $this->actingAs($this->admin)
        ->getJson(route('dashboard.admin.duty-schedules.login-logs.index'))
        ->assertOk();

    $rows = collect($res->json('data'));
    $rowStale = $rows->firstWhere('id', $staleLog->id);
    $rowLegacy = $rows->firstWhere('id', $legacyLog->id);

    expect($rowStale['logout_display'])->toBe('Berakhir tanpa logout')
        ->and($rowStale['logout_state'])->toBe('expired')
        ->and($rowLegacy['role_label'])->toBe('-')
        ->and($rowLegacy['logout_display'])->toBe('-')
        ->and($rowLegacy['logout_state'])->toBe('none');

    Carbon::setTestNow();
});

test('filter bulan (batas awal/akhir WIB), bulan kosong, pagination, dan export Excel serta PDF bekerja sesuai filter', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-20 10:00:00', 'Asia/Jakarta'));

    // 30 Nov 2026 23:55 WIB -> harus masuk November 2026, BUKAN Desember 2026.
    $novEnd = Carbon::parse('2026-11-30 23:55:00', 'Asia/Jakarta');
    // 1 Des 2026 00:05 WIB (= 30 Nov 17:05 UTC) -> harus masuk Desember 2026!
    $decStart = Carbon::parse('2026-12-01 00:05:00', 'Asia/Jakarta');
    // 15 Des 2026 14:45 WIB -> Desember 2026 (gagal).
    $decMid = Carbon::parse('2026-12-15 14:45:00', 'Asia/Jakarta');

    $logNov = AuthLog::create([
        'user_id' => $this->admin->id,
        'role' => 'admin',
        'event' => AuthLogger::LOGIN_SUCCESS,
        'session_id_hash' => AuthLogger::hashSessionId('sess-nov'),
        'logged_in_at' => $novEnd,
        'ip_address' => '192.168.1.5',
    ]);
    $logNov->forceFill(['created_at' => $novEnd])->saveQuietly();

    $logDec1 = AuthLog::create([
        'user_id' => $this->admin->id,
        'role' => 'admin',
        'event' => AuthLogger::LOGIN_SUCCESS,
        'session_id_hash' => AuthLogger::hashSessionId('sess-dec-1'),
        'logged_in_at' => $decStart,
        'logged_out_at' => $decStart->copy()->addHour(),
        'logout_reason' => 'logout',
        'ip_address' => '192.168.1.10',
        'user_agent' => 'Mozilla/5.0 (Windows NT 10.0) Chrome/120.0',
    ]);
    $logDec1->forceFill(['created_at' => $decStart])->saveQuietly();

    $logDec2 = AuthLog::create([
        'user_id' => $this->operator->id,
        'role' => 'operator',
        'event' => AuthLogger::LOGIN_FAILED,
        'email_masked' => 'o***@bps.go.id',
        'ip_address' => '192.168.1.20',
        'user_agent' => 'Mozilla/5.0 (Linux; Android 14) Chrome/120.0',
    ]);
    $logDec2->forceFill(['created_at' => $decMid])->saveQuietly();

    // Bulan Desember 2026 -> 2 baris (terbaru di atas: logDec2 lalu logDec1; logNov tidak ikut).
    $decRes = $this->actingAs($this->admin)
        ->getJson(route('dashboard.admin.duty-schedules.login-logs.index', [
            'log_month' => '2026-12',
            'per_page' => 5,
        ]))
        ->assertOk();

    expect($decRes->json('meta.total'))->toBe(2)
        ->and($decRes->json('filters.month_label'))->toBe('Desember 2026')
        ->and($decRes->json('data.0.id'))->toBe($logDec2->id)
        ->and($decRes->json('data.1.id'))->toBe($logDec1->id)
        ->and($decRes->json('data.1.login_time_wib'))->toBe('00.05 WIB');

    // Bulan November 2026 -> hanya logNov.
    $novRes = $this->actingAs($this->admin)
        ->getJson(route('dashboard.admin.duty-schedules.login-logs.index', ['log_month' => '2026-11']))
        ->assertOk();
    expect($novRes->json('meta.total'))->toBe(1)
        ->and($novRes->json('data.0.id'))->toBe($logNov->id);

    // Bulan kosong -> 0 baris.
    $emptyRes = $this->actingAs($this->admin)
        ->getJson(route('dashboard.admin.duty-schedules.login-logs.index', ['log_month' => '2025-01']))
        ->assertOk();
    expect($emptyRes->json('meta.total'))->toBe(0)
        ->and($emptyRes->json('data'))->toBe([])
        ->and($emptyRes->json('filters.month_label'))->toBe('Januari 2025');

    // Bulan mendatang (2027-05) -> fallback ke bulan berjalan (2026-12).
    $futureRes = $this->actingAs($this->admin)
        ->getJson(route('dashboard.admin.duty-schedules.login-logs.index', ['log_month' => '2027-05']))
        ->assertOk();
    expect($futureRes->json('filters.log_month'))->toBe('2026-12');

    // Export Excel dengan filter bulan 2026-12 + user admin
    $excelRes = $this->actingAs($this->admin)
        ->get(route('dashboard.admin.duty-schedules.login-logs.excel', [
            'log_month' => '2026-12',
            'user_id' => $this->admin->id,
        ]))
        ->assertOk();

    expect($excelRes->headers->get('Content-Type'))->toContain('spreadsheetml.sheet');

    $tmp = tempnam(sys_get_temp_dir(), 'authlog_');
    file_put_contents($tmp, $excelRes->getContent());
    $sheet = IOFactory::load($tmp)->getActiveSheet();
    expect($sheet->getCell('B5')->getValue())->toBe('Admin Utama')
        ->and($sheet->getCell('E5')->getValue())->toBe('00.05 WIB')
        ->and($sheet->getCell('B6')->getValue())->toBeNull();
    @unlink($tmp);

    // Export PDF dengan filter yang sama
    $this->actingAs($this->admin)
        ->get(route('dashboard.admin.duty-schedules.login-logs.pdf', [
            'log_month' => '2026-12',
            'user_id' => $this->admin->id,
        ]))
        ->assertOk()
        ->assertSee('Admin Utama')
        ->assertSee('00.05 WIB')
        ->assertDontSee('Operator Satu');

    Carbon::setTestNow();
});

test('status piket dan keterlambatan operator akurat termasuk saat penggantian darurat dibuat setelah login', function () {
    // Kamis 17 Des 2026 (jam piket 07:30, toleransi 10 menit).
    Carbon::setTestNow(Carbon::parse('2026-12-17 16:00:00', 'Asia/Jakarta'));

    // Skenario bug nyata: operator login pukul 15:20 WIB, lalu override darurat dibuat pukul 15:32 WIB.
    $lateLoginAt = Carbon::parse('2026-12-17 15:20:00', 'Asia/Jakarta');
    $lateLog = AuthLog::create([
        'user_id' => $this->operator->id,
        'role' => 'operator',
        'event' => AuthLogger::LOGIN_SUCCESS,
        'session_id_hash' => AuthLogger::hashSessionId('sess-late'),
        'logged_in_at' => $lateLoginAt,
        'ip_address' => '127.0.0.1',
    ]);
    $lateLog->forceFill(['created_at' => $lateLoginAt])->saveQuietly();

    DutyScheduleOverride::create([
        'date' => '2026-12-17',
        'replacement_user_id' => $this->operator->id,
        'created_by' => $this->admin->id,
        'reason' => 'Penggantian darurat',
    ]);

    // Skenario tepat waktu: operator login pukul 07:35 WIB pada 16 Des 2026 (dalam toleransi 10 menit).
    $onTimeAt = Carbon::parse('2026-12-16 07:35:00', 'Asia/Jakarta');
    $onTimeLog = AuthLog::create([
        'user_id' => $this->operator->id,
        'role' => 'operator',
        'event' => AuthLogger::LOGIN_SUCCESS,
        'session_id_hash' => AuthLogger::hashSessionId('sess-ontime'),
        'logged_in_at' => $onTimeAt,
        'ip_address' => '127.0.0.1',
    ]);
    $onTimeLog->forceFill(['created_at' => $onTimeAt])->saveQuietly();

    DutySchedule::withoutLockGuard(function (): void {
        DutySchedule::create([
            'date' => '2026-12-16',
            'user_id' => $this->operator->id,
            'status' => DutyStatus::Active,
        ]);
    });

    $res = $this->actingAs($this->admin)
        ->getJson(route('dashboard.admin.duty-schedules.login-logs.index', [
            'log_month' => '2026-12',
            'user_id' => $this->operator->id,
        ]))
        ->assertOk();

    $rows = collect($res->json('data'));
    $rowLate = $rows->firstWhere('id', $lateLog->id);
    $rowOnTime = $rows->firstWhere('id', $onTimeLog->id);

    // 07:30 -> 15:20 = 470 menit (> 10 menit toleransi).
    expect($rowLate['is_on_duty'])->toBeTrue()
        ->and($rowLate['duty_status_label'])->toBe('Bertugas')
        ->and($rowLate['late_minutes'])->toBe(470)
        ->and($rowLate['is_late'])->toBeTrue()
        ->and($rowLate['lateness_label'])->toBe('Terlambat 470 menit');

    // 07:30 -> 07:35 = 5 menit (<= 10 menit toleransi).
    expect($rowOnTime['is_on_duty'])->toBeTrue()
        ->and($rowOnTime['duty_status_label'])->toBe('Bertugas')
        ->and($rowOnTime['late_minutes'])->toBe(5)
        ->and($rowOnTime['is_late'])->toBeFalse()
        ->and($rowOnTime['lateness_label'])->toBe('Tepat waktu');

    Carbon::setTestNow();
});

test('akses non-admin ke endpoint log login dan export ditolak di backend', function () {
    foreach ([$this->operator, $this->operatorTim] as $nonAdmin) {
        $this->actingAs($nonAdmin)
            ->getJson(route('dashboard.admin.duty-schedules.login-logs.index'))
            ->assertForbidden();

        $this->actingAs($nonAdmin)
            ->get(route('dashboard.admin.duty-schedules.login-logs.excel'))
            ->assertForbidden();

        $this->actingAs($nonAdmin)
            ->get(route('dashboard.admin.duty-schedules.login-logs.pdf'))
            ->assertForbidden();
    }

    // Guest ditolak (401/403).
    $guestStatus = $this->getJson(route('dashboard.admin.duty-schedules.login-logs.index'))->getStatusCode();
    expect($guestStatus)->toBeIn([401, 403]);
});

test('pratinjau PDF memuat semua baris lintas halaman sesuai filter tanpa auto-print, dan login/logout Administrator terisi Role serta Waktu Logout', function () {
    // 1. Login & logout Administrator via HTTP -> role & waktu logout terisi.
    Carbon::setTestNow(Carbon::parse('2026-12-17 09:00:00', 'Asia/Jakarta'));
    $this->post('/login', [
        'email' => 'admin@bps.go.id',
        'password' => 'Rahasia123!',
    ])->assertRedirect();

    Carbon::setTestNow(Carbon::parse('2026-12-17 09:45:00', 'Asia/Jakarta'));
    $this->actingAs($this->admin)->post('/logout')->assertRedirect();

    $adminRes = $this->actingAs($this->admin)
        ->getJson(route('dashboard.admin.duty-schedules.login-logs.index', [
            'log_month' => '2026-12',
            'user_id' => $this->admin->id,
        ]))
        ->assertOk();

    expect($adminRes->json('data.0.role_label'))->toBe('Administrator')
        ->and($adminRes->json('data.0.logout_state'))->toBe('logged_out')
        ->and($adminRes->json('data.0.logout_display'))->toContain('09.45 WIB');

    // 2. Buat 19 log tambahan (total 20 di Desember 2026, melebihi 1 halaman per_page=15).
    for ($i = 1; $i <= 19; $i++) {
        $at = Carbon::parse('2026-12-10 08:00:00', 'Asia/Jakarta')->addMinutes($i);
        $entry = AuthLog::create([
            'user_id' => $this->operator->id,
            'role' => 'operator',
            'event' => AuthLogger::LOGIN_SUCCESS,
            'session_id_hash' => AuthLogger::hashSessionId("sess-pdf-{$i}"),
            'logged_in_at' => $at,
            'logged_out_at' => $at->copy()->addMinutes(30),
            'logout_reason' => 'logout',
            'ip_address' => "10.0.0.{$i}",
        ]);
        $entry->forceFill(['created_at' => $at])->saveQuietly();
    }

    // Tabel halaman 1 hanya memuat 15 baris (total 20, 2 halaman).
    $paged = $this->actingAs($this->admin)
        ->getJson(route('dashboard.admin.duty-schedules.login-logs.index', ['log_month' => '2026-12', 'per_page' => 15]))
        ->assertOk();
    expect($paged->json('meta.total'))->toBe(20)
        ->and($paged->json('meta.last_page'))->toBe(2)
        ->and($paged->json('data'))->toHaveCount(15);

    // Pratinjau PDF memuat SEMUA 20 baris (bukan hanya 15 baris halaman aktif),
    // tanpa auto-print script dan tanpa tombol print-bar di dalam iframe.
    $this->actingAs($this->admin)
        ->get(route('dashboard.admin.duty-schedules.login-logs.pdf', ['log_month' => '2026-12']))
        ->assertOk()
        ->assertSee('LAPORAN LOG LOGIN PENGGUNA APLIKASI MELATI')
        ->assertSee('Total data: 20 baris.')
        ->assertSee('Administrator')
        ->assertSee('09.45 WIB')
        ->assertDontSee('window.print()');

    // Pratinjau PDF dengan filter user_id=operator hanya memuat 19 baris milik operator.
    $this->actingAs($this->admin)
        ->get(route('dashboard.admin.duty-schedules.login-logs.pdf', [
            'log_month' => '2026-12',
            'user_id' => $this->operator->id,
        ]))
        ->assertOk()
        ->assertSee('Total data: 19 baris.')
        ->assertDontSee('Admin Utama');

    Carbon::setTestNow();
});
