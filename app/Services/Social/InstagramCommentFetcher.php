<?php

namespace App\Services\Social;

use App\Support\WibDate;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class InstagramCommentFetcher implements SocialCommentFetcher
{
    public function platform(): string
    {
        return 'instagram';
    }

    public function fetchNewComments(?Carbon $since): array
    {
        $igUserId = (string) config('services.meta.ig_user_id');
        $token = (string) config('services.meta.page_token');

        if ($igUserId === '' || $token === '') {
            Log::warning('Impor Instagram dilewati: kredensial belum lengkap.', ['platform' => 'instagram']);

            return [];
        }

        $lookbackDays = max(1, (int) config('services.social_import.media_lookback_days', 30));
        $cutoff = now()->subDays($lookbackDays)->startOfDay();

        $result = [];
        $seen = [];

        $mediaItems = $this->fetchMedia($igUserId, $token, $cutoff);

        foreach ($mediaItems as $media) {
            $mediaId = (string) ($media['id'] ?? '');
            if ($mediaId === '') {
                continue;
            }

            $mediaPermalink = $media['permalink'] ?? null;

            $comments = $this->fetchComments($mediaId, $token);

            foreach ($comments as $comment) {
                $commentId = (string) ($comment['id'] ?? '');
                if ($commentId === '' || isset($seen[$commentId])) {
                    continue;
                }

                $seen[$commentId] = true;
                $this->appendComment($result, $comment, $mediaId, $mediaPermalink, $since, null);

                // Balasan yang ikut dalam payload comments (jika ada) diimpor juga.
                $nestedReplies = [];
                if (isset($comment['replies']['data']) && is_array($comment['replies']['data'])) {
                    $nestedReplies = array_values(array_filter($comment['replies']['data'], 'is_array'));
                }

                foreach ($nestedReplies as $reply) {
                    $replyId = (string) ($reply['id'] ?? '');
                    if ($replyId === '' || isset($seen[$replyId])) {
                        continue;
                    }

                    $seen[$replyId] = true;
                    $this->appendComment($result, $reply, $mediaId, $mediaPermalink, $since, $commentId);
                }

                // Paginasi balasan melalui endpoint replies.
                foreach ($this->fetchReplies($commentId, $token) as $reply) {
                    $replyId = (string) ($reply['id'] ?? '');
                    if ($replyId === '' || isset($seen[$replyId])) {
                        continue;
                    }

                    $seen[$replyId] = true;
                    $this->appendComment($result, $reply, $mediaId, $mediaPermalink, $since, $commentId);
                }
            }
        }

        return $result;
    }

    /**
     * Temukan media Instagram untuk impor historis.
     * Media yang lebih tua dari $since tetap disertakan (hingga batas buffer) karena
     * komentar baru bisa masuk pada postingan lama; filter waktu diterapkan pada waktu KOMENTAR.
     *
     * @return list<array{id: string, permalink: string|null}>
     */
    public function discoverHistoricalMedia(Carbon $since, Carbon $until, int $maxMedia = 500): array
    {
        $igUserId = (string) config('services.meta.ig_user_id');
        $token = (string) config('services.meta.page_token');

        if ($igUserId === '' || $token === '') {
            throw new SocialApiException('Kredensial Instagram (META_IG_USER_ID / META_PAGE_TOKEN) belum lengkap.', 'missing_credentials', false);
        }

        $mediaBufferCutoff = $since->copy()->subDays(90)->startOfDay();
        $items = [];
        $after = null;

        for ($page = 0; $page < 30 && count($items) < $maxMedia; $page++) {
            $query = [
                'fields' => 'id,permalink,timestamp',
                'limit' => 50,
            ];
            if ($after !== null) {
                $query['after'] = $after;
            }

            $response = $this->get("{$igUserId}/media", $query, $token);
            if ($response->failed()) {
                $this->throwGraphError($response);
            }

            $data = $response->json('data', []);
            if (! is_array($data) || $data === []) {
                break;
            }

            $stop = false;
            foreach ($data as $media) {
                if (! is_array($media)) {
                    continue;
                }
                $mediaId = (string) ($media['id'] ?? '');
                if ($mediaId === '') {
                    continue;
                }

                $timestamp = (string) ($media['timestamp'] ?? '');
                if ($timestamp !== '') {
                    try {
                        $mediaTime = WibDate::parse($timestamp);
                        if ($mediaTime->lt($mediaBufferCutoff)) {
                            $stop = true;

                            continue;
                        }
                    } catch (\Throwable) {
                        // Tetap sertakan bila timestamp tidak terbaca.
                    }
                }

                $items[] = [
                    'id' => $mediaId,
                    'permalink' => isset($media['permalink']) ? (string) $media['permalink'] : null,
                ];

                if (count($items) >= $maxMedia) {
                    break;
                }
            }

            $after = $this->nextCursor($response);
            if ($after === null || $stop) {
                break;
            }
        }

        return $items;
    }

    /**
     * Ambil komentar dan balasan pada satu media Instagram dalam rentang waktu KOMENTAR.
     *
     * @return list<NormalizedSocialComment>
     */
    public function fetchMediaCommentsInRange(string $mediaId, ?string $mediaPermalink, Carbon $since, Carbon $until, int $maxComments = 5000): array
    {
        $token = (string) config('services.meta.page_token');
        if ($token === '') {
            throw new SocialApiException('META_PAGE_TOKEN belum dikonfigurasi.', 'missing_credentials', false);
        }

        $result = [];
        $seen = [];

        foreach ($this->fetchComments($mediaId, $token) as $comment) {
            if (count($result) >= $maxComments) {
                break;
            }

            $commentId = (string) ($comment['id'] ?? '');
            if ($commentId === '' || isset($seen[$commentId])) {
                continue;
            }
            $seen[$commentId] = true;

            $this->appendCommentInRange($result, $comment, $mediaId, $mediaPermalink, $since, $until, null);

            $nestedReplies = isset($comment['replies']['data']) && is_array($comment['replies']['data'])
                ? array_values(array_filter($comment['replies']['data'], 'is_array'))
                : [];

            foreach ($nestedReplies as $reply) {
                $replyId = (string) ($reply['id'] ?? '');
                if ($replyId === '' || isset($seen[$replyId])) {
                    continue;
                }
                $seen[$replyId] = true;
                $this->appendCommentInRange($result, $reply, $mediaId, $mediaPermalink, $since, $until, $commentId);
            }

            foreach ($this->fetchReplies($commentId, $token) as $reply) {
                $replyId = (string) ($reply['id'] ?? '');
                if ($replyId === '' || isset($seen[$replyId])) {
                    continue;
                }
                $seen[$replyId] = true;
                $this->appendCommentInRange($result, $reply, $mediaId, $mediaPermalink, $since, $until, $commentId);
            }
        }

        return $result;
    }

    /**
     * @param  list<NormalizedSocialComment>  $result
     * @param  array<string, mixed>  $comment
     */
    private function appendCommentInRange(
        array &$result,
        array $comment,
        string $mediaId,
        ?string $mediaPermalink,
        Carbon $since,
        Carbon $until,
        ?string $parentCommentId,
    ): void {
        $text = trim((string) ($comment['text'] ?? ''));
        $commentId = (string) ($comment['id'] ?? '');
        if ($text === '' || $commentId === '') {
            return;
        }

        $occurredAt = WibDate::parse((string) ($comment['timestamp'] ?? now()->toIso8601String()));
        if ($occurredAt->lt($since) || $occurredAt->gt($until)) {
            return;
        }

        $username = $comment['username'] ?? null;
        $parent = trim((string) ($comment['parent_id'] ?? ($parentCommentId ?? '')));

        $result[] = new NormalizedSocialComment(
            platform: 'instagram',
            externalId: $commentId,
            externalParentId: $mediaId,
            externalPermalink: $mediaPermalink,
            externalAuthorHandle: $username !== null ? (string) $username : null,
            authorName: $username !== null ? (string) $username : null,
            content: $text,
            occurredAt: $occurredAt,
            parentCommentId: $parent !== '' ? $parent : $parentCommentId,
        );
    }

    /**
     * Ambil root komentar dan seluruh balasannya (paginated) untuk sinkronisasi satu thread.
     *
     * @return array{
     *     ok: bool,
     *     root_deleted: bool,
     *     root: array<string, mixed>|null,
     *     replies: list<array<string, mixed>>
     * }
     */
    public function fetchThread(string $rootCommentId): array
    {
        $token = trim((string) config('services.meta.page_token', ''));
        $rootCommentId = trim($rootCommentId);
        if ($token === '' || $rootCommentId === '') {
            return ['ok' => false, 'root_deleted' => false, 'root' => null, 'replies' => []];
        }

        try {
            $rootResponse = $this->get($rootCommentId, [
                'fields' => 'id,text,username,timestamp,parent_id',
            ], $token);
        } catch (\Throwable $e) {
            $rootResponse = $e instanceof RequestException ? $e->response : null;
            if (! $rootResponse instanceof Response) {
                Log::warning('Gagal mengambil root komentar Instagram untuk sinkronisasi thread.', [
                    'platform' => 'instagram',
                    'comment_id' => $rootCommentId,
                    'error' => $e->getMessage(),
                ]);

                return ['ok' => false, 'root_deleted' => false, 'root' => null, 'replies' => []];
            }
        }

        if ($rootResponse->failed()) {
            $errorCode = (int) $rootResponse->json('error.code', 0);
            $errorSubcode = (int) $rootResponse->json('error.error_subcode', 0);
            if ($rootResponse->status() === 404 || ($errorCode === 100 && $errorSubcode === 33)) {
                return ['ok' => true, 'root_deleted' => true, 'root' => null, 'replies' => []];
            }

            $this->logGraphError('instagram', $rootResponse);

            return ['ok' => false, 'root_deleted' => false, 'root' => null, 'replies' => []];
        }

        $rootData = $rootResponse->json();
        if (! is_array($rootData)) {
            return ['ok' => false, 'root_deleted' => false, 'root' => null, 'replies' => []];
        }

        $items = [];
        $after = null;
        $pages = 0;

        do {
            $query = [
                'fields' => 'id,text,username,timestamp,parent_id',
                'limit' => 100,
            ];
            if ($after !== null) {
                $query['after'] = $after;
            }

            try {
                $response = $this->get("{$rootCommentId}/replies", $query, $token);
            } catch (\Throwable $e) {
                Log::warning('Gagal mengambil balasan thread Instagram.', [
                    'platform' => 'instagram',
                    'comment_id' => $rootCommentId,
                    'error' => $e->getMessage(),
                ]);

                return ['ok' => false, 'root_deleted' => false, 'root' => $rootData, 'replies' => $items];
            }

            if ($response->failed()) {
                $this->logGraphError('instagram', $response);

                return ['ok' => false, 'root_deleted' => false, 'root' => $rootData, 'replies' => $items];
            }

            $data = $response->json('data', []);
            if (! is_array($data)) {
                break;
            }

            foreach ($data as $reply) {
                if (is_array($reply)) {
                    $items[] = $reply;
                }
            }

            $after = $this->nextCursor($response);
            $pages++;
        } while ($after !== null && $pages < 50);

        return ['ok' => true, 'root_deleted' => false, 'root' => $rootData, 'replies' => $items];
    }

    /**
     * Fallback/backfill: ambil metadata satu komentar langsung dari Graph API.
     *
     * @return array<string, mixed>|null
     */
    public function fetchComment(string $commentId): ?array
    {
        $token = trim((string) config('services.meta.page_token', ''));
        if ($token === '' || trim($commentId) === '') {
            return null;
        }

        try {
            $response = $this->get($commentId, [
                'fields' => 'username,text,parent_id',
            ], $token);
        } catch (\Throwable $e) {
            Log::warning('Gagal mengambil metadata komentar Instagram.', [
                'platform' => 'instagram',
                'comment_id' => $commentId,
                'error' => $e->getMessage(),
            ]);

            return null;
        }

        if ($response->failed()) {
            $this->logGraphError('instagram', $response);

            return null;
        }

        $data = $response->json();

        return is_array($data) ? $data : null;
    }

    /**
     * @param  list<NormalizedSocialComment>  $result
     * @param  array<string, mixed>  $comment
     */
    private function appendComment(
        array &$result,
        array $comment,
        string $mediaId,
        ?string $mediaPermalink,
        ?Carbon $since,
        ?string $parentCommentId,
    ): void {
        $text = trim((string) ($comment['text'] ?? ''));
        $commentId = (string) ($comment['id'] ?? '');
        if ($text === '' || $commentId === '') {
            return;
        }

        $occurredAt = WibDate::parse((string) ($comment['timestamp'] ?? now()->toIso8601String()));
        if ($since !== null && $occurredAt->lessThanOrEqualTo($since)) {
            return;
        }

        $username = $comment['username'] ?? null;
        $parent = trim((string) ($comment['parent_id'] ?? ($parentCommentId ?? '')));

        $result[] = new NormalizedSocialComment(
            platform: 'instagram',
            externalId: $commentId,
            externalParentId: $mediaId,
            externalPermalink: $mediaPermalink,
            externalAuthorHandle: $username !== null ? (string) $username : null,
            authorName: $username !== null ? (string) $username : null,
            content: $text,
            occurredAt: $occurredAt,
            parentCommentId: $parent !== '' ? $parent : ($parentCommentId !== null ? $parentCommentId : null),
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function fetchMedia(string $igUserId, string $token, Carbon $cutoff): array
    {
        $items = [];
        $after = null;
        $pages = 0;

        do {
            $query = [
                'fields' => 'id,caption,timestamp,permalink',
                'limit' => 50,
            ];
            if ($after !== null) {
                $query['after'] = $after;
            }

            try {
                $response = $this->get("{$igUserId}/media", $query, $token);
            } catch (\Throwable $e) {
                $response = $e instanceof RequestException ? $e->response : null;
                if ($response instanceof Response && $response->failed()) {
                    $this->throwGraphError($response);
                }

                Log::warning('Gagal menghubungi Instagram Graph API.', [
                    'platform' => 'instagram',
                    'error' => $e->getMessage(),
                ]);

                return $items;
            }

            if ($response->failed()) {
                $this->throwGraphError($response);
            }

            $data = $response->json('data', []);
            if (! is_array($data)) {
                break;
            }

            $stop = false;
            foreach ($data as $media) {
                if (! is_array($media)) {
                    continue;
                }

                $timestamp = (string) ($media['timestamp'] ?? '');
                if ($timestamp !== '') {
                    try {
                        $occurredAt = WibDate::parse($timestamp);
                        if ($occurredAt->lt($cutoff)) {
                            $stop = true;

                            continue;
                        }
                    } catch (\Throwable) {
                        // Timestamp tidak bisa diparse: tetap proses media ini.
                    }
                }

                $items[] = $media;
            }

            $after = $this->nextCursor($response);
            $pages++;
        } while ($after !== null && ! $stop && $pages < 10);

        return $items;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function fetchComments(string $mediaId, string $token): array
    {
        $items = [];
        $after = null;
        $pages = 0;

        do {
            $query = [
                'fields' => 'id,text,username,timestamp,parent_id,replies{id,text,username,timestamp,parent_id}',
                'limit' => 100,
            ];
            if ($after !== null) {
                $query['after'] = $after;
            }

            try {
                $response = $this->get("{$mediaId}/comments", $query, $token);
            } catch (\Throwable $e) {
                $response = $e instanceof RequestException ? $e->response : null;
                if ($response instanceof Response && $response->failed()) {
                    $this->throwGraphError($response);
                }

                Log::warning('Gagal mengambil komentar Instagram.', [
                    'platform' => 'instagram',
                    'media_id' => $mediaId,
                    'error' => $e->getMessage(),
                ]);

                return $items;
            }

            if ($response->failed()) {
                $this->throwGraphError($response);
            }

            $data = $response->json('data', []);
            if (! is_array($data)) {
                break;
            }

            foreach ($data as $comment) {
                if (is_array($comment)) {
                    $items[] = $comment;
                }
            }

            $after = $this->nextCursor($response);
            $pages++;
        } while ($after !== null && $pages < 50);

        return $items;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function fetchReplies(string $commentId, string $token): array
    {
        $items = [];
        $after = null;
        $pages = 0;

        do {
            $query = [
                'fields' => 'id,text,username,timestamp,parent_id',
                'limit' => 100,
            ];
            if ($after !== null) {
                $query['after'] = $after;
            }

            try {
                $response = $this->get("{$commentId}/replies", $query, $token);
            } catch (\Throwable $e) {
                Log::warning('Gagal mengambil balasan komentar Instagram.', [
                    'platform' => 'instagram',
                    'comment_id' => $commentId,
                    'error' => $e->getMessage(),
                ]);

                return $items;
            }

            if ($response->failed()) {
                $this->logGraphError('instagram', $response);

                return $items;
            }

            $data = $response->json('data', []);
            if (! is_array($data)) {
                break;
            }

            foreach ($data as $reply) {
                if (is_array($reply)) {
                    $items[] = $reply;
                }
            }

            $after = $this->nextCursor($response);
            $pages++;
        } while ($after !== null && $pages < 50);

        return $items;
    }

    /**
     * @param  array<string, mixed>  $query
     */
    private function get(string $path, array $query, string $token): Response
    {
        $version = trim((string) config('services.meta.graph_version', 'v19.0'));

        return Http::retry(3, 200)->timeout(30)->get(
            "https://graph.facebook.com/{$version}/".ltrim($path, '/'),
            $query + ['access_token' => $token],
        );
    }

    private function nextCursor(Response $response): ?string
    {
        $after = $response->json('paging.cursors.after');
        if (is_string($after) && $after !== '') {
            return $after;
        }

        return null;
    }

    private function throwGraphError(Response $response): never
    {
        $json = $response->json();
        $error = is_array($json) && isset($json['error']) && is_array($json['error']) ? $json['error'] : [];

        $code = $error['code'] ?? $response->status();
        $message = isset($error['message']) ? mb_substr((string) $error['message'], 0, 300) : 'Instagram Graph API mengembalikan error.';

        throw new \RuntimeException("Instagram Graph API error ({$code}): {$message}");
    }

    private function logGraphError(string $platform, Response $response): void
    {
        $json = $response->json();
        $error = is_array($json) && isset($json['error']) && is_array($json['error']) ? $json['error'] : [];

        Log::warning('Instagram Graph API mengembalikan error.', [
            'platform' => $platform,
            'status' => $response->status(),
            'error_code' => $error['code'] ?? null,
            'error_type' => $error['type'] ?? null,
            'error_message' => isset($error['message']) ? mb_substr((string) $error['message'], 0, 300) : null,
        ]);
    }
}
