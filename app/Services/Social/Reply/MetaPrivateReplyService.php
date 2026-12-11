<?php

namespace App\Services\Social\Reply;

use App\Services\Social\MetaTokenService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class MetaPrivateReplyService
{
    public function sendPrivateReply(string $platform, string $externalCommentId, string $message): PrivateReplyResult
    {
        $externalCommentId = trim($externalCommentId);
        if ($externalCommentId === '') {
            return PrivateReplyResult::fail(
                errorMessage: 'ID komentar asal tidak ditemukan untuk mengirim DM.',
                errorCode: 'missing_external_id',
            );
        }

        $version = trim((string) config('services.meta.graph_version', 'v19.0'));
        $timeout = max(5, (int) config('services.social_import.reply.timeout', 15));
        $connectTimeout = max(2, (int) config('services.social_import.reply.connect_timeout', 5));

        if ($platform === 'facebook') {
            $pageId = trim((string) config('services.meta.page_id', ''));
            if ($pageId === '') {
                return PrivateReplyResult::fail(
                    errorMessage: 'Page ID Facebook belum dikonfigurasi.',
                    errorCode: 'missing_page_id',
                );
            }
            $token = app(MetaTokenService::class)->resolvePageToken($pageId);
            if ($token === null) {
                return PrivateReplyResult::fail(
                    errorMessage: 'Page Access Token Facebook belum tersedia atau tidak valid.',
                    errorCode: 'missing_page_token',
                );
            }
            $endpoint = "/{$pageId}/messages";
        } elseif ($platform === 'instagram') {
            $igUserId = trim((string) config('services.meta.ig_user_id', ''));
            if ($igUserId === '') {
                return PrivateReplyResult::fail(
                    errorMessage: 'Instagram Business User ID belum dikonfigurasi.',
                    errorCode: 'missing_ig_user_id',
                );
            }
            if (trim((string) config('services.meta.page_token', '')) === '') {
                return PrivateReplyResult::fail(
                    errorMessage: 'Token akses Meta belum dikonfigurasi.',
                    errorCode: 'missing_token',
                );
            }
            $pageId = trim((string) config('services.meta.page_id', ''));
            $token = app(MetaTokenService::class)->resolvePageToken($pageId !== '' ? $pageId : null);
            if ($token === null) {
                return PrivateReplyResult::fail(
                    errorMessage: 'Page Access Token Meta belum tersedia atau tidak valid.',
                    errorCode: 'missing_page_token',
                );
            }
            $endpoint = "/{$igUserId}/messages";
        } else {
            return PrivateReplyResult::fail(
                errorMessage: 'Platform ini tidak mendukung pengiriman DM.',
                errorCode: 'unsupported_platform',
            );
        }

        $url = "https://graph.facebook.com/{$version}{$endpoint}";

        return $this->dispatchMessageRequest(
            $platform,
            $endpoint,
            $url,
            $token,
            $externalCommentId,
            [
                'recipient' => ['comment_id' => $externalCommentId],
                'message' => ['text' => $message],
            ],
            $connectTimeout,
            $timeout,
        );
    }

    public function sendDirectMessage(string $igsid, string $message): PrivateReplyResult
    {
        $igsid = trim($igsid);
        if ($igsid === '') {
            return PrivateReplyResult::fail(
                errorMessage: 'IGSID pengirim tidak ditemukan untuk mengirim DM.',
                errorCode: 'missing_igsid',
            );
        }

        $igUserId = trim((string) config('services.meta.ig_user_id', ''));
        if ($igUserId === '') {
            return PrivateReplyResult::fail(
                errorMessage: 'Instagram Business User ID belum dikonfigurasi.',
                errorCode: 'missing_ig_user_id',
            );
        }

        if (trim((string) config('services.meta.page_token', '')) === '') {
            return PrivateReplyResult::fail(
                errorMessage: 'Token akses Meta belum dikonfigurasi.',
                errorCode: 'missing_token',
            );
        }

        $pageId = trim((string) config('services.meta.page_id', ''));
        $token = app(MetaTokenService::class)->resolvePageToken($pageId !== '' ? $pageId : null);
        if ($token === null) {
            return PrivateReplyResult::fail(
                errorMessage: 'Page Access Token Meta belum tersedia atau tidak valid.',
                errorCode: 'missing_page_token',
            );
        }

        $version = trim((string) config('services.meta.graph_version', 'v19.0'));
        $timeout = max(5, (int) config('services.social_import.reply.timeout', 15));
        $connectTimeout = max(2, (int) config('services.social_import.reply.connect_timeout', 5));
        $endpoint = "/{$igUserId}/messages";
        $url = "https://graph.facebook.com/{$version}{$endpoint}";

        Log::info('[IG-DM-SEND] Mengirim DM via Send API.', [
            'endpoint' => $endpoint,
            'recipient_igsid' => $igsid,
        ]);

        return $this->dispatchMessageRequest(
            'instagram',
            $endpoint,
            $url,
            $token,
            $igsid,
            [
                'recipient' => ['id' => $igsid],
                'message' => ['text' => $message],
                'messaging_type' => 'RESPONSE',
            ],
            $connectTimeout,
            $timeout,
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function dispatchMessageRequest(
        string $platform,
        string $endpoint,
        string $url,
        string $token,
        string $targetId,
        array $payload,
        int $connectTimeout,
        int $timeout,
    ): PrivateReplyResult {
        try {
            $response = Http::withToken($token)
                ->acceptJson()
                ->asJson()
                ->connectTimeout($connectTimeout)
                ->timeout($timeout)
                ->post($url, $payload);
        } catch (ConnectionException $e) {
            Log::warning('Koneksi ke Meta Graph API timeout/terputus saat mengirim DM.', [
                'platform' => $platform,
                'endpoint' => $endpoint,
                'target_external_id' => $targetId,
                'error' => $e->getMessage(),
            ]);

            return PrivateReplyResult::fail(
                errorMessage: 'Koneksi ke Meta terputus atau timeout. Sistem akan mencoba ulang.',
                errorCode: 'connection_error',
                rawError: $e->getMessage(),
                retryable: true,
            );
        } catch (\Throwable $e) {
            Log::warning('Gagal mengirim DM lewat Meta Graph API.', [
                'platform' => $platform,
                'endpoint' => $endpoint,
                'target_external_id' => $targetId,
                'error' => $e->getMessage(),
            ]);

            return PrivateReplyResult::fail(
                errorMessage: 'Terjadi gangguan saat menghubungi Meta. Sistem akan mencoba ulang.',
                errorCode: 'unexpected_error',
                rawError: $e->getMessage(),
                retryable: true,
            );
        }

        if ($response->successful()) {
            $messageId = trim((string) $response->json('message_id', ''));
            $recipientId = trim((string) $response->json('recipient_id', ''));

            if ($messageId === '') {
                Log::warning('Meta Graph API merespons sukses tanpa message_id saat mengirim DM.', [
                    'platform' => $platform,
                    'endpoint' => $endpoint,
                    'target_external_id' => $targetId,
                ]);

                return PrivateReplyResult::fail(
                    errorMessage: 'Meta tidak mengembalikan message_id untuk pengiriman DM.',
                    errorCode: 'missing_message_id',
                    rawError: 'Response did not contain message_id',
                );
            }

            Log::info('[IG-DM-SEND] DM berhasil dikirim via Meta Graph API.', [
                'platform' => $platform,
                'endpoint' => $endpoint,
                'message_id' => $messageId,
                'recipient_id' => $recipientId !== '' ? $recipientId : null,
            ]);

            return PrivateReplyResult::ok(
                messageId: $messageId,
                recipientId: $recipientId !== '' ? $recipientId : null,
            );
        }

        return $this->mapErrorResponse($platform, $endpoint, $targetId, $response);
    }

    private function mapErrorResponse(string $platform, string $endpoint, string $externalCommentId, Response $response): PrivateReplyResult
    {
        $status = $response->status();
        $error = (array) $response->json('error', []);
        $code = isset($error['code']) ? (string) $error['code'] : (string) $status;
        $subcode = isset($error['error_subcode']) ? (int) $error['error_subcode'] : null;
        $rawMessage = trim((string) ($error['message'] ?? ''));
        $rawSummary = $rawMessage !== '' ? Str::limit($rawMessage, 300) : "HTTP {$status}";

        Log::warning('Meta Graph API menolak pengiriman DM.', [
            'platform' => $platform,
            'endpoint' => $endpoint,
            'target_external_id' => $externalCommentId,
            'http_status' => $status,
            'graph_code' => $code,
            'graph_subcode' => $subcode,
            'fbtrace_id' => $error['fbtrace_id'] ?? null,
        ]);

        // Error sementara (rate limit / 5xx / gangguan sementara Meta) -> retryable.
        if ($status === 429 || $status >= 500 || in_array((int) $code, [1, 2, 4, 17, 32, 613], true)) {
            return PrivateReplyResult::fail(
                errorMessage: 'Server Meta sedang sibuk atau terkena batas permintaan sementara. Sistem akan mencoba ulang.',
                errorCode: $code,
                errorSubcode: $subcode,
                rawError: $rawSummary,
                retryable: true,
            );
        }

        if ((int) $code === 190) {
            app(MetaTokenService::class)->forgetPageToken();
            app(MetaTokenService::class)->markInvalid('190', 'Token akses Meta kedaluwarsa atau tidak valid saat mengirim DM.');

            return PrivateReplyResult::fail(
                errorMessage: 'Token akses Meta kedaluwarsa atau tidak valid. Minta Administrator mengganti token.',
                errorCode: '190',
                errorSubcode: $subcode,
                rawError: $rawSummary,
            );
        }

        if ($subcode === 2534022 || preg_match('/2534022|24.?hour/i', $rawMessage) === 1) {
            return PrivateReplyResult::fail(
                errorMessage: 'Jendela 24 jam sudah berakhir. Pelapor perlu mengirim DM lagi.',
                errorCode: $code,
                errorSubcode: $subcode,
                rawError: $rawSummary,
            );
        }

        if ((int) $code === 2018278 || $subcode === 2018278 || preg_match('/outside.*window|2018278/i', $rawMessage) === 1) {
            return PrivateReplyResult::fail(
                errorMessage: 'Jendela waktu 7 hari untuk mengirim DM ke komentar ini sudah lewat. Balas di komentar.',
                errorCode: '2018278',
                errorSubcode: $subcode,
                rawError: $rawSummary,
            );
        }

        if (in_array((int) $code, [10, 200], true)) {
            return PrivateReplyResult::fail(
                errorMessage: 'Izin instagram_manage_messages belum disetujui atau penerima belum menjadi Instagram Tester di aplikasi Meta (mode pengembangan).',
                errorCode: $code,
                errorSubcode: $subcode,
                rawError: $rawSummary,
            );
        }

        if ((int) $code === 551) {
            return PrivateReplyResult::fail(
                errorMessage: 'Penerima tidak tersedia atau tidak dapat menerima pesan DM saat ini.',
                errorCode: '551',
                errorSubcode: $subcode,
                rawError: $rawSummary,
            );
        }

        if ((int) $code === 100) {
            return PrivateReplyResult::fail(
                errorMessage: "Parameter tidak valid (komentar mungkin sudah dihapus atau sudah dibalas lewat DM). ({$rawSummary})",
                errorCode: '100',
                errorSubcode: $subcode,
                rawError: $rawSummary,
            );
        }

        return PrivateReplyResult::fail(
            errorMessage: "Gagal mengirim DM ke {$platform} (kode {$code}): {$rawSummary}",
            errorCode: $code,
            errorSubcode: $subcode,
            rawError: $rawSummary,
        );
    }
}
