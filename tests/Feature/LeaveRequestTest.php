<?php

use App\Enums\LeaveStatus;
use App\Enums\LeaveType;
use App\Models\DutySchedule;
use App\Models\Holiday;
use App\Models\LeaveRequest;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-12-07 08:00:00', 'Asia/Jakarta'));
    Cache::flush();

    $this->admin = User::factory()->admin()->create();
    $this->operator = User::factory()->operator()->create();
    $this->otherOperator = User::factory()->operator()->create();
});

afterEach(function () {
    Carbon::setTestNow();
});

test('operator can submit a leave request', function () {
    $this->actingAs($this->operator)->post(route('dashboard.operator.leave-requests.store'), [
        'type' => LeaveType::Cuti->value,
        'start_date' => '2026-12-14',
        'end_date' => '2026-12-16',
        'reason' => 'Keperluan keluarga di luar kota.',
    ])->assertRedirect()->assertSessionHasNoErrors();

    $this->assertDatabaseHas('leave_requests', [
        'user_id' => $this->operator->id,
        'type' => 'cuti',
        'status' => 'pending',
    ]);
});

test('overlapping leave range is rejected', function () {
    LeaveRequest::factory()->forOperator($this->operator)->between('2026-12-14', '2026-12-16')->create();

    $this->actingAs($this->operator)->post(route('dashboard.operator.leave-requests.store'), [
        'type' => LeaveType::Sakit->value,
        'start_date' => '2026-12-15',
        'end_date' => '2026-12-17',
        'reason' => 'Sakit dan perlu istirahat.',
    ])->assertSessionHasErrors('start_date');

    expect(LeaveRequest::where('user_id', $this->operator->id)->count())->toBe(1);
});

test('end date before start date is rejected', function () {
    $this->actingAs($this->operator)->post(route('dashboard.operator.leave-requests.store'), [
        'type' => LeaveType::Cuti->value,
        'start_date' => '2026-12-16',
        'end_date' => '2026-12-14',
        'reason' => 'Rentang terbalik.',
    ])->assertSessionHasErrors('end_date');
});

test('operator only sees their own leave history', function () {
    LeaveRequest::factory()->forOperator($this->operator)->create(['reason' => 'Milik sendiri.']);
    LeaveRequest::factory()->forOperator($this->otherOperator)->create(['reason' => 'Milik orang lain.']);

    $this->actingAs($this->operator)
        ->getJson(route('dashboard.operator.leave-history.index'))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.reason', 'Milik sendiri.')
        ->assertJsonPath('meta.total', 1);
});

test('leave history is paginated and newest first', function () {
    LeaveRequest::factory()->forOperator($this->operator)->create(['reason' => 'Pengajuan lama']);

    $newest = null;

    foreach (range(1, 11) as $index) {
        $newest = LeaveRequest::factory()->forOperator($this->operator)->create(['reason' => "Pengajuan {$index}"]);
    }

    $this->actingAs($this->operator)
        ->getJson(route('dashboard.operator.leave-history.index'))
        ->assertOk()
        ->assertJsonCount(10, 'data')
        ->assertJsonPath('meta.current_page', 1)
        ->assertJsonPath('meta.last_page', 2)
        ->assertJsonPath('meta.total', 12)
        ->assertJsonPath('data.0.id', $newest->id);

    $this->actingAs($this->operator)
        ->getJson(route('dashboard.operator.leave-history.index', ['page' => 2]))
        ->assertOk()
        ->assertJsonCount(2, 'data');
});

test('leave history includes work days, admin note, and attachment link', function () {
    Holiday::factory()->create(['date' => '2026-12-15', 'name' => 'Libur Uji']);

    $leave = LeaveRequest::factory()->forOperator($this->operator)
        ->between('2026-12-14', '2026-12-18')
        ->rejected()
        ->create(['review_note' => 'Beban kerja tinggi.', 'attachment_path' => 'leave-attachments/surat.pdf']);

    $this->actingAs($this->operator)
        ->getJson(route('dashboard.operator.leave-history.index'))
        ->assertOk()
        ->assertJsonPath('data.0.id', $leave->id)
        ->assertJsonPath('data.0.days', 5)
        ->assertJsonPath('data.0.work_days', 4)
        ->assertJsonPath('data.0.review_note', 'Beban kerja tinggi.')
        ->assertJsonPath('data.0.attachment_url', route('leave-requests.attachment', $leave));
});

