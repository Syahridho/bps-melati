<?php

namespace App\Services\Social\Reply;

use App\Services\Social\MetaTokenService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class FacebookCommentReplier implements SocialCommentReplier
{
    public function platform(): string
    {
        return 'facebook';
    }

    public function reply(string $externalCommentId, string $message): ReplyResult
    {
        $rawConfigured = trim((string) config('services.meta.page_token', ''));
        if ($rawConfigured === '') {
            return ReplyResult::fail(
                errorMessage: 'Token akses Meta belum dikonfigurasi.',
                errorCode: 'missing_token',
                retryable: false,
            );
        }

        $pageId = trim((string) config('services.meta.page_id', ''));
        $tokenService = app(MetaTokenService::class);
        $token = $tokenService->resolvePageToken($pageId);
        $tokenType = 'PAGE';

        if ($token === null) {
            Log::warning('Page Access Token Facebook tidak dapat diselesaikan dari token Meta yang ada.', [
                'platform' => 'facebook',
                'page_id' => $pageId !== '' ? $pageId : null,
                'target_external_id' => trim($externalCommentId),
                'token_type' => 'USER',
            ]);

            return ReplyResult::fail(
                errorMessage: 'Gagal mendapatkan Page Access Token untuk membalas komentar Facebook. Periksa izin pages_show_list dan pages_manage_engagement lalu hubungkan ulang.',
                errorCode: 'missing_page_token',
                retryable: false,
            );
        }

        $externalCommentId = trim($externalCommentId);
        if ($externalCommentId === '') {
            return ReplyResult::fail(
                errorMessage: 'ID komentar Facebook tidak ditemukan pada tiket ini.',
                errorCode: 'missing_external_id',
                retryable: false,
            );
        }

        $version = trim((string) config('services.meta.graph_version', 'v19.0'));
        $timeout = max(5, (int) config('services.social_import.reply.timeout', 15));
        $connectTimeout = max(2, (int) config('services.social_import.reply.connect_timeout', 5));

        $endpoint = "/{$externalCommentId}/comments";
        $url = "https://graph.facebook.com/{$version}{$endpoint}";

        try {
            $response = Http::withToken($token)
                ->asForm()
                ->connectTimeout($connectTimeout)
                ->timeout($timeout)
                ->post($url, [
                    'message' => $message,
                ]);
        } catch (ConnectionException $e) {
            Log::warning('Koneksi ke Facebook Graph API timeout/terputus saat membalas komentar.', [
                'platform' => 'facebook',
                'endpoint' => $endpoint,
                'target_external_id' => $externalCommentId,
                'token_type' => $tokenType,
                'error' => $e->getMessage(),
            ]);

            return ReplyResult::fail(
                errorMessage: 'Koneksi ke Facebook terputus atau timeout. Sistem akan mencoba ulang.',
                errorCode: 'connection_error',
                retryable: true,
            );
        } catch (\Throwable $e) {
            Log::warning('Gagal mengirim balasan komentar Facebook.', [
                'platform' => 'facebook',
                'endpoint' => $endpoint,
                'target_external_id' => $externalCommentId,
                'token_type' => $tokenType,
                'error' => $e->getMessage(),
            ]);

            return ReplyResult::fail(
                errorMessage: 'Terjadi gangguan saat menghubungi Facebook. Sistem akan mencoba ulang.',
                errorCode: 'unexpected_error',
                retryable: true,
            );
        }

        if ($response->successful()) {
            $replyId = trim((string) $response->json('id', ''));
            if ($replyId === '') {
                return ReplyResult::fail(
                    errorMessage: 'Facebook tidak mengembalikan ID balasan.',
                    errorCode: 'empty_reply_id',
                    retryable: false,
                );
            }

            return ReplyResult::ok($replyId);
        }

        return $this->mapErrorResponse($endpoint, $externalCommentId, $tokenType, $response, $tokenService, $pageId);
    }

    private function mapErrorResponse(
        string $endpoint,
        string $externalCommentId,
        string $tokenType,
        Response $response,
        MetaTokenService $tokenService,
        string $pageId,
    ): ReplyResult {
        $status = $response->status();
        $error = (array) $response->json('error', []);
        $code = isset($error['code']) ? (string) $error['code'] : (string) $status;
        $subcode = isset($error['error_subcode']) ? (int) $error['error_subcode'] : null;
        $errorType = isset($error['type']) ? (string) $error['type'] : null;
        $fbtraceId = isset($error['fbtrace_id']) ? (string) $error['fbtrace_id'] : null;
        $rawMessage = (string) ($error['message'] ?? '');

        Log::warning('Facebook Graph API menolak balasan komentar.', [
            'platform' => 'facebook',
            'endpoint' => $endpoint,
            'target_external_id' => $externalCommentId,
            'token_type' => $tokenType,
            'http_status' => $status,
            'code' => $code,
            'error_subcode' => $subcode,
            'type' => $errorType,
            'fbtrace_id' => $fbtraceId,
            'message' => $rawMessage,
        ]);

        // Rate limit atau gangguan sementara server Meta (retryable).
        if ($status === 429 || $status >= 500 || in_array((int) $code, [1, 2, 4, 17, 32, 613], true)) {
            return ReplyResult::fail(
                errorMessage: 'Batas permintaan atau gangguan sementara dari server Meta. Sistem akan mencoba ulang.',
                errorCode: $code,
                retryable: true,
            );
        }

        // Token tidak valid atau kedaluwarsa -> invalidasi cache Page token.
        if ($status === 401 || (int) $code === 190) {
            $tokenService->forgetPageToken($pageId);

            return ReplyResult::fail(
                errorMessage: 'Token akses Meta tidak valid atau sudah kedaluwarsa. Silakan hubungkan ulang.',
                errorCode: $code,
                retryable: false,
            );
        }

        // Izin/kapabilitas tidak mencukupi (kode 3, 10, 200, atau HTTP 403) -> permanen.
        if ($status === 403 || in_array((int) $code, [3, 10, 200], true)) {
            return ReplyResult::fail(
                errorMessage: 'Aplikasi/token tidak punya izin membalas komentar Facebook. Hubungkan ulang dengan izin pages_manage_engagement.',
                errorCode: $code,
                retryable: false,
            );
        }

        // Komentar tidak ditemukan, sudah dihapus, atau tidak dapat dibalas.
        $lower = mb_strtolower($rawMessage);
        if (
            (int) $code === 100
            || (int) $code === 803
            || $subcode === 33
            || str_contains($lower, 'does not exist')
            || str_contains($lower, 'deleted')
            || str_contains($lower, 'cannot be replied')
            || str_contains($lower, 'not allowed')
        ) {
            return ReplyResult::fail(
                errorMessage: 'Komentar Facebook tidak dapat dibalas (mungkin sudah dihapus atau tidak lagi tersedia).',
                errorCode: $code,
                retryable: false,
            );
        }

        return ReplyResult::fail(
            errorMessage: 'Gagal membalas komentar Facebook: '.($rawMessage !== '' ? $rawMessage : 'respons tidak dikenal dari Meta.'),
            errorCode: $code,
            retryable: false,
        );
    }
}
