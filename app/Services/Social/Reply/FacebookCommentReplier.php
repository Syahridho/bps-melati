<?php

namespace App\Services\Social\Reply;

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
        $token = trim((string) config('services.meta.page_token', ''));
        if ($token === '') {
            return ReplyResult::fail(
                errorMessage: 'Token akses Meta belum dikonfigurasi.',
                errorCode: 'missing_token',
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

        // Versi Graph API harus sama dengan yang dipakai FacebookCommentFetcher.
        $version = trim((string) config('services.meta.graph_version', 'v19.0'));
        $timeout = max(5, (int) config('services.social_import.reply.timeout', 15));
        $connectTimeout = max(2, (int) config('services.social_import.reply.connect_timeout', 5));

        // Catatan: komentar Facebook dibalas lewat endpoint /comments (bukan /replies
        // seperti Instagram), dan ID komentar dipakai apa adanya: {post-id}_{comment-id}.
        $url = "https://graph.facebook.com/{$version}/{$externalCommentId}/comments";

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
                'target_external_id' => $externalCommentId,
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
                'target_external_id' => $externalCommentId,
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

        return $this->mapErrorResponse($externalCommentId, $response);
    }

    private function mapErrorResponse(string $externalCommentId, Response $response): ReplyResult
    {
        $status = $response->status();
        $error = (array) $response->json('error', []);
        $code = isset($error['code']) ? (string) $error['code'] : (string) $status;
        $subcode = isset($error['error_subcode']) ? (int) $error['error_subcode'] : null;
        $rawMessage = (string) ($error['message'] ?? '');

        Log::warning('Facebook Graph API menolak balasan komentar.', [
            'platform' => 'facebook',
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

        // Izin tidak mencukupi (butuh pages_manage_engagement pada Page Access Token).
        if ($status === 403 || in_array((int) $code, [10, 200], true)) {
            return ReplyResult::fail(
                errorMessage: 'Izin aplikasi Meta tidak mencukupi untuk membalas komentar Facebook (perlu pages_manage_engagement).',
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
                errorMessage: 'Komentar tidak dapat dibalas (mungkin sudah dihapus atau tidak lagi tersedia).',
                errorCode: $code,
                retryable: false,
            );
        }

        return ReplyResult::fail(
            errorMessage: 'Gagal membalas komentar Facebook (kode '.$code.').',
            errorCode: $code,
            retryable: false,
        );
    }
}