test('leave history can be filtered by status and type', function () {
    LeaveRequest::factory()->forOperator($this->operator)->create(['type' => LeaveType::Cuti, 'status' => LeaveStatus::Pending]);
    LeaveRequest::factory()->forOperator($this->operator)->create(['type' => LeaveType::Sakit, 'status' => LeaveStatus::Approved]);

    $this->actingAs($this->operator)
        ->getJson(route('dashboard.operator.leave-history.index', ['status' => 'approved']))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.type', LeaveType::Sakit->value);

    $this->actingAs($this->operator)
        ->getJson(route('dashboard.operator.leave-history.index', ['type' => 'cuti']))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.status', LeaveStatus::Pending->value);
});

test('operator cannot open another operator leave detail', function () {
    $other = LeaveRequest::factory()->forOperator($this->otherOperator)->create();

    $this->actingAs($this->operator)
        ->getJson(route('dashboard.operator.leave-history.show', $other))
        ->assertForbidden();
});

test('legacy leave request page redirects to my schedule', function () {
    $this->actingAs($this->operator)
        ->get('/dashboard/operator/leave-requests')
        ->assertRedirect('/dashboard/operator/duty-schedule#riwayat-pengajuan');
});

test('my schedule page provides leave history props', function () {
    LeaveRequest::factory()->forOperator($this->operator)->create(['reason' => 'Tampil di jadwal saya.']);

    $this->actingAs($this->operator)
        ->get(route('dashboard.operator.duty-schedule.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('dashboard/operator/duty-schedule/index')
            ->where('leaveHistory.meta.total', 1)
            ->where('leaveHistory.data.0.reason', 'Tampil di jadwal saya.')
            ->where('leaveHistoryEndpoint', route('dashboard.operator.leave-history.index'))
            ->has('leaveStatuses.pending'));
});

test('leave notifications link to my schedule page', function () {
    $leave = LeaveRequest::factory()->forOperator($this->operator)->between('2026-12-14', '2026-12-16')->create();

    $this->actingAs($this->admin)
        ->patch(route('dashboard.admin.leave-requests.reject', $leave), ['review_note' => 'Beban kerja tinggi.'])
        ->assertRedirect();

    $notification = DB::table('notifications')->where('notifiable_id', $this->operator->id)->first();

    expect($notification)->not->toBeNull();

    $data = json_decode($notification->data, true);

    expect($data['url'])->toBe(route('dashboard.operator.duty-schedule.index'));
});

test('operator can cancel their own pending request but not others', function () {
    $own = LeaveRequest::factory()->forOperator($this->operator)->create();
    $other = LeaveRequest::factory()->forOperator($this->otherOperator)->create();

    $this->actingAs($this->operator)
        ->delete(route('dashboard.operator.leave-requests.cancel', $own))
        ->assertRedirect();

    expect($own->fresh()->status)->toBe(LeaveStatus::Cancelled);

    $this->actingAs($this->operator)
        ->delete(route('dashboard.operator.leave-requests.cancel', $other))
        ->assertForbidden();
});

test('only admin can decide a leave request', function () {
    $leave = LeaveRequest::factory()->forOperator($this->operator)->create();

    $this->actingAs($this->operator)
        ->patch(route('dashboard.admin.leave-requests.approve', $leave))
        ->assertForbidden();

    $this->actingAs($this->admin)
        ->patch(route('dashboard.admin.leave-requests.approve', $leave), ['review_note' => 'Disetujui.'])
        ->assertRedirect();

    expect($leave->fresh()->status)->toBe(LeaveStatus::Approved)
        ->and($leave->fresh()->reviewed_by)->toBe($this->admin->id);
});

test('rejecting requires a reason', function () {
    $leave = LeaveRequest::factory()->forOperator($this->operator)->create();

    $this->actingAs($this->admin)
        ->patch(route('dashboard.admin.leave-requests.reject', $leave), [])
        ->assertSessionHasErrors('review_note');

    $this->actingAs($this->admin)
        ->patch(route('dashboard.admin.leave-requests.reject', $leave), ['review_note' => 'Beban kerja tinggi.'])
        ->assertRedirect();

    expect($leave->fresh()->status)->toBe(LeaveStatus::Rejected);
});

test('approved leave marks overlapping schedules as conflict and sends notifications', function () {
    $schedule = DutySchedule::factory()->forOperator($this->operator)->onDate('2026-12-15')->create();
    $leave = LeaveRequest::factory()->forOperator($this->operator)->between('2026-12-14', '2026-12-16')->create();

    $this->actingAs($this->admin)
        ->patch(route('dashboard.admin.leave-requests.approve', $leave))
        ->assertRedirect();

    expect($schedule->fresh()->status->value)->toBe('conflict');
    $this->assertDatabaseCount('duty_schedules', 1);
    $this->assertDatabaseHas('notifications', ['notifiable_id' => $this->operator->id]);
});

test('start date on a weekend is rejected', function () {
    $this->actingAs($this->operator)->post(route('dashboard.operator.leave-requests.store'), [
        'type' => LeaveType::Cuti->value,
        'start_date' => '2026-12-12',
        'end_date' => '2026-12-14',
        'reason' => 'Mulai di akhir pekan.',
    ])->assertSessionHasErrors('start_date');

    $this->assertDatabaseCount('leave_requests', 0);
});

test('start date on a holiday is rejected', function () {
    Holiday::factory()->create(['date' => '2026-12-14', 'name' => 'Libur Uji']);

    $this->actingAs($this->operator)->post(route('dashboard.operator.leave-requests.store'), [
        'type' => LeaveType::Cuti->value,
        'start_date' => '2026-12-14',
        'end_date' => '2026-12-15',
        'reason' => 'Mulai di hari libur.',
    ])->assertSessionHasErrors('start_date');

    $this->assertDatabaseCount('leave_requests', 0);
});

test('past start date is only allowed for sick leave', function () {
    $this->actingAs($this->operator)->post(route('dashboard.operator.leave-requests.store'), [
        'type' => LeaveType::Cuti->value,
        'start_date' => '2026-12-04',
        'end_date' => '2026-12-04',
        'reason' => 'Cuti susulan.',
    ])->assertSessionHasErrors('start_date');

    $this->actingAs($this->operator)->post(route('dashboard.operator.leave-requests.store'), [
        'type' => LeaveType::Sakit->value,
        'start_date' => '2026-12-04',
        'end_date' => '2026-12-04',
        'reason' => 'Sakit, lapor susulan dengan surat dokter.',
    ])->assertRedirect()->assertSessionHasNoErrors();

    $this->assertDatabaseHas('leave_requests', [
        'user_id' => $this->operator->id,
        'type' => 'sakit',
        'start_date' => '2026-12-04 00:00:00',
        'status' => 'pending',
    ]);
});

test('operator cannot submit a request on behalf of another operator', function () {
    $this->actingAs($this->operator)->post(route('dashboard.operator.leave-requests.store'), [
        'type' => LeaveType::Cuti->value,
        'start_date' => '2026-12-14',
        'end_date' => '2026-12-14',
        'reason' => 'Mencoba atas nama orang lain.',
        'user_id' => $this->otherOperator->id,
    ])->assertRedirect()->assertSessionHasNoErrors();

    $this->assertDatabaseHas('leave_requests', [
        'user_id' => $this->operator->id,
        'start_date' => '2026-12-14 00:00:00',
    ]);
    $this->assertDatabaseCount('leave_requests', 1);
});

test('already processed request cannot be approved twice', function () {
    $leave = LeaveRequest::factory()->forOperator($this->operator)->approved()->create();

    $this->actingAs($this->admin)
        ->patch(route('dashboard.admin.leave-requests.approve', $leave))
        ->assertSessionHasErrors('status');
});
