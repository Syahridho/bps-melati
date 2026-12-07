<?php

namespace App\Services\Social;

use App\Enums\SocialConnectionStatus;
use App\Enums\UserRole;
use App\Models\SocialConnection;
use App\Models\User;
use App\Notifications\YouTubeNeedsReauthNotification;
use App\Services\AuditLogger;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

class YouTubeOAuthService
{
    public const PROVIDER = 'youtube';

    private const AUTH_ENDPOINT = 'https://accounts.google.com/o/oauth2/v2/auth';

    private const TOKEN_ENDPOINT = 'https://oauth2.googleapis.com/token';

    private const REVOKE_ENDPOINT = 'https://oauth2.googleapis.com/revoke';

    private const CHANNELS_ENDPOINT = 'https://www.googleapis.com/youtube/v3/channels';

    public function isConfigured(): bool
    {
        return $this->clientId() !== ''
            && $this->clientSecret() !== ''
            && $this->redirectUri() !== '';
    }

    public function buildAuthorizationUrl(string $state): string
    {
        if (! $this->isConfigured()) {
            throw new YouTubeOAuthException(
                'Kredensial OAuth YouTube (client ID, client secret, atau redirect URI) belum dikonfigurasi.',
                'oauth_not_configured',
            );
        }

        $query = http_build_query([
            'client_id' => $this->clientId(),
            'redirect_uri' => $this->redirectUri(),
            'response_type' => 'code',
            'scope' => $this->scope(),
            'access_type' => 'offline',
            'prompt' => 'consent',
            'include_granted_scopes' => 'true',
            'state' => $state,
        ], '', '&', PHP_QUERY_RFC3986);

        return self::AUTH_ENDPOINT.'?'.$query;
    }

    public function exchangeAndConnect(string $code, User $actor): SocialConnection
    {
        if (! $this->isConfigured()) {
            throw new YouTubeOAuthException(
                'Kredensial OAuth YouTube belum dikonfigurasi.',
                'oauth_not_configured',
            );
        }

        try {
            $tokenResponse = Http::asForm()
                ->connectTimeout(max(2, (int) config('services.social_import.reply.connect_timeout', 5)))
                ->timeout(20)
                ->post(self::TOKEN_ENDPOINT, [
                    'code' => $code,
                    'client_id' => $this->clientId(),
                    'client_secret' => $this->clientSecret(),
                    'redirect_uri' => $this->redirectUri(),
                    'grant_type' => 'authorization_code',
                ]);
        } catch (ConnectionException $e) {
            Log::warning('Koneksi ke Google OAuth token endpoint terputus.', ['error' => $e->getMessage()]);

            throw new YouTubeOAuthException(
                'Gagal menghubungi server Google OAuth. Periksa koneksi jaringan dan coba lagi.',
                'connection_error',
                true,
            );
        }

        if ($tokenResponse->failed()) {
            $error = (string) ($tokenResponse->json('error') ?? 'token_exchange_failed');
            Log::warning('Penukaran kode OAuth YouTube gagal.', [
                'status' => $tokenResponse->status(),
                'oauth_error' => $error,
            ]);

            throw new YouTubeOAuthException(
                'Gagal menukar kode otorisasi Google ('.$error.'). Silakan coba hubungkan ulang.',
                $error,
            );
        }

        $accessToken = trim((string) $tokenResponse->json('access_token', ''));
        $refreshToken = trim((string) $tokenResponse->json('refresh_token', ''));
        $expiresIn = (int) $tokenResponse->json('expires_in', 3600);
        $scopes = trim((string) $tokenResponse->json('scope', $this->scope()));

        if ($accessToken === '') {
            throw new YouTubeOAuthException(
                'Google tidak mengembalikan access token yang valid.',
                'missing_access_token',
            );
        }

        if ($refreshToken === '') {
            throw new YouTubeOAuthException(
                'Google tidak memberikan refresh token. Pastikan Anda menyetujui semua izin yang diminta lalu coba hubungkan ulang.',
                'missing_refresh_token',
            );
        }

        $channel = $this->fetchOwnChannel($accessToken);
        $configuredChannelId = $this->configuredChannelId();

        if ($configuredChannelId !== '' && $channel['id'] !== $configuredChannelId) {
            throw new YouTubeOAuthException(
                'Akun Google ini bukan pemilik channel yang dipantau. Jika menggunakan Brand Account, pastikan memilih channel yang benar saat login Google.',
                'channel_mismatch',
            );
        }

        $connection = SocialConnection::updateOrCreate(
            ['provider' => self::PROVIDER],
            [
                'external_channel_id' => $channel['id'],
                'channel_title' => $channel['title'],
                'access_token' => $accessToken,
                'refresh_token' => $refreshToken,
                'expires_at' => now()->addSeconds(max(60, $expiresIn)),
                'scopes' => $scopes,
                'status' => SocialConnectionStatus::Connected,
                'connected_by' => $actor->id,
                'connected_at' => now(),
                'last_error' => null,
            ],
        );

        Cache::forget('youtube:needs_reauth_notified');

        AuditLogger::log(
            eventType: 'social_connection.connected',
            category: 'settings',
            actor: $actor,
            meta: [
                'provider' => self::PROVIDER,
                'channel_id' => $channel['id'],
                'channel_title' => $channel['title'],
            ],
        );

        return $connection;
    }

