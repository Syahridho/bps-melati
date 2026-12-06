<?php

namespace App\Http\Controllers\Dashboard;

use App\Enums\LeaveStatus;
use App\Enums\LeaveType;
use App\Http\Controllers\Controller;
use App\Models\LeaveRequest;
use App\Services\LeaveRequestService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Riwayat pengajuan cuti operator untuk panel di halaman "Jadwal Saya".
 * Hanya pengajuan milik pengguna yang login yang pernah dikirim.
 */
class MyLeaveHistoryController extends Controller
{
    public function index(Request $request, LeaveRequestService $leaveRequests): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['nullable', Rule::in(LeaveStatus::values())],
            'type' => ['nullable', Rule::in(LeaveType::values())],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        return response()->json($leaveRequests->historyFor(
            $request->user(),
            [
                'status' => $validated['status'] ?? null,
                'type' => $validated['type'] ?? null,
            ],
            (int) ($validated['page'] ?? 1),
        ));
    }

    public function show(Request $request, LeaveRequest $leaveRequest, LeaveRequestService $leaveRequests): JsonResponse
    {
        Gate::authorize('view', $leaveRequest);

        return response()->json([
            'leaveRequest' => $leaveRequests->detailFor($leaveRequest),
        ]);
    }
}
