<?php

use App\Models\DutySchedule;
use App\Models\User;
use App\Services\DutyScheduleService;
use Illuminate\Auth\Events\Login;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-12-08 08:05:00', 'Asia/Jakarta'));
    Cache::flush();

    $this->operator = User::factory()->operator()->create();
});

afterEach(function () {
    Carbon::setTestNow();
});

test('on duty operator login is recorded with late minutes', function () {
    DutySchedule::factory()->forOperator($this->operator)->onDate('2026-12-08')->create();

    Event::dispatch(new Login('web', $this->operator, false));

    $log = $this->operator->operatorLoginLogs()->first();

    expect($log)->not->toBeNull()
        ->and($log->is_on_duty)->toBeTrue()
        ->and($log->late_minutes)->toBe(35)
        ->and($log->date->toDateString())->toBe('2026-12-08');
});

test('operator not on duty login is recorded with is_on_duty false', function () {
    Event::dispatch(new Login('web', $this->operator, false));

    $log = $this->operator->operatorLoginLogs()->first();

    expect($log)->not->toBeNull()
        ->and($log->is_on_duty)->toBeFalse()
        ->and($log->late_minutes)->toBeNull();
});

test('admin login is not recorded', function () {
    $admin = User::factory()->admin()->create();

    Event::dispatch(new Login('web', $admin, false));

    $this->assertDatabaseCount('operator_login_logs', 0);
});

test('today duty summary stays correct without cache', function () {
    DutySchedule::factory()->forOperator($this->operator)->onDate('2026-12-08')->create();

    $service = app(DutyScheduleService::class);

    Cache::flush();
    $first = $service->todayDuty();

    Cache::flush();
    $second = $service->todayDuty();

    expect($first['operator']['id'])->toBe($this->operator->id)
        ->and($second['operator']['id'])->toBe($this->operator->id)
        ->and($second['login'])->toBeNull();
});

test('login invalidates today duty cache so first login is visible', function () {
    DutySchedule::factory()->forOperator($this->operator)->onDate('2026-12-08')->create();
    $service = app(DutyScheduleService::class);

    expect($service->todayDuty()['login'])->toBeNull();

    Event::dispatch(new Login('web', $this->operator, false));

    expect($service->todayDuty()['login'])->not->toBeNull();
});

test('admin sees login logs on the duty schedule page', function () {
    $admin = User::factory()->admin()->create();
    DutySchedule::factory()->forOperator($this->operator)->onDate('2026-12-08')->create();

    Event::dispatch(new Login('web', $this->operator, false));

    $this->actingAs($admin)
        ->get(route('dashboard.admin.duty-schedules.index', [
            'week' => '2026-12-07',
            'log_date' => '2026-12-08',
        ]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('dashboard/admin/duty-schedules/index')
            ->has('loginLogs', 1)
            ->where('loginLogs.0.operator_name', $this->operator->name)
            ->where('today.operator.name', $this->operator->name));
});
