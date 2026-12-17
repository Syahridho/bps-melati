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

    public function sendDirectMessage(string $recipientId, string $message, bool $within24h = true, string $platform = 'instagram'): PrivateReplyResult
    {
        $recipientId = trim($recipientId);
        $isFacebook = $platform === 'facebook';

        if ($recipientId === '') {
            return PrivateReplyResult::fail(
                errorMessage: $isFacebook
                    ? 'PSID pengirim tidak ditemukan untuk mengirim DM Facebook.'
                    : 'IGSID pengirim tidak ditemukan untuk mengirim DM.',
                errorCode: $isFacebook ? 'missing_psid' : 'missing_igsid',
            );
        }

        $pageId = trim((string) config('services.meta.page_id', ''));
        $igUserId = trim((string) config('services.meta.ig_user_id', ''));

        if ($isFacebook && $pageId === '') {
            return PrivateReplyResult::fail(
                errorMessage: 'Facebook Page ID belum dikonfigurasi.',
                errorCode: 'missing_page_id',
            );
        }

        if (! $isFacebook && $igUserId === '') {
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
        $endpoint = $isFacebook ? "/{$pageId}/messages" : "/{$igUserId}/messages";
        $url = "https://graph.facebook.com/{$version}{$endpoint}";

        $useHumanAgent = (bool) config('services.meta.use_human_agent_tag', true);
        $payload = [
            'recipient' => ['id' => $recipientId],
            'message' => ['text' => $message],
            'messaging_type' => (! $within24h && $useHumanAgent) ? 'MESSAGE_TAG' : 'RESPONSE',
        ];
        if (! $within24h && $useHumanAgent) {
            $payload['tag'] = 'HUMAN_AGENT';
        }

        Log::info($isFacebook ? '[FB-DM-SEND] Mengirim DM Messenger via Send API.' : '[IG-DM-SEND] Mengirim DM via Send API.', [
            'endpoint' => $endpoint,
            $isFacebook ? 'recipient_psid' : 'recipient_igsid' => $recipientId,
            'messaging_type' => $payload['messaging_type'],
        ]);

        $result = $this->dispatchMessageRequest(
            $isFacebook ? 'facebook' : 'instagram',
            $endpoint,
            $url,
            $token,
            $recipientId,
            $payload,
            $connectTimeout,
            $timeout,
        );

        // Jika MESSAGE_TAG (HUMAN_AGENT) ditolak izinnya (kode 10/200), coba sekali lagi dengan RESPONSE
        // untuk kasus pelapor sebenarnya baru mengirim DM < 24 jam yang belum tersinkron.
        if (
            ! $result->success
            && $payload['messaging_type'] === 'MESSAGE_TAG'
            && in_array((int) ($result->errorCode ?? 0), [10, 200], true)
        ) {
            $responsePayload = [
                'recipient' => ['id' => $recipientId],
                'message' => ['text' => $message],
                'messaging_type' => 'RESPONSE',
            ];

            Log::info($isFacebook ? '[FB-DM-SEND] Fallback MESSAGE_TAG -> RESPONSE.' : '[IG-DM-SEND] Fallback MESSAGE_TAG -> RESPONSE.', [
                'endpoint' => $endpoint,
                $isFacebook ? 'recipient_psid' : 'recipient_igsid' => $recipientId,
            ]);

            $fallbackResult = $this->dispatchMessageRequest(
                $isFacebook ? 'facebook' : 'instagram',
                $endpoint,
                $url,
                $token,
                $recipientId,
                $responsePayload,
                $connectTimeout,
                $timeout,
            );

            if ($fallbackResult->success) {
                return $fallbackResult;
            }
        }

        // Pada integrasi Instagram API with Facebook Login (Page Access Token via graph.facebook.com),
        // sebagian app/versi Graph mewajibkan endpoint /{page_id}/messages untuk Send API berbasis IGSID.
        if (
            ! $result->success
            && ! $isFacebook
            && $within24h
            && $pageId !== ''
            && $pageId !== $igUserId
            && in_array((int) ($result->errorCode ?? 0), [10, 200], true)
        ) {
            $pageEndpoint = "/{$pageId}/messages";
            $pageUrl = "https://graph.facebook.com/{$version}{$pageEndpoint}";
            $pagePayload = [
                'recipient' => ['id' => $recipientId],
                'message' => ['text' => $message],
                'messaging_type' => 'RESPONSE',
            ];

            Log::info('[IG-DM-SEND] Fallback endpoint /{ig_user_id}/messages -> /{page_id}/messages.', [
                'endpoint' => $pageEndpoint,
                'recipient_igsid' => $recipientId,
            ]);

            $pageFallbackResult = $this->dispatchMessageRequest(
                'instagram',
                $pageEndpoint,
                $pageUrl,
                $token,
                $recipientId,
                $pagePayload,
                $connectTimeout,
                $timeout,
            );

            if ($pageFallbackResult->success) {
                return $pageFallbackResult;
            }
        }

        return $result;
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
            'graph_type' => $error['type'] ?? null,
            'graph_code' => $code,
            'graph_subcode' => $subcode,
            'graph_message' => $rawSummary,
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

        if (
            $subcode === 2534022
            || (int) $code === 2018278
            || $subcode === 2018278
            || preg_match('/2534022|2018278|outside.*window|24.?hour/i', $rawMessage) === 1
        ) {
            return PrivateReplyResult::fail(
                errorMessage: 'Instagram menolak DM karena di luar jendela pengiriman. Pelapor perlu mengirim DM baru, atau izin Human Agent belum aktif di app Meta.',
                errorCode: (int) $code === 2018278 || $subcode === 2018278 ? '2018278' : $code,
                errorSubcode: $subcode,
                rawError: $rawSummary,
            );
        }

        if (in_array((int) $code, [10, 200], true)) {
            return PrivateReplyResult::fail(
                errorMessage: 'App Meta belum punya izin mengirim DM ke akun ini (cek mode Development/Live dan App Review).',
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
            errorMessage: $rawMessage !== '' ? $rawMessage : "Gagal mengirim DM ke {$platform} (kode {$code}): {$rawSummary}",
            errorCode: $code,
            errorSubcode: $subcode,
            rawError: $rawSummary,
        );
    }
}
