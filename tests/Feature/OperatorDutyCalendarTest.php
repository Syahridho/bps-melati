<?php

use App\Enums\LeaveStatus;
use App\Models\DutySchedule;
use App\Models\Holiday;
use App\Models\LeaveRequest;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-12-07 08:00:00', 'Asia/Jakarta'));
    Cache::flush();

    $this->admin = User::factory()->admin()->create();
    $this->operator = User::factory()->operator()->create(['name' => 'Operator Satu']);
    $this->otherOperator = User::factory()->operator()->create(['name' => 'Operator Dua']);
});

afterEach(function () {
    Carbon::setTestNow();
});

test('operator calendar returns own duty, hours, and holiday for the month', function () {
    DutySchedule::factory()->forOperator($this->operator)->onDate('2026-12-08')->create();
    Holiday::factory()->create(['date' => '2026-12-09', 'name' => 'Libur Uji']);

    $this->actingAs($this->operator)
        ->getJson(route('dashboard.operator.duty-calendar.index', ['month' => '2026-12']))
        ->assertOk()
        ->assertJsonPath('calendar.month', '2026-12')
        ->assertJsonPath('calendar.days.7.date', '2026-12-08')
        ->assertJsonPath('calendar.days.7.duty.is_mine', true)
        ->assertJsonPath('calendar.days.7.duty.operator_name', 'Operator Satu')
        ->assertJsonPath('calendar.days.7.hours.start', '07:30')
        ->assertJsonPath('calendar.days.7.hours.end', '16:00')
        ->assertJsonPath('calendar.days.8.holiday.name', 'Libur Uji')
        ->assertJsonCount(31, 'calendar.days');
});

test('friday duty hours end at 16:30 in the calendar', function () {
    DutySchedule::factory()->forOperator($this->operator)->onDate('2026-12-11')->create();

    $this->actingAs($this->operator)
        ->getJson(route('dashboard.operator.duty-calendar.index', ['month' => '2026-12']))
        ->assertOk()
        ->assertJsonPath('calendar.days.10.hours.end', '16:30');
});

test('calendar shows own leave statuses and keeps other operators leave hidden', function () {
    LeaveRequest::factory()->forOperator($this->operator)->approved()->between('2026-12-08', '2026-12-09')->create();
    LeaveRequest::factory()->forOperator($this->operator)->between('2026-12-14', '2026-12-15')->create();
    LeaveRequest::factory()->forOperator($this->otherOperator)->approved()->between('2026-12-16', '2026-12-17')->create();

    $response = $this->actingAs($this->operator)
        ->getJson(route('dashboard.operator.duty-calendar.index', ['month' => '2026-12']))
        ->assertOk()
        ->assertJsonPath('calendar.days.7.my_leaves.0.status', 'approved')
        ->assertJsonPath('calendar.days.13.my_leaves.0.status', 'pending')
        ->assertJsonCount(0, 'calendar.days.15.my_leaves');

    expect(json_encode($response->json('calendar.days')))->not->toContain('Operator Dua');
});

test('calendar hides other operator names when the config option is off', function () {
    config(['duty_schedule.calendar.show_other_operators' => false]);

    DutySchedule::factory()->forOperator($this->otherOperator)->onDate('2026-12-08')->create();

    $this->actingAs($this->operator)
        ->getJson(route('dashboard.operator.duty-calendar.index', ['month' => '2026-12']))
        ->assertOk()
        ->assertJsonPath('calendar.days.7.duty.is_mine', false)
        ->assertJsonPath('calendar.days.7.duty.operator_name', null)
        ->assertJsonPath('calendar.days.7.duty.operator_id', null);
});

test('calendar month boundaries only include days of that month', function () {
    DutySchedule::factory()->forOperator($this->operator)->onDate('2026-12-31')->create();

    $december = $this->actingAs($this->operator)
        ->getJson(route('dashboard.operator.duty-calendar.index', ['month' => '2026-12']))
        ->assertOk();

    $january = $this->actingAs($this->operator)
        ->getJson(route('dashboard.operator.duty-calendar.index', ['month' => '2027-01']))
        ->assertOk()
        ->assertJsonPath('calendar.month', '2027-01')
        ->assertJsonCount(31, 'calendar.days')
        ->assertJsonPath('calendar.days.0.date', '2027-01-01');

    expect(collect($december->json('calendar.days'))->pluck('date')->all())->not->toContain('2027-01-01')
        ->and($january->json('calendar.days.0.duty'))->toBeNull();
});

