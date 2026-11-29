<?php

use App\Enums\UserRole;
use App\Models\User;

test('operator and operator_tim can access settings profile but not application settings', function () {
    foreach ([UserRole::Operator, UserRole::OperatorTim] as $role) {
        $user = User::factory()->create(['role' => $role]);

        $this->actingAs($user)
            ->get('/settings/profile')
            ->assertSuccessful();

        $this->actingAs($user)
            ->get('/settings/application')
            ->assertForbidden();

        $this->actingAs($user)
            ->get('/settings/assignment')
            ->assertForbidden();
    }
});

test('admin can access all settings', function () {
    $admin = User::factory()->create(['role' => UserRole::Admin]);

    $this->actingAs($admin)
        ->get('/settings/profile')
        ->assertSuccessful();

    $this->actingAs($admin)
        ->get('/settings/application')
        ->assertRedirect('/settings/assignment');

    $this->actingAs($admin)
        ->get('/settings/assignment')
        ->assertSuccessful();
});
