<?php

use App\Enums\UserRole;
use App\Models\LeaveRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('route lampiran pengajuan cuti sudah dihapus karena fitur pengajuan cuti dinonaktifkan', function () {
    $admin = User::factory()->create(['role' => UserRole::Admin, 'is_active' => true]);
    $operator = User::factory()->create(['role' => UserRole::Operator, 'is_active' => true]);
    $legacy = LeaveRequest::factory()->forOperator($operator)->between('2026-12-08', '2026-12-09')->create();

    $this->actingAs($admin)->get("/leave-requests/{$legacy->id}/attachment")->assertNotFound();
    $this->actingAs($operator)->get("/leave-requests/{$legacy->id}/attachment")->assertNotFound();
});
