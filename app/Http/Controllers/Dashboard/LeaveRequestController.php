<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreLeaveRequestRequest;
use App\Models\LeaveRequest;
use App\Services\LeaveRequestService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Aksi pengajuan cuti operator: kirim pengajuan baru dan batalkan pengajuan
 * yang masih menunggu. Riwayat ditampilkan di halaman "Jadwal Saya".
 */
class LeaveRequestController extends Controller
{
    public function store(StoreLeaveRequestRequest $request, LeaveRequestService $leaveRequests): RedirectResponse
    {
        $leaveRequests->submit($request->user(), $request->validated() + [
            'attachment' => $request->file('attachment'),
        ]);

        return redirect()->back()->with('flash', [
            'success' => 'Pengajuan berhasil dikirim dan menunggu persetujuan admin.',
        ]);
    }

    public function cancel(Request $request, LeaveRequest $leaveRequest): RedirectResponse
    {
        Gate::authorize('cancel', $leaveRequest);

        app(LeaveRequestService::class)->cancel($leaveRequest, $request->user());

        return redirect()->back()->with('flash', ['success' => 'Pengajuan dibatalkan.']);
    }
}
