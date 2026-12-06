<?php

namespace App\Http\Controllers;

use App\Models\LeaveRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Unduh lampiran pengajuan cuti. Hanya admin atau pemilik pengajuan.
 */
class LeaveRequestAttachmentController extends Controller
{
    public function __invoke(Request $request, LeaveRequest $leaveRequest): StreamedResponse
    {
        $user = $request->user();

        abort_unless($user !== null && ($user->isAdmin() || (int) $user->id === (int) $leaveRequest->user_id), 403);
        abort_unless(filled($leaveRequest->attachment_path), 404);

        return Storage::disk('local')->download($leaveRequest->attachment_path);
    }
}
