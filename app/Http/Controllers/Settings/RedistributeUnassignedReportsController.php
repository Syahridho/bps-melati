<?php

namespace App\Http\Controllers\Settings;

use App\Actions\RedistributeUnassignedReports;
use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\RedistributeUnassignedReportsRequest;
use App\Jobs\RedistributeUnassignedReportsJob;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Cache;

class RedistributeUnassignedReportsController extends Controller
{
    private const DISPATCH_LOCK = 'redistribute-unassigned-reports:dispatch';

    /**
     * Mulai pembagian laporan tanpa PIC. Pekerjaan berat dijalankan di queue.
     */
    public function store(
        RedistributeUnassignedReportsRequest $request,
        RedistributeUnassignedReports $action,
    ): RedirectResponse {
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);

        $operatorIds = array_map('intval', $request->validated('operator_ids'));

        $dispatchLock = Cache::lock(self::DISPATCH_LOCK, 10);

        if (! $dispatchLock->get()) {
            return back()->withErrors([
                'operator_ids' => 'Proses pembagian laporan sedang disiapkan. Coba lagi sebentar lagi.',
            ]);
        }

        try {
            $current = (array) Cache::get(RedistributeUnassignedReportsJob::PROGRESS_KEY, []);

            if (in_array($current['state'] ?? null, ['queued', 'running'], true)) {
                return back()->withErrors([
                    'operator_ids' => 'Proses pembagian laporan masih berjalan. Tunggu hingga selesai.',
                ]);
            }

            if ($action->eligibleCount() === 0) {
                return back()->withErrors([
                    'operator_ids' => 'Tidak ada laporan tanpa PIC yang perlu dibagi.',
                ]);
            }

            Cache::put(RedistributeUnassignedReportsJob::PROGRESS_KEY, [
                'state' => 'queued',
                'total' => null,
                'processed' => 0,
                'assigned' => 0,
                'per_operator' => [],
                'started_at' => now()->toIso8601String(),
                'finished_at' => null,
                'message' => null,
            ], RedistributeUnassignedReportsJob::PROGRESS_TTL);

            RedistributeUnassignedReportsJob::dispatch($operatorIds, (int) $actor->id);
        } finally {
            $dispatchLock->release();
        }

        return back()->with('flash', [
            'success' => 'Pembagian laporan dimulai. Progres akan tampil pada dialog.',
        ]);
    }

    /**
     * Status proses pembagian untuk polling dialog (JSON, bukan Inertia).
     */
    public function status(RedistributeUnassignedReports $action): JsonResponse
    {
        $progress = (array) Cache::get(RedistributeUnassignedReportsJob::PROGRESS_KEY, []);

        return response()->json(array_merge([
            'state' => 'idle',
            'total' => null,
            'processed' => 0,
            'assigned' => 0,
            'per_operator' => [],
            'started_at' => null,
            'finished_at' => null,
            'message' => null,
        ], $progress, [
            'unassigned_count' => $action->eligibleCount(),
        ]));
    }
}
