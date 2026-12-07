<?php

namespace App\Services\Social\Reply;

use App\Models\SocialConnection;
use App\Services\Social\YouTubeOAuthException;
use App\Services\Social\YouTubeOAuthService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class YouTubeCommentReplier implements SocialCommentReplier
{
    public const MAX_COMMENT_LENGTH = 10000;

    private const COMMENTS_ENDPOINT = 'https://www.googleapis.com/youtube/v3/comments';

    private const QUOTA_UNITS_PER_REPLY = 50;

    public function __construct(private YouTubeOAuthService $oauth) {}

    public function platform(): string
    {
        return 'youtube';
    }

    public function reply(string $externalCommentId, string $message): ReplyResult
    {
        $parentId = $this->resolveTopLevelParentId($externalCommentId);
        if ($parentId === '') {
            return ReplyResult::fail(
                errorMessage: 'ID komentar YouTube tidak ditemukan pada tiket ini.',
                errorCode: 'missing_external_id',
                retryable: false,
            );
        }

        $sanitized = $this->sanitizeMessage($message);
        if ($sanitized === '') {
            return ReplyResult::fail(
                errorMessage: 'Isi balasan tidak boleh kosong.',
                errorCode: 'empty_message',
                retryable: false,
            );
        }

        if (mb_strlen($sanitized) > self::MAX_COMMENT_LENGTH) {
            return ReplyResult::fail(
                errorMessage: 'Panjang balasan melebihi batas maksimal YouTube (10.000 karakter).',
                errorCode: 'message_too_long',
                retryable: false,
            );
        }

        if ($this->looksLikeSystemAlertOrInternalUrl($sanitized)) {
            return ReplyResult::fail(
                errorMessage: 'Teks balasan terdeteksi memuat pesan sistem atau tautan internal dan dibatalkan.',
                errorCode: 'invalid_system_text',
                retryable: false,
            );
        }

        try {
            $accessToken = $this->oauth->getValidAccessToken();
        } catch (YouTubeOAuthException $e) {
            return ReplyResult::fail(
                errorMessage: $e->getMessage(),
                errorCode: $e->errorCode,
                retryable: $e->retryable,
            );
        }

        $timeout = max(5, (int) config('services.social_import.reply.timeout', 15));
        $connectTimeout = max(2, (int) config('services.social_import.reply.connect_timeout', 5));

        try {
            $response = Http::withToken($accessToken)
                ->acceptJson()
                ->connectTimeout($connectTimeout)
                ->timeout($timeout)
                ->post(self::COMMENTS_ENDPOINT.'?part=snippet', [
                    'snippet' => [
                        'parentId' => $parentId,
                        'textOriginal' => $sanitized,
                    ],
                ]);
        } catch (ConnectionException $e) {
            Log::warning('Koneksi ke YouTube Data API timeout/terputus saat membalas komentar.', [
                'platform' => 'youtube',
                'target_external_id' => $parentId,
                'error' => $e->getMessage(),
            ]);

            return ReplyResult::fail(
                errorMessage: 'Koneksi ke YouTube terputus atau timeout. Sistem akan mencoba ulang.',
                errorCode: 'connection_error',
                retryable: true,
            );
        } catch (\Throwable $e) {
            Log::warning('Gagal mengirim balasan komentar YouTube.', [
                'platform' => 'youtube',
                'target_external_id' => $parentId,
                'error' => $e->getMessage(),
            ]);

            return ReplyResult::fail(
                errorMessage: 'Terjadi gangguan saat menghubungi YouTube. Sistem akan mencoba ulang.',
                errorCode: 'unexpected_error',
                retryable: true,
            );
        }

        if ($response->successful()) {
            $replyId = trim((string) $response->json('id', ''));
            if ($replyId === '') {
                return ReplyResult::fail(
                    errorMessage: 'YouTube tidak mengembalikan ID balasan.',
                    errorCode: 'empty_reply_id',
                    retryable: false,
                );
            }

            SocialConnection::where('provider', YouTubeOAuthService::PROVIDER)
                ->update(['last_used_at' => now()]);

            $this->recordQuotaUsage();

            return ReplyResult::ok($replyId);
        }

        return $this->mapErrorResponse($parentId, $response);
    }

    private function resolveTopLevelParentId(string $externalCommentId): string
    {
        $trimmed = trim($externalCommentId);
        if ($trimmed === '') {
            return '';
        }

        // Pada YouTube, ID balasan di dalam thread berbentuk "<parentId>.<replyId>".
        // comments.insert mewajibkan parentId berupa ID komentar top-level.
        if (str_contains($trimmed, '.')) {
            return trim(explode('.', $trimmed, 2)[0]);
        }

        return $trimmed;
    }

    private function sanitizeMessage(string $message): string
    {
        $cleaned = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $message);

        return trim((string) $cleaned);
    }

    private function looksLikeSystemAlertOrInternalUrl(string $text): bool
    {
        if (preg_match('#(?:/dashboard/(?:admin|operator)/)?incoming-reports/\S*#i', $text) === 1) {
            return true;
        }

        $forbiddenFragments = [
            'Balasan otomatis untuk YouTube belum tersedia.',
            'Gagal mengirim ke YouTube:',
            'YouTube belum terhubung, hubungi admin.',
            'Kuota YouTube harian habis, coba lagi besok',
        ];

        foreach ($forbiddenFragments as $fragment) {
            if (str_contains($text, $fragment)) {
                return true;
            }
        }

        return false;
    }

    private function recordQuotaUsage(): void
    {
        $key = 'youtube:quota_used:'.now('America/Los_Angeles')->format('Y-m-d');

        try {
            if (! Cache::has($key)) {
                Cache::put($key, self::QUOTA_UNITS_PER_REPLY, now()->addHours(48));
            } else {
                Cache::increment($key, self::QUOTA_UNITS_PER_REPLY);
            }
        } catch (\Throwable) {
            // Pencatatan kuota bersifat opsional; jangan gagalkan balasan jika cache bermasalah.
        }
    }

    private function mapErrorResponse(string $parentId, Response $response): ReplyResult
    {
        $status = $response->status();
        $reason = (string) ($response->json('error.errors.0.reason') ?? '');
        $code = $reason !== '' ? $reason : (string) $status;

        Log::warning('YouTube Data API menolak balasan komentar.', [
            'platform' => 'youtube',
            'target_external_id' => $parentId,
            'http_status' => $status,
            'error_reason' => $reason !== '' ? $reason : null,
        ]);

        if ($status === 401 || $reason === 'invalid_grant' || $reason === 'authError') {
            $this->oauth->markNeedsReauth('Token akses YouTube tidak valid atau telah dicabut. Hubungkan ulang di Pengaturan.');

            return ReplyResult::fail(
                errorMessage: 'YouTube perlu dihubungkan ulang.',
                errorCode: $reason !== '' ? $reason : '401',
                retryable: false,
            );
        }

        if ($status === 403 && in_array($reason, ['quotaExceeded', 'dailyLimitExceeded', 'userRateLimitExceeded'], true)) {
            return ReplyResult::fail(
                errorMessage: 'Kuota YouTube harian habis, coba lagi besok',
                errorCode: $reason,
                retryable: false,
            );
        }

        if ($status === 403) {
            $message = $reason === 'commentsDisabled'
                ? 'Komentar pada video YouTube ini dinonaktifkan.'
                : 'Tidak memiliki izin untuk membalas komentar YouTube ini ('.$code.').';

            return ReplyResult::fail(
                errorMessage: $message,
                errorCode: $code,
                retryable: false,
            );
        }

        if ($status === 404 || in_array($reason, ['commentNotFound', 'parentCommentNotFound'], true)) {
            return ReplyResult::fail(
                errorMessage: 'Komentar asal sudah dihapus.',
                errorCode: $reason !== '' ? $reason : '404',
                retryable: false,
            );
        }

        if ($status === 429 || $status >= 500) {
            return ReplyResult::fail(
                errorMessage: 'Batas permintaan atau gangguan sementara dari YouTube. Sistem akan mencoba ulang.',
                errorCode: $code,
                retryable: true,
            );
        }

        return ReplyResult::fail(
            errorMessage: 'Gagal membalas komentar YouTube (kode '.$code.').',
            errorCode: $code,
            retryable: false,
        );
    }
}
