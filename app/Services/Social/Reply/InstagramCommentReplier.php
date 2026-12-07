<?php

namespace App\Services\Social\Reply;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class InstagramCommentReplier implements SocialCommentReplier
{
    public function platform(): string
    {
        return 'instagram';
    }

    public function reply(string $externalCommentId, string $message): ReplyResult
    {
        $token = trim((string) config('services.meta.page_token', ''));
        if ($token === '') {
            return ReplyResult::fail(
                errorMessage: 'Token akses Meta belum dikonfigurasi.',
                errorCode: 'missing_token',
                retryable: false,
            );
        }

        if (trim($externalCommentId) === '') {
            return ReplyResult::fail(
                errorMessage: 'ID komentar Instagram tidak ditemukan pada tiket ini.',
                errorCode: 'missing_external_id',
                retryable: false,
            );
        }

        $version = trim((string) config('services.meta.graph_version', 'v19.0'));
        $timeout = max(5, (int) config('services.social_import.reply.timeout', 15));
        $connectTimeout = max(2, (int) config('services.social_import.reply.connect_timeout', 5));
        $url = "https://graph.facebook.com/{$version}/{$externalCommentId}/replies";

        try {
            $response = Http::withToken($token)
                ->asForm()
                ->connectTimeout($connectTimeout)
                ->timeout($timeout)
                ->post($url, [
                    'message' => $message,
                ]);
        } catch (ConnectionException $e) {
            Log::warning('Koneksi ke Instagram Graph API timeout/terputus saat membalas komentar.', [
                'platform' => 'instagram',
                'target_external_id' => $externalCommentId,
                'error' => $e->getMessage(),
            ]);

            return ReplyResult::fail(
                errorMessage: 'Koneksi ke Instagram terputus atau timeout. Sistem akan mencoba ulang.',
                errorCode: 'connection_error',
                retryable: true,
            );
        } catch (\Throwable $e) {
            Log::warning('Gagal mengirim balasan komentar Instagram.', [
                'platform' => 'instagram',
                'target_external_id' => $externalCommentId,
                'error' => $e->getMessage(),
            ]);

            return ReplyResult::fail(
                errorMessage: 'Terjadi gangguan saat menghubungi Instagram. Sistem akan mencoba ulang.',
                errorCode: 'unexpected_error',
                retryable: true,
            );
        }

        if ($response->successful()) {
            $replyId = trim((string) $response->json('id', ''));
            if ($replyId === '') {
                return ReplyResult::fail(
                    errorMessage: 'Instagram tidak mengembalikan ID balasan.',
                    errorCode: 'empty_reply_id',
                    retryable: false,
                );
            }

            return ReplyResult::ok($replyId);
        }

        return $this->mapErrorResponse($externalCommentId, $response);
    }

    private function mapErrorResponse(string $externalCommentId, Response $response): ReplyResult
    {
        $status = $response->status();
        $error = (array) $response->json('error', []);
        $code = isset($error['code']) ? (string) $error['code'] : (string) $status;
        $subcode = isset($error['error_subcode']) ? (int) $error['error_subcode'] : null;
        $rawMessage = (string) ($error['message'] ?? '');

        Log::warning('Instagram Graph API menolak balasan komentar.', [
            'platform' => 'instagram',
            'target_external_id' => $externalCommentId,
            'http_status' => $status,
            'graph_code' => $code,
            'graph_subcode' => $subcode,
        ]);

        // Rate limit atau gangguan sementara server Meta (retryable).
        if ($status === 429 || $status >= 500 || in_array((int) $code, [1, 2, 4, 17, 32, 613], true)) {
            return ReplyResult::fail(
                errorMessage: 'Batas permintaan atau gangguan sementara dari server Meta. Sistem akan mencoba ulang.',
                errorCode: $code,
                retryable: true,
            );
        }

        // Token tidak valid atau kedaluwarsa.
        if ($status === 401 || (int) $code === 190) {
            return ReplyResult::fail(
                errorMessage: 'Token akses Meta tidak valid atau sudah kedaluwarsa.',
                errorCode: $code,
                retryable: false,
            );
        }

        // Izin tidak mencukupi.
        if ($status === 403 || in_array((int) $code, [10, 200], true)) {
            return ReplyResult::fail(
                errorMessage: 'Izin aplikasi Meta tidak mencukupi untuk membalas komentar Instagram.',
                errorCode: $code,
                retryable: false,
            );
        }

        // Komentar tidak ditemukan, tersembunyi, atau video live.
        $lower = mb_strtolower($rawMessage);
        if (
            (int) $code === 100
            || $subcode === 33
            || str_contains($lower, 'does not exist')
            || str_contains($lower, 'hidden')
            || str_contains($lower, 'live')
            || str_contains($lower, 'deleted')
        ) {
            return ReplyResult::fail(
                errorMessage: 'Komentar tidak dapat dibalas (mungkin sudah dihapus, tersembunyi, atau berasal dari siaran langsung).',
                errorCode: $code,
                retryable: false,
            );
        }

        return ReplyResult::fail(
            errorMessage: 'Gagal membalas komentar Instagram (kode '.$code.').',
            errorCode: $code,
            retryable: false,
        );
    }
}
