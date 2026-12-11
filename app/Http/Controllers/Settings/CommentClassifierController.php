<?php

namespace App\Http\Controllers\Settings;

use App\Actions\RecordSettingUpdateAudit;
use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\RunSocialImportRequest;
use App\Http\Requests\Settings\UpdateCommentClassifierRequest;
use App\Jobs\PrepareSocialBackfillJob;
use App\Jobs\ProcessSocialBackfillChunkJob;
use App\Jobs\RunSocialImportJob;
use App\Models\CommentImportRun;
use App\Services\AuditLogger;
use App\Services\Social\CommentClassifier;
use App\Services\Social\MetaTokenService;
use App\Services\Social\RuleRepository;
use App\Services\Social\SocialCommentImporter;
use App\Services\Social\YouTubeOAuthService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Inertia\Inertia;
use Inertia\Response;

class CommentClassifierController extends Controller
{
    public function __construct(private RuleRepository $repository) {}

    public function index(): Response
    {
        $rules = $this->repository->rules();

        return Inertia::render('settings/comment-classifier/index', [
            'rules' => $rules,
            'importStatuses' => $this->allPlatformStatuses(),
            'importSummary' => CommentImportRun::aggregateSummary(),
            'backfillConfig' => [
                'max_range_days' => max(1, (int) config('services.social_import.backfill.max_range_days', 730)),
                'default_max_comments' => max(1, (int) config('services.social_import.backfill.default_max_comments', 5000)),
                'max_comments_limit' => max(100, (int) config('services.social_import.backfill.max_comments_limit', 20000)),
            ],
            'youtubeConnection' => app(YouTubeOAuthService::class)->connectionSummary(),
            'metaConnection' => app(MetaTokenService::class)->summary(),
        ]);
    }

    public function update(UpdateCommentClassifierRequest $request): RedirectResponse
    {
        $validated = $request->validated();

        // Bangun aturan dari input (nested atau top-level).
        $keywords = $validated['keywords'] ?? [];
        foreach (['pengaduan', 'aspirasi', 'permintaan_informasi'] as $key) {
            if (isset($validated[$key]) && is_array($validated[$key]) && ! isset($keywords[$key])) {
                $keywords[$key] = $validated[$key];
            }
        }

        $keywordsClean = [];
        foreach (['pengaduan', 'aspirasi', 'permintaan_informasi'] as $key) {
            if (isset($keywords[$key])) {
                $keywordsClean[$key] = array_values(array_filter((array) $keywords[$key], fn ($v) => trim((string) $v) !== ''));
            }
        }

        $rules = [
            'min_length' => (int) $validated['min_length'],
            'min_words' => (int) $validated['min_words'],
            'fallback_when_uncertain' => (bool) ($validated['fallback_when_uncertain'] ?? false),
            'keywords' => $keywordsClean,
            'ignore' => array_values(array_filter((array) ($validated['ignore'] ?? []), fn ($v) => trim((string) $v) !== '')),
            'abbreviations' => $validated['abbreviations'] ?? [],
            'priority' => array_values(array_unique(array_filter((array) ($validated['priority'] ?? ['pengaduan', 'aspirasi', 'permintaan_informasi']), fn ($v) => trim((string) $v) !== ''))),
        ];

        // Ringkasan perubahan kata ditambah/dihapus.
        $oldRules = $this->repository->rules();
        $summary = $this->diffSummary($oldRules, $rules);

        $newRules = $this->repository->save($rules);

        app(RecordSettingUpdateAudit::class)->handle($request->user(), $request, ['comment_classifier']);

        AuditLogger::log(
            eventType: 'setting.comment_classifier_updated',
            category: 'setting',
            actor: $request->user(),
            meta: [
                'version' => $newRules['version'],
                'added' => $summary['added'],
                'removed' => $summary['removed'],
            ],
            severity: 'notice',
        );

        return redirect()->back()->with('flash', [
            'success' => 'Aturan klasifikasi komentar berhasil disimpan!',
        ]);
    }

    public function reset(Request $request): RedirectResponse
    {
        $this->repository->resetToDefault();

        app(RecordSettingUpdateAudit::class)->handle($request->user(), $request, ['comment_classifier']);

        AuditLogger::log(
            eventType: 'setting.comment_classifier_updated',
            category: 'setting',
            actor: $request->user(),
            meta: ['action' => 'reset_to_default', 'version' => $this->repository->version()],
            severity: 'notice',
        );

        return redirect()->back()->with('flash', [
            'success' => 'Aturan klasifikasi dikembalikan ke default.',
        ]);
    }

