<?php

namespace App\Policies;

use App\Models\LeaveRequest;
use App\Models\User;

class LeaveRequestPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isAdmin() || $user->isOperator();
    }

    public function view(User $user, LeaveRequest $leaveRequest): bool
    {
        return $user->isAdmin() || (int) $leaveRequest->user_id === (int) $user->id;
    }

    public function create(User $user): bool
    {
        return $user->isOperator() && $user->is_active;
    }

    public function cancel(User $user, LeaveRequest $leaveRequest): bool
    {
        return (int) $leaveRequest->user_id === (int) $user->id && $leaveRequest->isPending();
    }

    public function decide(User $user, LeaveRequest $leaveRequest): bool
    {
        return $user->isAdmin() && $leaveRequest->isPending();
    }
}
