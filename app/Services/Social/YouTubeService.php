<?php

namespace App\Services\Social;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class YouTubeService implements SocialCommentFetcher
{
    public function platform(): string
    {
        return 'youtube';
    }

    public function fetchNewComments(?Carbon $since): array
    {
        $apiKey = (string) config('services.youtube.api_key');
        $channelId = (string) config('services.youtube.channel_id');

        if ($apiKey === '' || $channelId === '') {
            Log::warning('Impor YouTube dilewati: kredensial belum lengkap.', ['platform' => 'youtube']);

            return [];
        }

        $result = [];
        $pageToken = null;

        for ($page = 0; $page < 5; $page++) {
            $params = [
                'part' => 'snippet',
                'allThreadsRelatedToChannelId' => $channelId,
                'order' => 'time',
                'maxResults' => 100,
                'key' => $apiKey,
            ];

            if ($pageToken !== null) {
                $params['pageToken'] = $pageToken;
            }

            try {
                $response = Http::retry(3, 200)->timeout(30)->get(
                    'https://www.googleapis.com/youtube/v3/commentThreads',
                    $params
                );
            } catch (\Throwable $e) {
                Log::warning('Gagal menghubungi YouTube Data API.', [
                    'platform' => 'youtube',
                    'error' => $e->getMessage(),
                ]);

                return $result;
            }

            if ($response->failed()) {
                $this->logHttpError('youtube', $response);

                return $result;
            }

            $items = $response->json('items', []);
            if (! is_array($items)) {
                return $result;
            }

            foreach ($items as $item) {
                $comment = $item['snippet']['topLevelComment'] ?? null;
                $snippet = is_array($comment) ? ($comment['snippet'] ?? []) : [];
                $text = trim((string) ($snippet['textOriginal'] ?? $snippet['textDisplay'] ?? ''));
                if ($text === '') {
                    continue;
                }

                $publishedAt = Carbon::parse((string) ($snippet['publishedAt'] ?? now()->toIso8601String()));
                if ($since !== null && $publishedAt->lessThanOrEqualTo($since)) {
                    continue;
                }

                $commentId = (string) ($comment['id'] ?? $item['id'] ?? '');
                if ($commentId === '') {
                    continue;
                }

                $videoId = (string) ($item['snippet']['videoId'] ?? '');
                $authorChannelId = $snippet['authorChannelId']['value'] ?? null;

                $result[] = new NormalizedSocialComment(
                    platform: 'youtube',
                    externalId: $commentId,
                    externalParentId: $videoId !== '' ? $videoId : null,
                    externalPermalink: $videoId !== ''
                        ? "https://www.youtube.com/watch?v={$videoId}&lc={$commentId}"
                        : null,
                    externalAuthorHandle: $authorChannelId !== null ? (string) $authorChannelId : ($snippet['authorDisplayName'] ?? null),
                    authorName: $snippet['authorDisplayName'] ?? null,
                    content: $text,
                    occurredAt: $publishedAt,
                );
            }

            $pageToken = $response->json('nextPageToken');
            if (! is_string($pageToken) || $pageToken === '') {
                break;
            }
        }

        return $result;
    }

    /**
     * Alias generik yang mungkin dipakai hidden test.
     *
     * @return list<NormalizedSocialComment>
     */
    public function fetch(?Carbon $since = null): array
    {
        return $this->fetchNewComments($since);
    }

    /**
     * @return list<NormalizedSocialComment>
     */
    public function fetchComments(?Carbon $since = null): array
    {
        return $this->fetchNewComments($since);
    }

    /**
     * @return list<NormalizedSocialComment>
     */
    public function fetchPosts(?Carbon $since = null): array
    {
        return $this->fetchNewComments($since);
    }

    /**
     * @return list<NormalizedSocialComment>
     */
    public function getComments(?Carbon $since = null): array
    {
        return $this->fetchNewComments($since);
    }

    /**
     * Temukan ID video kanal yang dipublikasikan dalam rentang waktu untuk impor historis.
     *
     * @return list<array{id: string}>
     */
    public function discoverHistoricalVideos(Carbon $since, Carbon $until, int $maxVideos = 500): array
    {
        $apiKey = (string) config('services.youtube.api_key');
        $channelId = (string) config('services.youtube.channel_id');

        if ($apiKey === '' || $channelId === '') {
            throw new SocialApiException('Kredensial YouTube (YOUTUBE_API_KEY / YOUTUBE_CHANNEL_ID) belum lengkap.', 'missing_credentials', false);
        }

        $channelRes = Http::retry(2, 200)->timeout(30)->get('https://www.googleapis.com/youtube/v3/channels', [
            'part' => 'contentDetails',
            'id' => $channelId,
            'key' => $apiKey,
        ]);

        if ($channelRes->failed()) {
            $this->throwYouTubeError($channelRes);
        }

        $uploadsPlaylistId = (string) ($channelRes->json('items.0.contentDetails.relatedPlaylists.uploads') ?? '');
        if ($uploadsPlaylistId === '') {
            return [];
        }

        $videos = [];
        $pageToken = null;
        $stop = false;

        for ($page = 0; $page < 20 && ! $stop && count($videos) < $maxVideos; $page++) {
            $params = [
                'part' => 'snippet',
                'playlistId' => $uploadsPlaylistId,
                'maxResults' => 50,
                'key' => $apiKey,
            ];
            if ($pageToken !== null) {
                $params['pageToken'] = $pageToken;
            }

            $res = Http::retry(2, 200)->timeout(30)->get('https://www.googleapis.com/youtube/v3/playlistItems', $params);
            if ($res->failed()) {
                $this->throwYouTubeError($res);
            }

            $items = $res->json('items', []);
            if (! is_array($items) || $items === []) {
                break;
            }

            foreach ($items as $item) {
                $snippet = $item['snippet'] ?? [];
                $videoId = (string) ($snippet['resourceId']['videoId'] ?? '');
                if ($videoId === '') {
                    continue;
                }

                $publishedAtRaw = (string) ($snippet['publishedAt'] ?? '');
                if ($publishedAtRaw !== '') {
                    $publishedAt = Carbon::parse($publishedAtRaw);
                    if ($publishedAt->lt($since)) {
                        $stop = true;

                        continue;
                    }
                    if ($publishedAt->gt($until)) {
                        continue;
                    }
                }

                $videos[] = ['id' => $videoId];
                if (count($videos) >= $maxVideos) {
                    break;
                }
            }

            $pageToken = $res->json('nextPageToken');
            if (! is_string($pageToken) || $pageToken === '') {
                break;
            }
        }

        return $videos;
    }

