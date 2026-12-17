<?php

use App\Enums\UserRole;
use App\Models\LeaveRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

test('route pengajuan cuti sudah dihapus sementara tabel dan data cuti lama tetap dipertahankan di database', function () {
    $admin = User::factory()->create(['role' => UserRole::Admin, 'is_active' => true]);
    $operator = User::factory()->create(['role' => UserRole::Operator, 'is_active' => true]);

    // Tabel leave_requests dan data lama tidak dihapus.
    expect(Schema::hasTable('leave_requests'))->toBeTrue();
    $legacy = LeaveRequest::factory()->forOperator($operator)->between('2026-12-08', '2026-12-09')->create();
    $this->assertDatabaseHas('leave_requests', ['id' => $legacy->id]);

    // Semua endpoint pengajuan/persetujuan cuti mengembalikan 404.
    $this->actingAs($operator)->postJson('/dashboard/operator/leave-requests', [])->assertNotFound();
    $this->actingAs($operator)->getJson('/dashboard/operator/leave-history')->assertNotFound();
    $this->actingAs($admin)->patchJson("/dashboard/admin/leave-requests/{$legacy->id}/approve")->assertNotFound();
    $this->actingAs($admin)->patchJson("/dashboard/admin/leave-requests/{$legacy->id}/reject")->assertNotFound();
});
