<?php

namespace App\Services\Social;

use App\Models\CommentImportRun;
use App\Models\Setting;
use App\Models\User;
use App\Support\WibDate;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class FacebookDmSyncService
{
    public const CURSOR_KEY = 'social_import_facebook_dm_last_synced_at';

    public function __construct(
        private readonly MetaTokenService $metaTokens,
        private readonly FacebookDmService $dmService,
    ) {}

    /**
     * Sinkronkan DM Facebook Messenger dari endpoint /{page-id}/conversations?platform=messenger.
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
            'classifications' => [],
            'skipped_reasons' => [],
            'error' => null,
        ];

        $pageId = trim((string) config('services.meta.page_id', ''));
        $version = trim((string) config('services.meta.graph_version', 'v19.0'));

        Log::info('[FB-DM-SYNC] Memulai sinkronisasi Facebook DM (Messenger).', [
            'has_page_id' => $pageId !== '',
            'has_page_token_config' => trim((string) config('services.meta.page_token', '')) !== '',
            'graph_version' => $version,
            'since' => $since?->toIso8601String(),
            'dry_run' => $dryRun,
        ]);

        $lock = Cache::lock(SocialCommentImporter::lockKey('facebook_dm'), CommentImportRun::LOCK_TIMEOUT_SECONDS);
        if (! $lock->get()) {
            $summary['ok'] = false;
            $summary['error'] = 'Sinkronisasi Facebook DM sedang berjalan.';

            return $summary;
        }

        $run = null;
        if (! $dryRun) {
            $run = $existingRun ?? CommentImportRun::create([
                'platform' => 'facebook_dm',
                'status' => 'running',
                'started_at' => now(),
                'triggered_by' => $actor ? 'user:'.$actor->id : 'schedule',
                'trigger_source' => $actor ? 'manual' : 'schedule',
                'user_id' => $actor?->id,
            ]);
        }

        try {
            $channel = CommentImportRun::resolveChannelFor('facebook_dm', true);
            if ($channel === null || $pageId === '') {
                throw new \RuntimeException('Integrasi Facebook belum diatur atau token Page kosong. Atur di Pengaturan > Integrasi.');
            }

            $pageToken = $this->metaTokens->resolvePageToken($pageId);
            if ($pageToken === null || $pageToken === '') {
                throw new \RuntimeException('Integrasi Facebook belum diatur atau token Page kosong. Atur di Pengaturan > Integrasi.');
            }

            $storedCursor = Setting::get(self::CURSOR_KEY);
            $effectiveSince = $since ?? ($storedCursor ? WibDate::parse((string) $storedCursor) : null);

            $maxPages = 10;
            $nextUrl = "https://graph.facebook.com/{$version}/{$pageId}/conversations";
            $params = [
                'platform' => 'messenger',
                'fields' => 'id,updated_time,participants,messages.limit(25){id,message,from,to,created_time,attachments}',
                'limit' => 25,
            ];

            $latestSeenAt = null;
            $isFirstRequest = true;

            for ($page = 0; $page < $maxPages && $nextUrl !== null; $page++) {
                $response = $this->requestWithBackoff($pageToken, $nextUrl, $isFirstRequest ? $params : []);
                $isFirstRequest = false;

                $graphError = $response->json('error');
                if ($response->failed() || is_array($graphError)) {
                    $errorMessage = $this->formatGraphError(is_array($graphError) ? $graphError : [], $response->status());
                    throw new \RuntimeException($errorMessage);
                }

                $conversations = $response->json('data', []);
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

                    foreach ($participants as $participant) {
                        if (! is_array($participant)) {
                            continue;
                        }
                        $pId = trim((string) ($participant['id'] ?? ''));
                        if ($pId === '') {
                            continue;
                        }
                        $participantMap[$pId] = [
                            'name' => isset($participant['name']) ? trim((string) $participant['name']) : null,
                        ];
                        if ($pId !== $pageId) {
                            $otherParticipantId = $pId;
                        }
                    }

                    $messages = is_array($conversation['messages']['data'] ?? null)
                        ? $conversation['messages']['data']
                        : [];

                    // Urutkan kronologis naik agar pesan pertama membuat tiket dan pesan lanjutan menempel.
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
                        $toData = is_array($msg['to']['data'][0] ?? null) ? $msg['to']['data'][0] : [];
                        $recipientId = trim((string) ($toData['id'] ?? ($fromId === $pageId ? ($otherParticipantId ?? '') : $pageId)));

                        $event = [
                            'id' => $msg['id'] ?? null,
                            'sender' => [
                                'id' => $fromId,
                                'name' => $msg['from']['name'] ?? ($fromInfo['name'] ?? null),
                            ],
                            'recipient' => [
                                'id' => $recipientId,
                            ],
                            'message' => $msg['message'] ?? '',
                            'attachments' => $msg['attachments'] ?? [],
                            'created_time' => $msg['created_time'] ?? null,
                        ];

                        $res = $this->dmService->ingest($event, $run?->id, false);
                        $status = $res['status'];

                        if ($status === 'created') {
                            $summary['created']++;
                            $cls = (string) ($res['classification'] ?? 'permintaan_informasi');
                            $summary['classifications'][$cls] = ($summary['classifications'][$cls] ?? 0) + 1;
                        } elseif ($status === 'appended') {
                            $summary['appended']++;
                        } elseif ($status === 'reopened') {
                            $summary['reopened']++;
                        } elseif ($status === 'echo') {
                            $summary['echo']++;
                        } else {
                            $summary['skipped']++;
                            $reasonKey = $res['skip_reason']?->value ?? ($status === 'duplicate' ? 'duplicate' : 'unclassified');
                            $summary['skipped_reasons'][$reasonKey] = ($summary['skipped_reasons'][$reasonKey] ?? 0) + 1;
                        }
                    }
                }

                $nextUrl = is_string($response->json('paging.next')) && $response->json('paging.next') !== ''
                    ? (string) $response->json('paging.next')
                    : null;
            }

            if (! $dryRun && $latestSeenAt !== null && $since === null) {
                Setting::set(self::CURSOR_KEY, $latestSeenAt->toIso8601String());
            }

            $run?->update([
                'status' => 'success',
                'finished_at' => now(),
                'fetched' => $summary['fetched'],
                'created' => $summary['created'],
                'appended' => $summary['appended'],
                'reopened' => $summary['reopened'],
                'echo' => $summary['echo'],
                'skipped' => $summary['skipped'],
                'classifications' => $summary['classifications'],
                'skipped_reasons' => $summary['skipped_reasons'],
                'error_message' => null,
            ]);

            Log::info('[FB-DM-SYNC] Sinkronisasi Facebook DM selesai.', [
                'fetched' => $summary['fetched'],
                'created' => $summary['created'],
                'appended' => $summary['appended'],
                'echo' => $summary['echo'],
                'skipped' => $summary['skipped'],
            ]);
        } catch (\Throwable $e) {
            $summary['ok'] = false;
            $summary['error'] = Str::limit($e->getMessage(), 1000);

            $run?->update([
                'status' => 'failed',
                'finished_at' => now(),
                'fetched' => $summary['fetched'],
                'created' => $summary['created'],
                'appended' => $summary['appended'],
                'reopened' => $summary['reopened'],
                'echo' => $summary['echo'],
                'skipped' => $summary['skipped'],
                'classifications' => $summary['classifications'],
                'skipped_reasons' => $summary['skipped_reasons'],
                'error_message' => $summary['error'],
            ]);

            Log::warning('[FB-DM-SYNC] Sinkronisasi Facebook DM gagal.', [
                'error' => $summary['error'],
            ]);
        } finally {
            $lock->release();
        }

        return $summary;
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function requestWithBackoff(string $pageToken, string $url, array $params): Response
    {
        $maxAttempts = 3;
        $attempt = 0;

        while (true) {
            $attempt++;
            $response = Http::withToken($pageToken)
                ->acceptJson()
                ->connectTimeout(5)
                ->timeout(20)
                ->get($url, $params);

            $status = $response->status();
            $code = (int) ($response->json('error.code') ?? 0);
            $retryable = $status === 429 || $status >= 500 || in_array($code, [1, 2, 4, 17, 32, 613], true);

            if (! $retryable || $attempt >= $maxAttempts) {
                return $response;
            }

            usleep($attempt * 200_000);
        }
    }

    /**
     * @param  array<string, mixed>  $error
     */
    private function formatGraphError(array $error, int $httpStatus): string
    {
        $code = isset($error['code']) ? (int) $error['code'] : $httpStatus;
        $subcode = isset($error['error_subcode']) ? (int) $error['error_subcode'] : null;
        $rawMessage = trim((string) ($error['message'] ?? ''));

        Log::warning('[FB-DM-SYNC] Graph API error saat mengambil conversations Messenger.', [
            'http_status' => $httpStatus,
            'error_code' => $code,
            'error_subcode' => $subcode,
            'message' => Str::limit($rawMessage, 300),
        ]);

        if ($code === 190) {
            $this->metaTokens->forgetPageToken();
            $this->metaTokens->markInvalid('190', 'Token akses Meta kedaluwarsa saat mengambil Facebook DM.');

            return 'Token akses Meta kedaluwarsa atau tidak valid (kode 190). Perbarui META_PAGE_TOKEN.';
        }

        if (in_array($code, [3, 10, 200], true)) {
            return 'Izin Messenger (pages_messaging / pages_read_engagement) belum diberikan atau aplikasi Meta belum memiliki akses (kode '.$code.').';
        }

        return $rawMessage !== ''
            ? "Graph API menolak permintaan Facebook DM (kode {$code}): {$rawMessage}"
            : "Gagal mengambil Facebook DM dari Graph API (HTTP {$httpStatus}).";
    }
}
