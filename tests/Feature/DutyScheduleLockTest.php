<?php

use App\Enums\DutyStatus;
use App\Models\AuditLog;
use App\Models\DutySchedule;
use App\Models\DutyScheduleOverride;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

beforeEach(function () {
    // Selasa, 8 Desember 2026 pukul 10:00 WIB (hari kerja).
    Carbon::setTestNow(Carbon::parse('2026-12-08 10:00:00', 'Asia/Jakarta'));
});

afterEach(function () {
    Carbon::setTestNow();
});

it('rejects assigning, replacing, and removing duty schedules on past dates and logs locked attempt', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $op1 = User::factory()->create(['role' => 'operator', 'is_active' => true]);
    $op2 = User::factory()->create(['role' => 'operator', 'is_active' => true]);

    $yesterday = '2026-12-07'; // Senin kemarin
    $pastSchedule = DutySchedule::withoutLockGuard(fn () => DutySchedule::create([
        'date' => $yesterday,
        'user_id' => $op1->id,
        'assigned_by' => $admin->id,
        'status' => DutyStatus::Active,
    ]));

    expect($pastSchedule->isLocked())->toBeTrue();
    expect($pastSchedule->isEditable())->toBeFalse();

    // Tambah/ganti pada hari kemarin ditolak.
    $this->actingAs($admin)
        ->postJson(route('dashboard.admin.duty-schedules.assign'), [
            'date' => $yesterday,
            'user_id' => $op2->id,
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors('date');

    // Hapus pada hari kemarin ditolak.
    $this->actingAs($admin)
        ->deleteJson(route('dashboard.admin.duty-schedules.destroy', ['date' => $yesterday]))
        ->assertStatus(422)
        ->assertJsonValidationErrors('date');

    expect($pastSchedule->fresh()->user_id)->toBe($op1->id);
    expect(AuditLog::query()->where('event_type', 'duty.schedule.locked_attempt')->count())->toBe(2);
});

it('blocks normal edit today, allows emergency override with reason without deleting original, and rejects override without reason', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $op1 = User::factory()->create(['role' => 'operator', 'is_active' => true, 'name' => 'Operator Sakit']);
    $op2 = User::factory()->create(['role' => 'operator', 'is_active' => true, 'name' => 'Operator Pengganti']);

    $today = '2026-12-08';
    $todaySchedule = DutySchedule::withoutLockGuard(fn () => DutySchedule::create([
        'date' => $today,
        'user_id' => $op1->id,
        'assigned_by' => $admin->id,
        'status' => DutyStatus::Active,
    ]));

    // Edit biasa hari ini ditolak.
    $this->actingAs($admin)
        ->postJson(route('dashboard.admin.duty-schedules.assign'), [
            'date' => $today,
            'user_id' => $op2->id,
        ])
        ->assertStatus(422);

    // Override tanpa alasan memadai ditolak.
    $this->actingAs($admin)
        ->postJson(route('dashboard.admin.duty-schedules.emergency-override'), [
            'date' => $today,
            'user_id' => $op2->id,
            'reason' => 'Sakit',
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors('reason');

    // Override dengan alasan valid (>= 10 karakter) berhasil dan menjaga jadwal asli tetap utuh.
    $this->actingAs($admin)
        ->postJson(route('dashboard.admin.duty-schedules.emergency-override'), [
            'date' => $today,
            'user_id' => $op2->id,
            'reason' => 'Operator mendadak sakit demam sejak pagi hari.',
        ])
        ->assertRedirect();

    expect($todaySchedule->fresh()->user_id)->toBe($op1->id);

    $override = DutyScheduleOverride::query()->whereDate('date', $today)->first();
    expect($override)->not->toBeNull();
    expect($override->original_user_id)->toBe($op1->id);
    expect($override->replacement_user_id)->toBe($op2->id);
    expect($override->reason)->toBe('Operator mendadak sakit demam sejak pagi hari.');

    expect(AuditLog::query()->where('event_type', 'duty.schedule.emergency_override')->exists())->toBeTrue();
});

it('allows normal assign, replace, and delete for tomorrow and future dates', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $op1 = User::factory()->create(['role' => 'operator', 'is_active' => true]);
    $op2 = User::factory()->create(['role' => 'operator', 'is_active' => true]);

    $tomorrow = '2026-12-09'; // Rabu besok

    $this->actingAs($admin)
        ->post(route('dashboard.admin.duty-schedules.assign'), [
            'date' => $tomorrow,
            'user_id' => $op1->id,
        ])
        ->assertRedirect();

    $schedule = DutySchedule::query()->whereDate('date', $tomorrow)->first();
    expect($schedule)->not->toBeNull();
    expect($schedule->isEditable())->toBeTrue();

    // Ganti ke operator lain.
    $this->actingAs($admin)
        ->post(route('dashboard.admin.duty-schedules.assign'), [
            'date' => $tomorrow,
            'user_id' => $op2->id,
        ])
        ->assertRedirect();

    expect($schedule->fresh()->user_id)->toBe($op2->id);

    // Hapus jadwal besok.
    $this->actingAs($admin)
        ->delete(route('dashboard.admin.duty-schedules.destroy', ['date' => $tomorrow]))
        ->assertRedirect();

    expect(DutySchedule::query()->whereDate('date', $tomorrow)->exists())->toBeFalse();
});

it('rejects requests targeting a locked schedule ID even if payload date is manipulated to tomorrow', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $op1 = User::factory()->create(['role' => 'operator', 'is_active' => true]);
    $op2 = User::factory()->create(['role' => 'operator', 'is_active' => true]);

    $pastSchedule = DutySchedule::withoutLockGuard(fn () => DutySchedule::create([
        'date' => '2026-12-07',
        'user_id' => $op1->id,
        'assigned_by' => $admin->id,
        'status' => DutyStatus::Active,
    ]));

    // Manipulasi payload: date = besok (2026-12-09), tetapi schedule_id = ID kemarin.
    $this->actingAs($admin)
        ->postJson(route('dashboard.admin.duty-schedules.assign'), [
            'date' => '2026-12-09',
            'schedule_id' => $pastSchedule->id,
            'user_id' => $op2->id,
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors('date');

    $this->actingAs($admin)
        ->deleteJson(route('dashboard.admin.duty-schedules.destroy', ['date' => '2026-12-09']), [
            'schedule_id' => $pastSchedule->id,
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors('date');

    expect($pastSchedule->fresh()->user_id)->toBe($op1->id);
});

it('skips locked days when copying previous week schedules', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $op1 = User::factory()->create(['role' => 'operator', 'is_active' => true]);
    $op2 = User::factory()->create(['role' => 'operator', 'is_active' => true]);

    // Minggu lalu (Senin 30 Nov - Rabu 2 Des 2026).
    DutySchedule::withoutLockGuard(function () use ($admin, $op1, $op2): void {
        DutySchedule::create(['date' => '2026-11-30', 'user_id' => $op1->id, 'assigned_by' => $admin->id, 'status' => DutyStatus::Active]);
        DutySchedule::create(['date' => '2026-12-01', 'user_id' => $op1->id, 'assigned_by' => $admin->id, 'status' => DutyStatus::Active]);
        DutySchedule::create(['date' => '2026-12-02', 'user_id' => $op2->id, 'assigned_by' => $admin->id, 'status' => DutyStatus::Active]);
        // Senin kemarin (2026-12-07) sudah punya op2 -> tidak boleh tertimpa op1.
        DutySchedule::create(['date' => '2026-12-07', 'user_id' => $op2->id, 'assigned_by' => $admin->id, 'status' => DutyStatus::Active]);
    });

    $this->actingAs($admin)
        ->post(route('dashboard.admin.duty-schedules.copy-week'), [
            'week' => '2026-12-07',
        ])
        ->assertRedirect();

    // Senin kemarin tetap op2 (tidak tertimpa), Selasa hari ini tetap kosong, Rabu besok tersalin op2!
    expect(DutySchedule::query()->whereDate('date', '2026-12-07')->first()?->user_id)->toBe($op2->id);
    expect(DutySchedule::query()->whereDate('date', '2026-12-08')->exists())->toBeFalse();
    expect(DutySchedule::query()->whereDate('date', '2026-12-09')->first()?->user_id)->toBe($op2->id);
});

it('preserves past schedules when deactivating or soft-deleting an operator and guards model updates/deletes', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $op1 = User::factory()->create(['role' => 'operator', 'is_active' => true]);
    $op2 = User::factory()->create(['role' => 'operator', 'is_active' => true]);

    $pastSchedule = DutySchedule::withoutLockGuard(fn () => DutySchedule::create([
        'date' => '2026-12-07',
        'user_id' => $op1->id,
        'assigned_by' => $admin->id,
        'status' => DutyStatus::Active,
    ]));

    // Nonaktifkan dan soft-delete operator -> jadwal lampau tetap utuh.
    $op1->update(['is_active' => false]);
    $op1->delete();

    expect(DutySchedule::query()->whereKey($pastSchedule->id)->exists())->toBeTrue();

    // Model event guard menolak update & delete langsung pada jadwal terkunci.
    expect(fn () => $pastSchedule->update(['user_id' => $op2->id]))->toThrow(LogicException::class);
    expect(fn () => $pastSchedule->delete())->toThrow(LogicException::class);
});

it('enforces server timezone Asia/Jakarta across midnight boundary', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $op = User::factory()->create(['role' => 'operator', 'is_active' => true]);

    // 23:59:59 WIB pada 8 Des -> 9 Des masih besok (editable).
    Carbon::setTestNow(Carbon::parse('2026-12-08 23:59:59', 'Asia/Jakarta'));
    expect(DutySchedule::isDateLocked('2026-12-09'))->toBeFalse();

    $this->actingAs($admin)
        ->post(route('dashboard.admin.duty-schedules.assign'), [
            'date' => '2026-12-09',
            'user_id' => $op->id,
        ])
        ->assertRedirect();

    // Lewat tengah malam: 00:00:01 WIB pada 9 Des -> 9 Des langsung terkunci!
    Carbon::setTestNow(Carbon::parse('2026-12-09 00:00:01', 'Asia/Jakarta'));
    expect(DutySchedule::isDateLocked('2026-12-09'))->toBeTrue();

    $this->actingAs($admin)
        ->deleteJson(route('dashboard.admin.duty-schedules.destroy', ['date' => '2026-12-09']))
        ->assertStatus(422)
        ->assertJsonValidationErrors('date');
});
