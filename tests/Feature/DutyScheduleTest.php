<?php

use App\Enums\DutyStatus;
use App\Enums\LeaveType;
use App\Models\DutySchedule;
use App\Models\Holiday;
use App\Models\LeaveRequest;
use App\Models\User;
use App\Services\DutyScheduleService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-12-07 08:00:00', 'Asia/Jakarta'));
    Cache::flush();

    $this->admin = User::factory()->admin()->create();
    $this->operator = User::factory()->operator()->create(['name' => 'Operator Satu']);
    $this->service = app(DutyScheduleService::class);
});

afterEach(function () {
    Carbon::setTestNow();
});

test('admin can assign an operator to a weekday', function () {
    $response = $this->actingAs($this->admin)->post(route('dashboard.admin.duty-schedules.assign'), [
        'date' => '2026-12-08',
        'user_id' => $this->operator->id,
        'note' => 'Piket pagi',
    ]);

    $response->assertRedirect();

    $this->assertDatabaseHas('duty_schedules', [
        'date' => '2026-12-08 00:00:00',
        'user_id' => $this->operator->id,
        'assigned_by' => $this->admin->id,
        'status' => 'active',
    ]);
});

test('weekend cannot be scheduled', function () {
    $this->actingAs($this->admin)->post(route('dashboard.admin.duty-schedules.assign'), [
        'date' => '2026-12-12',
        'user_id' => $this->operator->id,
    ])->assertSessionHasErrors('date');

    $this->assertDatabaseCount('duty_schedules', 0);
});

test('holiday cannot be scheduled', function () {
    Holiday::factory()->create(['date' => '2026-12-08', 'name' => 'Libur Uji']);

    $this->actingAs($this->admin)->post(route('dashboard.admin.duty-schedules.assign'), [
        'date' => '2026-12-08',
        'user_id' => $this->operator->id,
    ])->assertSessionHasErrors('date');

    $this->assertDatabaseCount('duty_schedules', 0);
});

test('operator with approved leave cannot be scheduled', function () {
    LeaveRequest::factory()->forOperator($this->operator)->approved()->between('2026-12-08', '2026-12-09')->create();

    $this->actingAs($this->admin)->post(route('dashboard.admin.duty-schedules.assign'), [
        'date' => '2026-12-08',
        'user_id' => $this->operator->id,
    ])->assertSessionHasErrors('user_id');

    $this->assertDatabaseCount('duty_schedules', 0);
});

test('pending leave only warns and can be scheduled after confirmation', function () {
    LeaveRequest::factory()->forOperator($this->operator)->between('2026-12-08', '2026-12-08')->create([
        'type' => LeaveType::Izin,
    ]);

    $this->actingAs($this->admin)->post(route('dashboard.admin.duty-schedules.assign'), [
        'date' => '2026-12-08',
        'user_id' => $this->operator->id,
    ])->assertSessionHasErrors('confirm_pending');

    $this->actingAs($this->admin)->post(route('dashboard.admin.duty-schedules.assign'), [
        'date' => '2026-12-08',
        'user_id' => $this->operator->id,
        'confirm_pending' => true,
    ])->assertSessionHasNoErrors();

    $this->assertDatabaseHas('duty_schedules', ['user_id' => $this->operator->id]);
});

test('non operator cannot be assigned', function () {
    $anotherAdmin = User::factory()->admin()->create();

    $this->actingAs($this->admin)->post(route('dashboard.admin.duty-schedules.assign'), [
        'date' => '2026-12-08',
        'user_id' => $anotherAdmin->id,
    ])->assertSessionHasErrors('user_id');

    $this->assertDatabaseCount('duty_schedules', 0);
});

