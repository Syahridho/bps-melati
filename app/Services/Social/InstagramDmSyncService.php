<?php

namespace App\Services\Social;

use App\Enums\CommentSkipReason;
use App\Models\CommentImportRun;
use App\Models\Setting;
use App\Models\User;
use App\Support\WibDate;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class InstagramDmSyncService
{
    public const CURSOR_KEY = 'social_import_instagram_dm_last_synced_at';

    public function __construct(
        private readonly MetaTokenService $metaTokens,
        private readonly InstagramDmService $dmService,
    ) {}

    /**
     * Sinkronkan DM Instagram dari endpoint /{page-id}/conversations (cadangan webhook).
     *
     * @return array{
     *     ok: bool,
     *     fetched: int,
     *     created: int,
     *     appended: int,
     *     reopened: int,
     *     echo: int,
     *     skipped: int,
     *     classifications: array<string, int>,
     *     skipped_reasons: array<string, int>,
     *     error: string|null
     * }
     */
    public function sync(?Carbon $since = null, bool $dryRun = false, ?User $actor = null, ?CommentImportRun $existingRun = null): array
    {
        $summary = [
            'ok' => true,
            'fetched' => 0,
            'created' => 0,
            'appended' => 0,
            'reopened' => 0,
            'echo' => 0,
            'skipped' => 0,
            'classifications' => [
                'pengaduan' => 0,
                'aspirasi' => 0,
                'permintaan_informasi' => 0,
            ],
            'skipped_reasons' => [
                CommentSkipReason::Duplicate->value => 0,
                CommentSkipReason::OwnAccount->value => 0,
                CommentSkipReason::OwnReply->value => 0,
                CommentSkipReason::IgnoredOnly->value => 0,
                CommentSkipReason::TooShort->value => 0,
                CommentSkipReason::TooFewWords->value => 0,
                CommentSkipReason::Unclassified->value => 0,
            ],
            'error' => null,
        ];

        $lock = Cache::lock(SocialCommentImporter::lockKey('instagram_dm'), CommentImportRun::LOCK_TIMEOUT_SECONDS);
        if (! $lock->get()) {
            $summary['ok'] = false;
            $summary['error'] = 'Sinkronisasi Instagram DM sedang berjalan.';

            return $summary;
        }

        $run = null;
        if (! $dryRun) {
            $run = $existingRun ?? CommentImportRun::create([
                'platform' => 'instagram_dm',
                'is_backfill' => false,
                'range_preset' => $since !== null ? 'custom' : 'latest',
                'since' => $since,
                'status' => 'running',
                'started_at' => now(),
                'triggered_by' => $actor !== null ? 'user:'.$actor->id : 'schedule',
                'trigger_source' => $actor !== null ? 'manual' : 'schedule',
                'user_id' => $actor?->id,
            ]);
        }

        try {
            $pageId = trim((string) config('services.meta.page_id', ''));
            $igUserId = trim((string) config('services.meta.ig_user_id', ''));
            $version = trim((string) config('services.meta.graph_version', 'v19.0'));
            $rawToken = trim((string) config('services.meta.page_token', ''));

            Log::info('[IG-DM-SYNC] Memulai sinkronisasi Instagram DM.', [
                'dry_run' => $dryRun,
                'has_page_id' => $pageId !== '',
                'has_ig_user_id' => $igUserId !== '',
                'has_page_token' => $rawToken !== '',
                'graph_version' => $version,
                'since' => $since?->toIso8601String(),
            ]);

            if ($pageId === '') {
                throw new \RuntimeException('META_PAGE_ID belum dikonfigurasi untuk mengambil percakapan Instagram DM.');
            }

            $token = $this->metaTokens->resolvePageToken($pageId);
            if ($token === null) {
                throw new \RuntimeException('Token akses Meta belum dikonfigurasi atau gagal me-resolve Page token.');
            }

            $cursorRaw = Setting::get(self::CURSOR_KEY);
            $effectiveSince = $since ?? (is_string($cursorRaw) && trim($cursorRaw) !== '' ? WibDate::parse($cursorRaw)->subMinutes(5) : null);

            $nextUrl = "https://graph.facebook.com/{$version}/{$pageId}/conversations";
            $query = [
                'platform' => 'instagram',
                'fields' => 'participants,updated_time,messages.limit(25){id,message,from,created_time,attachments}',
                'limit' => 25,
            ];

            $latestSeenAt = null;
            $maxPages = 20;

            for ($page = 0; $page < $maxPages && $nextUrl !== null; $page++) {
                $safeEndpoint = strtok($nextUrl, '?') ?: $nextUrl;
                Log::debug('[IG-DM-SYNC] Memanggil endpoint Graph API.', [
                    'page' => $page + 1,
                    'endpoint' => $safeEndpoint,
                ]);

                $response = Http::withToken($token)
                    ->retry(2, 300)
                    ->timeout(25)
                    ->get($nextUrl, $page === 0 ? $query : []);

                $graphError = $response->json('error');
                if ($response->failed() || is_array($graphError)) {
                    $errorMessage = $this->formatGraphError(is_array($graphError) ? $graphError : [], $response->status());
                    throw new \RuntimeException($errorMessage);
                }

                $conversations = $response->json('data', []);
                Log::debug('[IG-DM-SYNC] Respons Graph API diterima.', [
                    'page' => $page + 1,
                    'http_status' => $response->status(),
                    'conversations_count' => is_array($conversations) ? count($conversations) : 0,
                ]);
                if (! is_array($conversations) || $conversations === []) {
                    break;
                }

                foreach ($conversations as $conversation) {
                    if (! is_array($conversation)) {
                        continue;
                    }

                    $participants = is_array($conversation['participants']['data'] ?? null)
                        ? $conversation['participants']['data']
                        : [];
                    $participantMap = [];
                    $otherParticipantId = null;

                    $ownIgId = trim((string) config('services.meta.ig_user_id', ''));
                    $ownPageId = $pageId;

                    foreach ($participants as $participant) {
                        if (! is_array($participant)) {
                            continue;
                        }
                        $pId = trim((string) ($participant['id'] ?? ''));
                        if ($pId === '') {
                            continue;
                        }
                        $participantMap[$pId] = [
                            'username' => isset($participant['username']) ? ltrim(trim((string) $participant['username']), '@') : null,
                            'name' => isset($participant['name']) ? trim((string) $participant['name']) : null,
                        ];
                        if ($pId !== $ownIgId && $pId !== $ownPageId) {
                            $otherParticipantId = $pId;
                        }
                    }

                    $messages = is_array($conversation['messages']['data'] ?? null)
                        ? $conversation['messages']['data']
                        : [];

                    // Urutkan kronologis naik agar pesan pertama menjadi tiket induk dan pesan lanjutan menempel.
                    $messages = array_reverse($messages);

                    foreach ($messages as $msg) {
                        if (! is_array($msg)) {
                            continue;
                        }

                        $createdAt = isset($msg['created_time']) ? WibDate::parse((string) $msg['created_time']) : now();
                        if ($effectiveSince !== null && $createdAt->lte($effectiveSince)) {
                            continue;
                        }

                        if ($latestSeenAt === null || $createdAt->gt($latestSeenAt)) {
                            $latestSeenAt = $createdAt->copy();
                        }

                        $summary['fetched']++;

                        if ($dryRun) {
                            continue;
                        }

                        $fromId = trim((string) ($msg['from']['id'] ?? ''));
                        $fromInfo = $participantMap[$fromId] ?? [];

                        $event = [
                            'id' => $msg['id'] ?? null,
                            'sender' => [
                                'id' => $fromId,
                                'username' => $msg['from']['username'] ?? ($fromInfo['username'] ?? null),
                                'name' => $msg['from']['name'] ?? ($fromInfo['name'] ?? null),
                            ],
                            'recipient' => [
                                'id' => ($fromId === $ownIgId || $fromId === $ownPageId) ? ($otherParticipantId ?? '') : $ownIgId,
                            ],
                            'message' => $msg['message'] ?? '',
                            'attachments' => $msg['attachments'] ?? [],
                            'created_time' => $msg['created_time'] ?? null,
                        ];

                        $result = $this->dmService->ingest($event, $run?->id);
                        $status = $result['status'];
                        if (isset($summary[$status])) {
                            $summary[$status]++;
                        }

                        if ($status === 'created' && $result['classification'] !== null) {
                            $cls = (string) $result['classification'];
                            if (array_key_exists($cls, $summary['classifications'])) {
                                $summary['classifications'][$cls]++;
                            }
                        }

                        if (in_array($status, ['skipped', 'duplicate', 'echo'], true)) {
                            $summary['skipped']++;
                            $reasonKey = $result['skip_reason']?->value ?? CommentSkipReason::Unclassified->value;
                            if (array_key_exists($reasonKey, $summary['skipped_reasons'])) {
                                $summary['skipped_reasons'][$reasonKey]++;
                            }
                            Log::debug('[IG-DM-SYNC] Pesan dilewati.', [
                                'mid' => $msg['id'] ?? null,
                                'status' => $status,
                                'reason' => $result['reason'] ?? $reasonKey,
                            ]);
                        }
                    }
                }

                $nextRaw = $response->json('paging.next');
                $nextUrl = is_string($nextRaw) && $nextRaw !== '' ? $nextRaw : null;
            }

            if (! $dryRun) {
                $cursorToSave = $latestSeenAt ?? now();
                Setting::set(self::CURSOR_KEY, $cursorToSave->toIso8601String());

                if ($run !== null) {
                    $run->update([
                        'status' => 'success',
                        'finished_at' => now(),
                        'fetched' => $summary['fetched'],
                        'created' => $summary['created'],
                        'appended' => $summary['appended'],
                        'reopened' => $summary['reopened'],
                        'echo' => $summary['echo'],
                        'skipped' => $summary['skipped'],
                        'skipped_reasons' => $summary['skipped_reasons'],
                        'pengaduan_count' => $summary['classifications']['pengaduan'],
                        'aspirasi_count' => $summary['classifications']['aspirasi'],
                        'permintaan_informasi_count' => $summary['classifications']['permintaan_informasi'],
                        'thread_reply_count' => $summary['appended'] + $summary['reopened'],
                        'error_message' => null,
                    ]);
                    CommentImportRun::invalidateSummaryCache();
                }
            }

            Log::info('[IG-DM-SYNC] Sinkronisasi Instagram DM selesai.', [
                'dry_run' => $dryRun,
                'fetched' => $summary['fetched'],
                'created' => $summary['created'],
                'appended' => $summary['appended'],
                'reopened' => $summary['reopened'],
                'echo' => $summary['echo'],
                'skipped' => $summary['skipped'],
            ]);
        } catch (\Throwable $e) {
            $summary['ok'] = false;
            $summary['error'] = $e->getMessage();

            Log::warning('[IG-DM-SYNC] Sinkronisasi Instagram DM gagal.', [
                'error' => $e->getMessage(),
            ]);

            if (! $dryRun && $run !== null) {
                $run->update([
                    'status' => 'failed',
                    'finished_at' => now(),
                    'fetched' => $summary['fetched'],
                    'created' => $summary['created'],
                    'appended' => $summary['appended'],
                    'reopened' => $summary['reopened'],
                    'echo' => $summary['echo'],
                    'skipped' => $summary['skipped'],
                    'skipped_reasons' => $summary['skipped_reasons'],
                    'pengaduan_count' => $summary['classifications']['pengaduan'],
                    'aspirasi_count' => $summary['classifications']['aspirasi'],
                    'permintaan_informasi_count' => $summary['classifications']['permintaan_informasi'],
                    'thread_reply_count' => $summary['appended'] + $summary['reopened'],
                    'error_message' => Str::limit($e->getMessage(), 1000),
                ]);
                CommentImportRun::invalidateSummaryCache();
            }
        } finally {
            optional($lock)->release();
        }

        return $summary;
    }

    /**
     * @param  array<string, mixed>  $error
     */
    private function formatGraphError(array $error, int $httpStatus): string
    {
        $code = (int) ($error['code'] ?? 0);
        $message = trim((string) ($error['message'] ?? ''));

        Log::warning('[IG-DM-SYNC] Graph API error saat mengambil conversations.', [
            'http_status' => $httpStatus,
            'code' => $code,
            'subcode' => $error['error_subcode'] ?? null,
            'fbtrace_id' => $error['fbtrace_id'] ?? null,
            'message' => $message,
        ]);

        return match (true) {
            $code === 190 => 'Token kedaluwarsa atau tidak valid. Hubungkan ulang / perbarui META_PAGE_TOKEN.',
            in_array($code, [10, 200, 3], true) => 'Izin instagram_manage_messages belum diberikan atau app masih mode Development (pengirim harus terdaftar sebagai Instagram Tester).',
            in_array($code, [4, 17, 32, 613], true) || $httpStatus === 429 => 'Batas permintaan (rate limit) Meta tercapai. Coba lagi beberapa saat lagi.',
            default => $message !== '' ? "Gagal mengambil DM dari Meta (kode {$code}): {$message}" : "Gagal mengambil DM dari Meta (HTTP {$httpStatus}).",
        };
    }
}
