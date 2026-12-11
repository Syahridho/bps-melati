<?php

namespace App\Services\Social;

use App\Support\WibDate;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class FacebookCommentFetcher implements SocialCommentFetcher
{
    public function platform(): string
    {
        return 'facebook';
    }

    public function fetchNewComments(?Carbon $since): array
    {
        $pageId = (string) config('services.meta.page_id');
        $token = app(MetaTokenService::class)->resolvePageToken($pageId) ?? (string) config('services.meta.page_token');
        $version = trim((string) config('services.meta.graph_version', 'v19.0'));

        if ($pageId === '' || $token === '') {
            Log::warning('Impor Facebook dilewati: kredensial belum lengkap.', ['platform' => 'facebook']);

            return [];
        }

        $result = [];

        try {
            $postsResponse = Http::retry(3, 200)->timeout(30)->get(
                "https://graph.facebook.com/{$version}/{$pageId}/posts",
                [
                    'fields' => 'id,permalink_url,created_time',
                    'limit' => 25,
                    'access_token' => $token,
                ]
            );
        } catch (\Throwable $e) {
            Log::warning('Gagal menghubungi Facebook Graph API.', [
                'platform' => 'facebook',
                'error' => $e->getMessage(),
            ]);

            return [];
        }

        if ($postsResponse->failed()) {
            $this->logGraphError('facebook', $postsResponse);

            return [];
        }

        $posts = $postsResponse->json('data', []);
        if (! is_array($posts)) {
            return [];
        }

        foreach ($posts as $post) {
            $postId = (string) ($post['id'] ?? '');
            if ($postId === '') {
                continue;
            }

            $postPermalink = $post['permalink_url'] ?? null;

            try {
                $commentsResponse = Http::retry(3, 200)->timeout(30)->get(
                    "https://graph.facebook.com/{$version}/{$postId}/comments",
                    [
                        'fields' => 'id,message,from{id,name},created_time,permalink_url,parent{id}',
                        'filter' => 'stream',
                        'limit' => 100,
                        'access_token' => $token,
                    ]
                );
            } catch (\Throwable $e) {
                Log::warning('Gagal mengambil komentar Facebook.', [
                    'platform' => 'facebook',
                    'post_id' => $postId,
                    'error' => $e->getMessage(),
                ]);

                continue;
            }

            if ($commentsResponse->failed()) {
                $this->logGraphError('facebook', $commentsResponse);

                continue;
            }

            $comments = $commentsResponse->json('data', []);
            if (! is_array($comments)) {
                continue;
            }

            foreach ($comments as $comment) {
                $text = trim((string) ($comment['message'] ?? ''));
                if ($text === '') {
                    continue;
                }

                $occurredAt = WibDate::parse((string) ($comment['created_time'] ?? now()->toIso8601String()));
                if ($since !== null && $occurredAt->lessThanOrEqualTo($since)) {
                    continue;
                }

                $commentId = (string) ($comment['id'] ?? '');
                if ($commentId === '') {
                    continue;
                }

                $from = is_array($comment['from'] ?? null) ? $comment['from'] : [];
                $parentCommentId = is_array($comment['parent'] ?? null) ? ($comment['parent']['id'] ?? null) : null;

                $result[] = new NormalizedSocialComment(
                    platform: 'facebook',
                    externalId: $commentId,
                    externalParentId: $postId,
                    externalPermalink: $comment['permalink_url'] ?? $postPermalink,
                    externalAuthorHandle: $this->sanitizeAuthorId($from['id'] ?? null),
                    authorName: $this->sanitizeAuthorName($from['name'] ?? null),
                    content: $text,
                    occurredAt: $occurredAt,
                    parentCommentId: is_string($parentCommentId) && $parentCommentId !== '' ? $parentCommentId : null,
                );
            }
        }

        return $result;
    }

    /**
     * Temukan post halaman Facebook dalam rentang waktu untuk impor historis.
     *
     * @return list<array{id: string, permalink: string|null}>
     */
    public function discoverHistoricalPosts(Carbon $since, Carbon $until, int $maxPosts = 500): array
    {
        $pageId = (string) config('services.meta.page_id');
        $token = (string) config('services.meta.page_token');
        $version = trim((string) config('services.meta.graph_version', 'v19.0'));

        if ($pageId === '' || $token === '') {
            throw new SocialApiException('Kredensial Facebook (META_PAGE_ID / META_PAGE_TOKEN) belum lengkap.', 'missing_credentials', false);
        }

        $posts = [];
        $after = null;

        for ($page = 0; $page < 30 && count($posts) < $maxPosts; $page++) {
            $query = [
                'fields' => 'id,permalink_url,created_time',
                'since' => $since->timestamp,
                'until' => $until->timestamp,
                'limit' => 25,
                'access_token' => $token,
            ];
            if ($after !== null) {
                $query['after'] = $after;
            }

            $res = Http::retry(2, 200)->timeout(30)->get("https://graph.facebook.com/{$version}/{$pageId}/posts", $query);
            if ($res->failed()) {
                $this->throwGraphError($res);
            }

            $data = $res->json('data', []);
            if (! is_array($data) || $data === []) {
                break;
            }

            foreach ($data as $post) {
                $postId = (string) ($post['id'] ?? '');
                if ($postId === '') {
                    continue;
                }

                $posts[] = [
                    'id' => $postId,
                    'permalink' => isset($post['permalink_url']) ? (string) $post['permalink_url'] : null,
                ];

                if (count($posts) >= $maxPosts) {
                    break;
                }
            }

            $nextAfter = $res->json('paging.cursors.after');
            $hasNext = filled($res->json('paging.next'));
            if (! $hasNext || ! is_string($nextAfter) || $nextAfter === '') {
                break;
            }
            $after = $nextAfter;
        }

        return $posts;
    }

    /**
     * Ambil komentar pada satu post Facebook dalam rentang waktu dengan paginasi cursor `after`.
     *
     * @return list<NormalizedSocialComment>
     */
    public function fetchPostCommentsInRange(string $postId, ?string $postPermalink, Carbon $since, Carbon $until, int $maxComments = 5000): array
    {
        $token = (string) config('services.meta.page_token');
        $version = trim((string) config('services.meta.graph_version', 'v19.0'));

        if ($token === '') {
            throw new SocialApiException('META_PAGE_TOKEN belum dikonfigurasi.', 'missing_credentials', false);
        }

        $result = [];
        $after = null;

        for ($page = 0; $page < 50 && count($result) < $maxComments; $page++) {
            $query = [
                'fields' => 'id,message,from{id,name},created_time,permalink_url,parent{id}',
                'filter' => 'stream',
                'limit' => 100,
                'access_token' => $token,
            ];
            if ($after !== null) {
                $query['after'] = $after;
            }

            $res = Http::retry(2, 200)->timeout(30)->get("https://graph.facebook.com/{$version}/{$postId}/comments", $query);
            if ($res->failed()) {
                $this->throwGraphError($res);
            }

            $comments = $res->json('data', []);
            if (! is_array($comments) || $comments === []) {
                break;
            }

            foreach ($comments as $comment) {
                $text = trim((string) ($comment['message'] ?? ''));
                $commentId = (string) ($comment['id'] ?? '');
                if ($text === '' || $commentId === '') {
                    continue;
                }

                $occurredAt = WibDate::parse((string) ($comment['created_time'] ?? now()->toIso8601String()));
                if ($occurredAt->lt($since) || $occurredAt->gt($until)) {
                    continue;
                }

                $from = is_array($comment['from'] ?? null) ? $comment['from'] : [];
                $parentCommentId = is_array($comment['parent'] ?? null) ? ($comment['parent']['id'] ?? null) : null;

                $result[] = new NormalizedSocialComment(
                    platform: 'facebook',
                    externalId: $commentId,
                    externalParentId: $postId,
                    externalPermalink: $comment['permalink_url'] ?? $postPermalink,
                    externalAuthorHandle: $this->sanitizeAuthorId($from['id'] ?? null),
                    authorName: $this->sanitizeAuthorName($from['name'] ?? null),
                    content: $text,
                    occurredAt: $occurredAt,
                    parentCommentId: is_string($parentCommentId) && $parentCommentId !== '' ? $parentCommentId : null,
                );

                if (count($result) >= $maxComments) {
                    break;
                }
            }

            $nextAfter = $res->json('paging.cursors.after');
            $hasNext = filled($res->json('paging.next'));
            if (! $hasNext || ! is_string($nextAfter) || $nextAfter === '') {
                break;
            }
            $after = $nextAfter;
        }

        return $result;
    }

    private function throwGraphError(Response $response): never
    {
        $this->logGraphError('facebook', $response);
        $status = $response->status();
        $code = (int) ($response->json('error.code') ?? 0);

        if ($status === 401 || $code === 190) {
            throw new SocialApiException('Token akses Meta tidak valid atau sudah kedaluwarsa.', (string) $code, false);
        }

        if ($status === 403 || in_array($code, [10, 200], true)) {
            throw new SocialApiException('Izin aplikasi Meta tidak mencukupi untuk membaca komentar Facebook.', (string) $code, false);
        }

        if ($status === 429 || $status >= 500 || in_array($code, [1, 2, 4, 17, 32, 613], true)) {
            throw new SocialApiException('Batas permintaan atau gangguan sementara Facebook Graph API.', (string) ($code ?: $status), true);
        }

        throw new SocialApiException('Facebook Graph API mengembalikan error ('.$status.').', (string) ($code ?: $status), false);
    }

    private function sanitizeAuthorId(mixed $id): ?string
    {
        if (! is_string($id) && ! is_int($id)) {
            return null;
        }

        $trimmed = trim((string) $id);

        return $trimmed !== '' ? $trimmed : null;
    }

    private function sanitizeAuthorName(mixed $name): ?string
    {
        if (! is_string($name)) {
            return null;
        }

        $cleaned = preg_replace('/[\r\n\t\x00-\x1F\x7F]+/u', ' ', $name) ?? '';
        $cleaned = trim(preg_replace('/\s+/u', ' ', $cleaned) ?? '');

        return $cleaned !== '' ? mb_substr($cleaned, 0, 191) : null;
    }

    private function logGraphError(string $platform, Response $response): void
    {
        $json = $response->json();
        $error = is_array($json) && isset($json['error']) && is_array($json['error']) ? $json['error'] : [];

        Log::warning('Facebook Graph API mengembalikan error.', [
            'platform' => $platform,
            'status' => $response->status(),
            'error_code' => $error['code'] ?? null,
            'error_type' => $error['type'] ?? null,
            'error_message' => isset($error['message']) ? mb_substr((string) $error['message'], 0, 300) : null,
        ]);
    }
}
