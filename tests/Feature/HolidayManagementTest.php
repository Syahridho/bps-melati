<?php

use App\Models\DutySchedule;
use App\Models\Holiday;
use App\Models\User;
use App\Services\DutyScheduleService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-12-07 08:00:00', 'Asia/Jakarta'));
    Cache::flush();

    $this->admin = User::factory()->admin()->create();
    $this->operator = User::factory()->operator()->create();
});

afterEach(function () {
    Carbon::setTestNow();
});

test('admin can create a holiday', function () {
    $this->actingAs($this->admin)->post(route('dashboard.admin.holidays.store'), [
        'date' => '2026-12-25',
        'name' => 'Hari Raya Natal',
        'type' => 'nasional',
    ])->assertRedirect()->assertSessionHasNoErrors();

    $this->assertDatabaseHas('holidays', [
        'date' => '2026-12-25 00:00:00',
        'name' => 'Hari Raya Natal',
        'type' => 'nasional',
        'created_by' => $this->admin->id,
    ]);
});

test('holiday date must be unique', function () {
    Holiday::factory()->create(['date' => '2026-12-25']);

    $this->actingAs($this->admin)->post(route('dashboard.admin.holidays.store'), [
        'date' => '2026-12-25',
        'name' => 'Duplikat',
        'type' => 'kustom',
    ])->assertSessionHasErrors('date');
});

test('admin can update and delete a holiday', function () {
    $holiday = Holiday::factory()->create(['date' => '2026-12-25', 'name' => 'Natal']);

    $this->actingAs($this->admin)->put(route('dashboard.admin.holidays.update', $holiday), [
        'date' => '2026-12-26',
        'name' => 'Cuti Bersama Natal',
        'type' => 'cuti_bersama',
    ])->assertRedirect();

    expect($holiday->fresh()->name)->toBe('Cuti Bersama Natal');

    $this->actingAs($this->admin)
        ->delete(route('dashboard.admin.holidays.destroy', $holiday))
        ->assertRedirect();

    $this->assertDatabaseCount('holidays', 0);
});

test('existing schedule becomes conflict when its date is marked as holiday', function () {
    $schedule = DutySchedule::factory()->forOperator($this->operator)->onDate('2026-12-25')->create();

    $this->actingAs($this->admin)->post(route('dashboard.admin.holidays.store'), [
        'date' => '2026-12-25',
        'name' => 'Hari Raya Natal',
        'type' => 'nasional',
    ])->assertRedirect();

    expect($schedule->fresh()->status->value)->toBe('conflict');
    $this->assertDatabaseCount('duty_schedules', 1);
});

test('holiday cache reflects new entries after invalidation', function () {
    $service = app(DutyScheduleService::class);
    expect($service->holidaysForYear(2026))->toBe([]);

    Holiday::factory()->create(['date' => '2026-12-25']);

    $this->actingAs($this->admin)->post(route('dashboard.admin.holidays.store'), [
        'date' => '2026-12-31',
        'name' => 'Libur Akhir Tahun',
        'type' => 'kustom',
    ]);

    expect($service->holidaysForYear(2026))->toHaveKey('2026-12-31');
});

test('moving a holiday onto an existing schedule marks it as conflict', function () {
    $holiday = Holiday::factory()->create(['date' => '2026-12-25']);
    $schedule = DutySchedule::factory()->forOperator($this->operator)->onDate('2026-12-28')->create();

    $this->actingAs($this->admin)->put(route('dashboard.admin.holidays.update', $holiday), [
        'date' => '2026-12-28',
        'name' => 'Libur Pindah',
        'type' => 'kustom',
    ])->assertRedirect();

    expect($schedule->fresh()->status->value)->toBe('conflict');
});

test('non admin cannot manage holidays', function () {
    $this->actingAs($this->operator)->post(route('dashboard.admin.holidays.store'), [
        'date' => '2026-12-25',
        'name' => 'Tidak boleh',
        'type' => 'kustom',
    ])->assertForbidden();
});