    public function getValidAccessToken(): string
    {
        $connection = SocialConnection::where('provider', self::PROVIDER)->first();

        if ($connection === null || $connection->status === SocialConnectionStatus::Disconnected || blank($connection->access_token)) {
            throw new YouTubeOAuthException(
                'YouTube belum terhubung, hubungi admin.',
                'not_connected',
                false,
            );
        }

        if ($connection->status === SocialConnectionStatus::NeedsReauth) {
            throw new YouTubeOAuthException(
                'YouTube perlu dihubungkan ulang.',
                'needs_reauth',
                false,
            );
        }

        if ($connection->expires_at === null || $connection->expires_at->gt(now()->addMinutes(2))) {
            return (string) $connection->access_token;
        }

        return Cache::lock('social_connection:youtube:refresh', 15)->block(10, function () use ($connection): string {
            $connection->refresh();

            if ($connection->status === SocialConnectionStatus::Disconnected || blank($connection->access_token)) {
                throw new YouTubeOAuthException('YouTube belum terhubung, hubungi admin.', 'not_connected', false);
            }

            if ($connection->status === SocialConnectionStatus::NeedsReauth) {
                throw new YouTubeOAuthException('YouTube perlu dihubungkan ulang.', 'needs_reauth', false);
            }

            if ($connection->expires_at === null || $connection->expires_at->gt(now()->addMinutes(2))) {
                return (string) $connection->access_token;
            }

            $refreshToken = trim((string) ($connection->refresh_token ?? ''));
            if ($refreshToken === '') {
                $this->markNeedsReauth('Refresh token YouTube tidak tersedia. Hubungkan ulang di Pengaturan.');

                throw new YouTubeOAuthException('YouTube perlu dihubungkan ulang.', 'needs_reauth', false);
            }

            return $this->refreshAccessToken($connection, $refreshToken);
        });
    }

    public function markNeedsReauth(string $reason): void
    {
        $connection = SocialConnection::where('provider', self::PROVIDER)->first();
        if ($connection !== null) {
            $connection->update([
                'status' => SocialConnectionStatus::NeedsReauth,
                'last_error' => $reason,
            ]);
        }

        if (Cache::add('youtube:needs_reauth_notified', true, now()->addHour())) {
            $admins = User::query()
                ->where('role', UserRole::Admin->value)
                ->where('is_active', true)
                ->get();

            if ($admins->isNotEmpty()) {
                Notification::send($admins, new YouTubeNeedsReauthNotification($reason));
            }
        }

        AuditLogger::log(
            eventType: 'social_connection.needs_reauth',
            category: 'settings',
            actor: null,
            meta: [
                'provider' => self::PROVIDER,
                'reason' => $reason,
            ],
            severity: 'warning',
        );
    }

