<?php

namespace App\Http\Controllers;

use App\Models\LeaveRequest;
use App\Services\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Sajikan atau unduh lampiran pengajuan cuti dari disk privat.
 * Hanya admin atau pemilik pengajuan.
 */
class LeaveRequestAttachmentController extends Controller
{
    /** @var list<string> */
    private const ALLOWED_MIMES = [
        'application/pdf',
        'image/jpeg',
        'image/png',
    ];

    public function __invoke(Request $request, LeaveRequest $leaveRequest): StreamedResponse
    {
        $user = $request->user();
        abort_unless($user !== null && Gate::forUser($user)->allows('view', $leaveRequest), 403);
        abort_unless(filled($leaveRequest->attachment_path), 404);

        $path = $leaveRequest->validatedAttachmentPath();
        if ($path === null) {
            Log::warning('Path lampiran pengajuan cuti tidak valid.', [
                'leave_request_id' => $leaveRequest->id,
            ]);
            abort(404);
        }

        $disk = Storage::disk('local');
        if (! $disk->exists($path)) {
            Log::warning('File lampiran pengajuan cuti tidak ditemukan di disk privat.', [
                'leave_request_id' => $leaveRequest->id,
            ]);
            abort(404, 'File tidak ditemukan.');
        }

        $mime = (string) ($disk->mimeType($path) ?: 'application/octet-stream');
        if (! in_array($mime, self::ALLOWED_MIMES, true)) {
            Log::warning('Tipe MIME lampiran pengajuan cuti tidak diizinkan.', [
                'leave_request_id' => $leaveRequest->id,
                'mime' => $mime,
            ]);
            abort(403);
        }

        $isDownload = $request->boolean('download');
        $filename = $leaveRequest->safeAttachmentFilename($mime);
        $disposition = ($isDownload ? 'attachment' : 'inline').'; filename="'.$filename.'"';

        if ($user->isAdmin()) {
            AuditLogger::log(
                eventType: 'leave_request.attachment_accessed',
                category: 'leave_request',
                actor: $user,
                meta: [
                    'leave_request_id' => $leaveRequest->id,
                    'mode' => $isDownload ? 'download' : 'preview',
                ],
            );
        }

        return $disk->response($path, $filename, [
            'Content-Type' => $mime,
            'Content-Disposition' => $disposition,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store, max-age=0',
        ]);
    }
}
