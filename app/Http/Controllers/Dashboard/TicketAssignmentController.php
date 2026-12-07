<?php

namespace App\Http\Controllers\Dashboard;

use App\Enums\AssignmentMode;
use App\Http\Controllers\Controller;
use App\Http\Requests\ClaimTicketRequest;
use App\Http\Requests\UpdateTicketAssignmentRequest;
use App\Models\Ticket;
use App\Models\User;
use App\Services\AssignmentModeService;
use App\Services\TicketAssignmentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

class TicketAssignmentController extends Controller
{
    /**
     * Operator mengambil tiket mode claim. UPDATE atomik memastikan hanya
     * satu operator yang berhasil saat dua permintaan datang bersamaan.
     */
    public function claim(ClaimTicketRequest $request, Ticket $ticket, TicketAssignmentService $assignmentService): JsonResponse|RedirectResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);

        if ($ticket->status === 'selesai') {
            return $this->claimError($request, 'Tiket sudah selesai dan tidak dapat diambil.', 'ticket_completed', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        // Sudah ada PIC: konflik klaim, bukan masalah izin.
        if ($ticket->assigned_to !== null) {
            $claimedBy = $ticket->assignedTo?->name ?? 'operator lain';

            return $this->claimError($request, "Tiket sudah diambil oleh {$claimedBy}.", 'already_claimed', Response::HTTP_CONFLICT);
        }

        // Klaim berlaku bila tiket dibuat pada mode Claim, atau bila mode aktif
        // saat ini Claim (laporan lama tanpa PIC).
        $claimModeApplies = $ticket->assignment_mode === AssignmentMode::Claim->value
            || app(AssignmentModeService::class)->current() === AssignmentMode::Claim;

        if (! $claimModeApplies) {
            return $this->claimError(
                $request,
                'Mode penanganan saat ini bukan Ambil Tiket. Hubungi admin bila perlu mengubah mode.',
                'mode_not_claim',
                Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        Gate::authorize('claim', $ticket);

        if (! $assignmentService->claim($ticket, $actor)) {
            $fresh = $ticket->fresh(['assignedTo']);
            $claimedBy = $fresh?->assignedTo?->name ?? 'operator lain';

            return $this->claimError($request, "Tiket sudah diambil oleh {$claimedBy}.", 'already_claimed', Response::HTTP_CONFLICT);
        }

        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'message' => 'Tiket berhasil diambil. Anda sekarang menjadi PIC.',
                'data' => [
                    'ticket_id' => $ticket->id,
                    'assigned_to' => $actor->id,
                    'assigned_to_name' => $actor->name,
                    'redirect_url' => route('dashboard.operator.my-reports.index'),
                ],
            ]);
        }

        return back()->with('flash', [
            'success' => 'Tiket berhasil diambil. Anda sekarang menjadi PIC.',
        ]);
    }

    private function claimError(Request $request, string $message, string $code, int $status): JsonResponse|RedirectResponse
    {
        if ($request->expectsJson()) {
            return response()->json([
                'success' => false,
                'message' => $message,
                'code' => $code,
            ], $status);
        }

        return back()->withErrors(['assignment' => $message])->with('flash', [
            'error' => $message,
        ]);
    }

    /**
     * Admin menetapkan/mengganti PIC lewat dropdown "Ubah PIC".
     */
    public function update(UpdateTicketAssignmentRequest $request, Ticket $ticket, TicketAssignmentService $assignmentService): RedirectResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);

        Gate::authorize('reassign', $ticket);

        $target = $request->validated('assigned_to') !== null
            ? User::query()->assignable()->findOrFail((int) $request->validated('assigned_to'))
            : null;

        $assignmentService->reassign($ticket, $target, $actor, $request->validated('note'));

        return back()->with('flash', [
            'success' => $target !== null
                ? "PIC tiket diubah ke {$target->name}."
                : 'PIC tiket berhasil dilepas.',
        ]);
    }

    /**
     * Admin melepas PIC (tiket kembali tanpa penanggung jawab).
     */
    public function destroy(Request $request, Ticket $ticket, TicketAssignmentService $assignmentService): RedirectResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);

        Gate::authorize('reassign', $ticket);

        $assignmentService->reassign($ticket, null, $actor, 'PIC dilepas oleh admin.');

        return back()->with('flash', [
            'success' => 'PIC tiket berhasil dilepas.',
        ]);
    }
}