test('assigning a different operator replaces the day without creating a second row', function () {
    $second = User::factory()->operator()->create();

    $this->service->assign(Carbon::parse('2026-12-08'), $this->operator, $this->admin);
    $this->service->assign(Carbon::parse('2026-12-08'), $second, $this->admin);

    $this->assertDatabaseCount('duty_schedules', 1);
    $this->assertDatabaseHas('duty_schedules', ['date' => '2026-12-08 00:00:00', 'user_id' => $second->id]);
});

test('two concurrent assign attempts yield a single schedule row', function () {
    $second = User::factory()->operator()->create();

    $this->service->assign(Carbon::parse('2026-12-08'), $this->operator, $this->admin);
    $this->service->assign(Carbon::parse('2026-12-08'), $second, $this->admin);

    expect(DutySchedule::whereDate('date', '2026-12-08')->count())->toBe(1);
});

test('admin can remove a schedule', function () {
    DutySchedule::factory()->forOperator($this->operator)->onDate('2026-12-08')->create();

    $this->actingAs($this->admin)
        ->delete(route('dashboard.admin.duty-schedules.destroy', '2026-12-08'))
        ->assertRedirect();

    $this->assertDatabaseCount('duty_schedules', 0);
});

test('non admin cannot assign or remove schedules', function () {
    $this->actingAs($this->operator)->post(route('dashboard.admin.duty-schedules.assign'), [
        'date' => '2026-12-08',
        'user_id' => $this->operator->id,
    ])->assertForbidden();

    $this->actingAs($this->operator)
        ->delete(route('dashboard.admin.duty-schedules.destroy', '2026-12-08'))
        ->assertForbidden();
});

test('week overview stays correct when the cache is empty', function () {
    DutySchedule::factory()->forOperator($this->operator)->onDate('2026-12-08')->create();

    Cache::flush();

    $this->actingAs($this->admin)
        ->get(route('dashboard.admin.duty-schedules.index', ['week' => '2026-12-07']))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('dashboard/admin/duty-schedules/index')
            ->where('week.days.1.schedule.operator.name', 'Operator Satu'));
});

test('week overview cache is invalidated when a schedule changes', function () {
    $this->service->weekOverview(Carbon::parse('2026-12-07'));
    $this->service->assign(Carbon::parse('2026-12-09'), $this->operator, $this->admin);

    $overview = $this->service->weekOverview(Carbon::parse('2026-12-07'));

    expect($overview['days'][2]['schedule']['operator']['id'])->toBe($this->operator->id);
});

test('week query is normalized to the containing monday for any day in the week', function () {
    foreach (['2026-12-07', '2026-12-10', '2026-12-13'] as $day) {
        $this->actingAs($this->admin)
            ->get(route('dashboard.admin.duty-schedules.index', ['week' => $day]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('dashboard/admin/duty-schedules/index')
                ->where('week.week_start', '2026-12-07')
                ->where('week.week_end', '2026-12-13')
                ->where('weekQuery', '2026-12-07'));
    }
});

test('week navigation can move backwards and across month and year boundaries', function () {
    $this->actingAs($this->admin)
        ->get(route('dashboard.admin.duty-schedules.index', ['week' => '2026-11-30']))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('week.week_start', '2026-11-30')
            ->where('week.week_end', '2026-12-06'));

    $this->actingAs($this->admin)
        ->get(route('dashboard.admin.duty-schedules.index', ['week' => '2026-12-28']))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('week.week_start', '2026-12-28')
            ->where('week.week_end', '2027-01-03'));
});

test('a conflict is marked without deleting the schedule when leave is approved', function () {
    $schedule = DutySchedule::factory()->forOperator($this->operator)->onDate('2026-12-08')->create();
    $leave = LeaveRequest::factory()->forOperator($this->operator)->between('2026-12-08', '2026-12-09')->create();

    $this->actingAs($this->admin)
        ->patch(route('dashboard.admin.leave-requests.approve', $leave))
        ->assertRedirect();

    expect($schedule->fresh()->status)->toBe(DutyStatus::Conflict);
    $this->assertDatabaseHas('duty_schedules', ['id' => $schedule->id]);
});