    public function disconnect(User $actor): void
    {
        $connection = SocialConnection::where('provider', self::PROVIDER)->first();
        if ($connection === null) {
            return;
        }

        $tokenToRevoke = $connection->refresh_token ?: $connection->access_token;
        if (filled($tokenToRevoke)) {
            try {
                Http::asForm()->timeout(10)->post(self::REVOKE_ENDPOINT, [
                    'token' => (string) $tokenToRevoke,
                ]);
            } catch (\Throwable) {
                // Tetap putuskan koneksi lokal meski endpoint revoke Google gagal dijangkau.
            }
        }

        $connection->update([
            'access_token' => null,
            'refresh_token' => null,
            'expires_at' => null,
            'scopes' => null,
            'status' => SocialConnectionStatus::Disconnected,
            'last_error' => null,
        ]);

        AuditLogger::log(
            eventType: 'social_connection.disconnected',
            category: 'settings',
            actor: $actor,
            meta: [
                'provider' => self::PROVIDER,
            ],
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function connectionSummary(): array
    {
        $connection = SocialConnection::with('connectedBy:id,name')
            ->where('provider', self::PROVIDER)
            ->first();

        $configuredChannelId = $this->configuredChannelId();
        $oauthConfigured = $this->isConfigured();
        $appTesting = (bool) config('services.youtube.oauth_app_testing', true);

        if ($connection === null) {
            return SocialConnection::disconnectedSummary(
                self::PROVIDER,
                $configuredChannelId,
                $oauthConfigured,
                $appTesting,
            );
        }

        return $connection->toPublicSummary($configuredChannelId, $oauthConfigured, $appTesting);
    }

    public function isConnected(): bool
    {
        $connection = SocialConnection::where('provider', self::PROVIDER)->first();

        return $connection !== null && $connection->isConnected();
    }

    /**
     * @return array{id: string, title: string}
     */
    private function fetchOwnChannel(string $accessToken): array
    {
        try {
            $response = Http::withToken($accessToken)
                ->timeout(20)
                ->get(self::CHANNELS_ENDPOINT, [
                    'part' => 'id,snippet',
                    'mine' => 'true',
                ]);
        } catch (ConnectionException $e) {
            Log::warning('Koneksi ke YouTube channels.list terputus.', ['error' => $e->getMessage()]);

            throw new YouTubeOAuthException(
                'Gagal memverifikasi channel YouTube. Periksa koneksi jaringan dan coba lagi.',
                'connection_error',
                true,
            );
        }

        if ($response->failed()) {
            Log::warning('YouTube channels.list gagal saat verifikasi OAuth.', [
                'status' => $response->status(),
                'reason' => $response->json('error.errors.0.reason'),
            ]);

            throw new YouTubeOAuthException(
                'Gagal memverifikasi kepemilikan channel YouTube.',
                'channel_verification_failed',
            );
        }

        $first = $response->json('items.0');
        if (! is_array($first) || empty($first['id'])) {
            throw new YouTubeOAuthException(
                'Akun Google ini tidak memiliki channel YouTube.',
                'channel_not_found',
            );
        }

        return [
            'id' => (string) $first['id'],
            'title' => (string) ($first['snippet']['title'] ?? 'Channel YouTube'),
        ];
    }

    private function refreshAccessToken(SocialConnection $connection, string $refreshToken): string
    {
        try {
            $response = Http::asForm()
                ->connectTimeout(max(2, (int) config('services.social_import.reply.connect_timeout', 5)))
                ->timeout(20)
                ->post(self::TOKEN_ENDPOINT, [
                    'client_id' => $this->clientId(),
                    'client_secret' => $this->clientSecret(),
                    'refresh_token' => $refreshToken,
                    'grant_type' => 'refresh_token',
                ]);
        } catch (ConnectionException $e) {
            Log::warning('Koneksi ke Google OAuth saat refresh token terputus.', ['error' => $e->getMessage()]);

            throw new YouTubeOAuthException(
                'Koneksi ke Google terputus saat memperbarui token YouTube.',
                'connection_error',
                true,
            );
        }

        if ($response->failed()) {
            $oauthError = (string) ($response->json('error') ?? '');
            Log::warning('Refresh token YouTube gagal.', [
                'status' => $response->status(),
                'oauth_error' => $oauthError,
            ]);

            if ($oauthError === 'invalid_grant' || $response->status() === 400 || $response->status() === 401) {
                $this->markNeedsReauth('Token akses YouTube dicabut atau kedaluwarsa. Hubungkan ulang di Pengaturan.');

                throw new YouTubeOAuthException('YouTube perlu dihubungkan ulang.', 'invalid_grant', false);
            }

            throw new YouTubeOAuthException(
                'Gagal memperbarui token YouTube sementara. Sistem akan mencoba ulang.',
                $oauthError !== '' ? $oauthError : 'refresh_failed',
                $response->status() === 429 || $response->status() >= 500,
            );
        }

        $newAccessToken = trim((string) $response->json('access_token', ''));
        if ($newAccessToken === '') {
            throw new YouTubeOAuthException(
                'Google tidak mengembalikan access token baru.',
                'empty_access_token',
                false,
            );
        }

        $expiresIn = (int) $response->json('expires_in', 3600);
        $newRefreshToken = trim((string) $response->json('refresh_token', ''));

        $update = [
            'access_token' => $newAccessToken,
            'expires_at' => now()->addSeconds(max(60, $expiresIn)),
            'status' => SocialConnectionStatus::Connected,
            'last_error' => null,
        ];

        if ($newRefreshToken !== '') {
            $update['refresh_token'] = $newRefreshToken;
        }

        $connection->update($update);

        return $newAccessToken;
    }

    private function clientId(): string
    {
        return trim((string) config('services.youtube.oauth_client_id', ''));
    }

    private function clientSecret(): string
    {
        return trim((string) config('services.youtube.oauth_client_secret', ''));
    }

    private function redirectUri(): string
    {
        return trim((string) config('services.youtube.oauth_redirect_uri', ''));
    }

    private function scope(): string
    {
        return trim((string) config('services.youtube.oauth_scope', 'https://www.googleapis.com/auth/youtube.force-ssl'));
    }

    private function configuredChannelId(): string
    {
        return trim((string) config('services.youtube.channel_id', ''));
    }
}