test('invalid month falls back to the current month', function () {
    $this->actingAs($this->operator)
        ->getJson(route('dashboard.operator.duty-calendar.index', ['month' => 'bukan-bulan']))
        ->assertOk()
        ->assertJsonPath('calendar.month', '2026-12');
});

test('calendar cache is invalidated when schedule changes', function () {
    $this->actingAs($this->operator)
        ->getJson(route('dashboard.operator.duty-calendar.index', ['month' => '2026-12']))
        ->assertOk()
        ->assertJsonPath('calendar.days.7.duty', null);

    $this->actingAs($this->admin)->post(route('dashboard.admin.duty-schedules.assign'), [
        'date' => '2026-12-08',
        'user_id' => $this->otherOperator->id,
    ])->assertRedirect();

    $this->actingAs($this->operator)
        ->getJson(route('dashboard.operator.duty-calendar.index', ['month' => '2026-12']))
        ->assertOk()
        ->assertJsonPath('calendar.days.7.duty.operator_name', 'Operator Dua');
});

test('calendar cache is invalidated when a holiday is added and when leave is approved', function () {
    $this->actingAs($this->operator)
        ->getJson(route('dashboard.operator.duty-calendar.index', ['month' => '2026-12']))
        ->assertOk()
        ->assertJsonPath('calendar.days.8.holiday', null);

    $this->actingAs($this->admin)->post(route('dashboard.admin.holidays.store'), [
        'date' => '2026-12-09',
        'name' => 'Libur Baru',
        'type' => 'nasional',
    ])->assertRedirect();

    $this->actingAs($this->operator)
        ->getJson(route('dashboard.operator.duty-calendar.index', ['month' => '2026-12']))
        ->assertOk()
        ->assertJsonPath('calendar.days.8.holiday.name', 'Libur Baru');

    $leave = LeaveRequest::factory()->forOperator($this->operator)->between('2026-12-14', '2026-12-14')->create();

    $this->actingAs($this->admin)
        ->patch(route('dashboard.admin.leave-requests.approve', $leave))
        ->assertRedirect();

    $this->actingAs($this->operator)
        ->getJson(route('dashboard.operator.duty-calendar.index', ['month' => '2026-12']))
        ->assertOk()
        ->assertJsonPath('calendar.days.13.my_leaves.0.status', LeaveStatus::Approved->value);
});

test('calendar is invalidated when a pending request is submitted', function () {
    $this->actingAs($this->operator)
        ->getJson(route('dashboard.operator.duty-calendar.index', ['month' => '2026-12']))
        ->assertOk()
        ->assertJsonPath('calendar.days.13.my_leaves', []);

    $this->actingAs($this->operator)->post(route('dashboard.operator.leave-requests.store'), [
        'type' => 'cuti',
        'start_date' => '2026-12-14',
        'end_date' => '2026-12-14',
        'reason' => 'Keperluan keluarga.',
    ])->assertRedirect()->assertSessionHasNoErrors();

    $this->actingAs($this->operator)
        ->getJson(route('dashboard.operator.duty-calendar.index', ['month' => '2026-12']))
        ->assertOk()
        ->assertJsonPath('calendar.days.13.my_leaves.0.status', 'pending');
});

test('calendar still serves data after the cache is flushed', function () {
    DutySchedule::factory()->forOperator($this->operator)->onDate('2026-12-08')->create();

    Cache::flush();

    $this->actingAs($this->operator)
        ->getJson(route('dashboard.operator.duty-calendar.index', ['month' => '2026-12']))
        ->assertOk()
        ->assertJsonPath('calendar.days.7.duty.is_mine', true);
});

test('only operators can read the calendar endpoint', function () {
    $this->actingAs($this->admin)
        ->getJson(route('dashboard.operator.duty-calendar.index', ['month' => '2026-12']))
        ->assertForbidden();
});

test('operator calendar page renders the month calendar', function () {
    $this->actingAs($this->operator)
        ->get(route('dashboard.operator.duty-schedule.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('dashboard/operator/duty-schedule/index')
            ->where('calendar.month', '2026-12')
            ->has('calendar.days', 31)
            ->has('leaveTypes')
            ->has('holidays')
            ->where('calendarEndpoint', route('dashboard.operator.duty-calendar.index')));
});