    public function test(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'text' => ['required', 'string', 'max:2000'],
        ], [
            'text.required' => 'Teks komentar wajib diisi.',
            'text.max' => 'Teks komentar maksimal 2000 karakter.',
        ]);

        $rules = $this->repository->rules();
        $result = app(CommentClassifier::class)->classify((string) $validated['text'], $rules);

        return response()->json([
            'jenis' => $result['jenis'],
            'alasan' => $result['alasan'],
            'teks_normal' => $result['teks_normal'],
        ]);
    }

    public function import(RunSocialImportRequest $request): JsonResponse
    {
        $platform = $request->validated('platform');
        $platforms = $platform === 'all' ? ['youtube', 'facebook', 'instagram', 'instagram_dm'] : [$platform];
        $range = $request->resolvedRange();
        $skipExisting = $request->has('skip_existing') ? $request->boolean('skip_existing') : true;
        $maxComments = (int) ($request->validated('max_comments') ?? config('services.social_import.backfill.default_max_comments', 5000));

        $dispatched = [];
        $locked = [];

        foreach ($platforms as $p) {
            if ($this->isPlatformLocked($p)) {
                $locked[] = $p;

                continue;
            }

            if ($p === 'instagram_dm') {
                $run = CommentImportRun::create([
                    'platform' => $p,
                    'is_backfill' => false,
                    'range_preset' => $range['preset'],
                    'since' => $range['since'],
                    'until' => $range['until'],
                    'status' => 'running',
                    'started_at' => now(),
                    'triggered_by' => 'user:'.$request->user()?->id,
                    'trigger_source' => 'manual',
                    'user_id' => $request->user()?->id,
                ]);

                RunSocialImportJob::dispatch($p, $request->user()?->id, $run->id, $range['since']?->toIso8601String());
            } elseif ($range['is_backfill']) {
                $run = CommentImportRun::create([
                    'platform' => $p,
                    'is_backfill' => true,
                    'range_preset' => $range['preset'],
                    'since' => $range['since'],
                    'until' => $range['until'],
                    'skip_existing' => $skipExisting,
                    'max_comments' => $maxComments,
                    'status' => 'queued',
                    'started_at' => now(),
                    'triggered_by' => 'user:'.$request->user()?->id,
                    'trigger_source' => 'manual',
                    'user_id' => $request->user()?->id,
                ]);

                PrepareSocialBackfillJob::dispatch($run->id);
            } else {
                CommentImportRun::create([
                    'platform' => $p,
                    'is_backfill' => false,
                    'range_preset' => 'latest',
                    'status' => 'running',
                    'started_at' => now(),
                    'triggered_by' => 'user:'.$request->user()?->id,
                    'trigger_source' => 'manual',
                    'user_id' => $request->user()?->id,
                ]);

                RunSocialImportJob::dispatch($p, $request->user()?->id);
            }

            $dispatched[] = $p;
        }

        if ($dispatched === []) {
            $label = $platform === 'all' ? 'semua platform' : $this->platformLabel($platform);

            return response()->json([
                'message' => "Impor {$label} sedang berjalan.",
                'locked' => $locked,
            ], 409);
        }

        AuditLogger::log(
            eventType: $range['is_backfill'] ? 'social_import.backfill_triggered' : 'social_import.triggered',
            category: 'setting',
            actor: $request->user(),
            meta: [
                'platform' => $platform,
                'preset' => $range['preset'],
                'since' => $range['since']?->toIso8601String(),
                'until' => $range['until']?->toIso8601String(),
                'skip_existing' => $skipExisting,
                'max_comments' => $maxComments,
                'dispatched' => $dispatched,
                'locked' => $locked,
            ],
            severity: 'info',
        );

        return response()->json([
            'message' => $range['is_backfill'] ? 'Impor historis dijadwalkan di background.' : 'Impor komentar dijadwalkan.',
            'dispatched' => $dispatched,
            'locked' => $locked,
            'statuses' => $this->allPlatformStatuses(),
            'history' => CommentImportRun::recentHistory(),
            'summary' => CommentImportRun::aggregateSummary(),
        ]);
    }

    public function importStatus(): JsonResponse
    {
        return response()->json([
            'statuses' => $this->allPlatformStatuses(),
            'history' => CommentImportRun::recentHistory(),
        ]);
    }

    public function importSummary(Request $request): JsonResponse
    {
        $period = (string) $request->query('period', '7d');
        $platform = (string) $request->query('platform', 'all');
        $source = (string) $request->query('source', 'all');

        return response()->json([
            'summary' => CommentImportRun::aggregateSummary($period, $platform, $source),
        ]);
    }

    public function importHistory(Request $request): JsonResponse
    {
        $platform = (string) $request->query('platform', 'all');
        $source = (string) $request->query('source', 'all');
        $status = (string) $request->query('status', 'all');
        $perPage = (int) $request->query('per_page', 10);

        return response()->json([
            'history' => CommentImportRun::paginatedHistory($platform, $source, $status, $perPage),
        ]);
    }

    public function cancelImport(Request $request, CommentImportRun $run): JsonResponse
    {
        abort_unless($request->user()?->isAdmin() ?? false, 403);

        if (! in_array($run->status, ['queued', 'running'], true)) {
            return response()->json([
                'message' => 'Proses impor ini sudah tidak berjalan.',
            ], 422);
        }

        $updates = ['cancel_requested_at' => now()];
        if ($run->status === 'queued') {
            $updates['status'] = 'cancelled';
            $updates['finished_at'] = now();
        }

        $run->update($updates);

        AuditLogger::log(
            eventType: 'social_import.backfill_cancelled',
            category: 'setting',
            actor: $request->user(),
            meta: ['run_id' => $run->id, 'platform' => $run->platform],
        );

        return response()->json([
            'message' => 'Pembatalan impor dicatat.',
            'statuses' => $this->allPlatformStatuses(),
            'history' => CommentImportRun::recentHistory(),
        ]);
    }

    public function resumeImport(Request $request, CommentImportRun $run): JsonResponse
    {
        abort_unless($request->user()?->isAdmin() ?? false, 403);

        if (! $run->canResume()) {
            return response()->json([
                'message' => 'Proses impor ini tidak dapat dilanjutkan.',
            ], 422);
        }

        if ($this->isPlatformLocked($run->platform)) {
            return response()->json([
                'message' => "Impor {$this->platformLabel($run->platform)} sedang berjalan.",
            ], 409);
        }

        $run->update([
            'status' => 'queued',
            'error_message' => null,
            'cancel_requested_at' => null,
            'finished_at' => null,
        ]);

        ProcessSocialBackfillChunkJob::dispatch($run->id);

        AuditLogger::log(
            eventType: 'social_import.backfill_resumed',
            category: 'setting',
            actor: $request->user(),
            meta: [
                'run_id' => $run->id,
                'platform' => $run->platform,
                'offset' => $run->cursor_state['offset'] ?? 0,
            ],
        );

        return response()->json([
            'message' => 'Impor historis dilanjutkan dari titik terakhir.',
            'statuses' => $this->allPlatformStatuses(),
            'history' => CommentImportRun::recentHistory(),
        ]);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function allPlatformStatuses(): array
    {
        return [
            'youtube' => CommentImportRun::statusPayloadFor('youtube'),
            'facebook' => CommentImportRun::statusPayloadFor('facebook'),
            'instagram' => CommentImportRun::statusPayloadFor('instagram'),
            'instagram_dm' => CommentImportRun::statusPayloadFor('instagram_dm'),
        ];
    }

    private function isPlatformLocked(string $platform): bool
    {
        $lock = Cache::lock(SocialCommentImporter::lockKey($platform), 1);
        if (! $lock->get()) {
            return true;
        }
        $lock->release();

        $latest = CommentImportRun::query()
            ->where('platform', $platform)
            ->latest('id')
            ->first();

        return $latest !== null && in_array($latest->status, ['queued', 'running'], true) && ! $latest->isStaleRunning();
    }

    private function platformLabel(string $platform): string
    {
        return match ($platform) {
            'youtube' => 'YouTube',
            'facebook' => 'Facebook',
            'instagram' => 'Instagram',
            'instagram_dm' => 'Instagram DM',
            default => ucfirst($platform),
        };
    }

    /**
     * @return array{added: array<string, array<int, string>>, removed: array<string, array<int, string>>}
     */
    protected function diffSummary(array $old, array $new): array
    {
        $added = [];
        $removed = [];

        foreach (['pengaduan', 'aspirasi', 'permintaan_informasi'] as $cat) {
            $oldList = (array) ($old['keywords'][$cat] ?? []);
            $newList = (array) ($new['keywords'][$cat] ?? $new[$cat] ?? []);
            $added[$cat] = array_values(array_diff($newList, $oldList));
            $removed[$cat] = array_values(array_diff($oldList, $newList));
        }

        $oldIgnore = (array) ($old['ignore'] ?? []);
        $newIgnore = (array) ($new['ignore'] ?? []);
        $added['ignore'] = array_values(array_diff($newIgnore, $oldIgnore));
        $removed['ignore'] = array_values(array_diff($oldIgnore, $newIgnore));

        return ['added' => $added, 'removed' => $removed];
    }
}