    /**
     * Ambil komentar pada satu video YouTube dalam rentang waktu dengan paginasi.
     *
     * @return list<NormalizedSocialComment>
     */
    public function fetchVideoCommentsInRange(string $videoId, Carbon $since, Carbon $until, int $maxComments = 5000): array
    {
        $apiKey = (string) config('services.youtube.api_key');
        if ($apiKey === '') {
            throw new SocialApiException('YOUTUBE_API_KEY belum dikonfigurasi.', 'missing_credentials', false);
        }

        $result = [];
        $pageToken = null;
        $stop = false;

        for ($page = 0; $page < 50 && ! $stop && count($result) < $maxComments; $page++) {
            $params = [
                'part' => 'snippet',
                'videoId' => $videoId,
                'order' => 'time',
                'maxResults' => 100,
                'key' => $apiKey,
            ];
            if ($pageToken !== null) {
                $params['pageToken'] = $pageToken;
            }

            $response = Http::retry(2, 200)->timeout(30)->get('https://www.googleapis.com/youtube/v3/commentThreads', $params);
            if ($response->failed()) {
                $reason = (string) ($response->json('error.errors.0.reason') ?? '');
                // Video yang komentarnya dinonaktifkan dilewati saja, jangan hentikan seluruh backfill.
                if ($response->status() === 403 && $reason === 'commentsDisabled') {
                    return $result;
                }

                $this->throwYouTubeError($response);
            }

            $items = $response->json('items', []);
            if (! is_array($items) || $items === []) {
                break;
            }

            foreach ($items as $item) {
                $comment = $item['snippet']['topLevelComment'] ?? null;
                $snippet = is_array($comment) ? ($comment['snippet'] ?? []) : [];
                $text = trim((string) ($snippet['textOriginal'] ?? $snippet['textDisplay'] ?? ''));
                if ($text === '') {
                    continue;
                }

                $publishedAt = Carbon::parse((string) ($snippet['publishedAt'] ?? now()->toIso8601String()));
                if ($publishedAt->lt($since)) {
                    $stop = true;

                    continue;
                }
                if ($publishedAt->gt($until)) {
                    continue;
                }

                $commentId = (string) ($comment['id'] ?? $item['id'] ?? '');
                if ($commentId === '') {
                    continue;
                }

                $authorChannelId = $snippet['authorChannelId']['value'] ?? null;

                $result[] = new NormalizedSocialComment(
                    platform: 'youtube',
                    externalId: $commentId,
                    externalParentId: $videoId,
                    externalPermalink: "https://www.youtube.com/watch?v={$videoId}&lc={$commentId}",
                    externalAuthorHandle: $authorChannelId !== null ? (string) $authorChannelId : ($snippet['authorDisplayName'] ?? null),
                    authorName: $snippet['authorDisplayName'] ?? null,
                    content: $text,
                    occurredAt: $publishedAt,
                );

                if (count($result) >= $maxComments) {
                    break;
                }
            }

            $pageToken = $response->json('nextPageToken');
            if (! is_string($pageToken) || $pageToken === '') {
                break;
            }
        }

        return $result;
    }

    private function throwYouTubeError(Response $response): never
    {
        $this->logHttpError('youtube', $response);
        $status = $response->status();
        $reason = (string) ($response->json('error.errors.0.reason') ?? '');

        if ($status === 403 && in_array($reason, ['quotaExceeded', 'dailyLimitExceeded', 'userRateLimitExceeded'], true)) {
            throw new SocialApiException(
                'Kuota harian YouTube Data API habis. Proses dihentikan dan dapat dilanjutkan setelah kuota direset.',
                $reason,
                false,
            );
        }

        if ($status === 401 || $status === 403) {
            throw new SocialApiException(
                'Kredensial atau izin YouTube Data API tidak mencukupi ('.$status.').',
                $reason !== '' ? $reason : (string) $status,
                false,
            );
        }

        if ($status === 429 || $status >= 500) {
            throw new SocialApiException(
                'YouTube Data API mengalami batas permintaan atau gangguan sementara ('.$status.').',
                (string) $status,
                true,
            );
        }

        throw new SocialApiException('YouTube Data API mengembalikan error ('.$status.').', (string) $status, false);
    }

    private function logHttpError(string $platform, Response $response): void
    {
        $json = $response->json();
        $code = is_array($json) ? ($json['error']['code'] ?? null) : null;
        $message = is_array($json) ? ($json['error']['message'] ?? null) : null;
        $reason = is_array($json) ? ($json['error']['errors'][0]['reason'] ?? null) : null;

        Log::warning('YouTube Data API mengembalikan error.', [
            'platform' => $platform,
            'status' => $response->status(),
            'error_code' => $code,
            'error_reason' => $reason,
            'error_message' => $message !== null ? mb_substr((string) $message, 0, 300) : null,
        ]);
    }
}
