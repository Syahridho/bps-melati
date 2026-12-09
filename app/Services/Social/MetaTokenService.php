<?php

namespace App\Services\Social;

use App\Enums\SocialConnectionStatus;
use App\Enums\UserRole;
use App\Models\SocialConnection;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class MetaTokenService
{
    public const PROVIDER = 'instagram';

    private const EXPIRING_DAYS = 7;

    /**
     * Izin yang dibutuhkan untuk membaca dan membalas komentar Facebook Page.
     *
     * @var list<string>
     */
    public const FACEBOOK_REQUIRED_SCOPES = [
        'pages_manage_engagement',
        'pages_read_engagement',
        'pages_show_list',
        'pages_read_user_content',
    ];

    /**
     * Ringkasan aman untuk halaman admin. Token hanya ditampilkan 4 karakter.
     *
     * @return array<string, mixed>
     */
    public function summary(): array
    {
        $connection = $this->connection();
        $token = trim((string) config('services.meta.page_token', ''));
        $expiresAt = $connection?->token_expires_at ?? $connection?->expires_at;
        $diagnostics = Cache::get('meta:diagnostics');
        $diagnostics = is_array($diagnostics) ? $diagnostics : [];

        return [
            'provider' => self::PROVIDER,
            'configured' => $token !== '',
            'token_last_four' => $token !== '' ? mb_substr($token, -4) : null,
            'token_status' => $connection?->token_status ?? ($token !== '' ? 'unchecked' : 'missing'),
            'token_type' => $connection?->channel_title,
            'expires_at' => $expiresAt?->toIso8601String(),
            'never_expires' => $expiresAt === null,
            'last_checked_at' => $connection?->last_checked_at?->toIso8601String(),
            'last_error_code' => $connection?->last_error_code,
            'last_error' => $connection?->last_error,
            'scopes' => $this->scopes($connection),
            'status' => $connection?->status instanceof SocialConnectionStatus
                ? $connection->status->value
                : ($connection?->status ?? SocialConnectionStatus::Disconnected->value),
            'ig_user_id' => config('services.meta.ig_user_id'),
            'ig_username' => config('services.meta.ig_username'),
            'page_id' => config('services.meta.page_id'),
            'checked' => $connection?->last_checked_at !== null,
            'app_credentials_warning' => $diagnostics['app_credentials_warning'] ?? $this->appCredentialsWarning(),
            'facebook' => $diagnostics['facebook'] ?? null,
            'instagram' => $diagnostics['instagram'] ?? null,
        ];
    }

    public function appCredentialsWarning(): ?string
    {
        $appId = trim((string) config('services.meta.app_id', ''));
        $appSecret = trim((string) config('services.meta.app_secret', ''));

        return ($appId === '' || $appSecret === '')
            ? 'App ID/Secret belum dikonfigurasi, sebagian pemeriksaan dilewati.'
            : null;
    }

    /**
     * Ambil Page Access Token terenkripsi untuk Facebook Page tujuan.
     * Jangan pernah menulis nilai token ke log atau pesan error.
     */
    public function resolvePageToken(?string $pageId = null): ?string
    {
        $baseToken = trim((string) config('services.meta.page_token', ''));
        if ($baseToken === '') {
            return null;
        }

        $targetPageId = trim((string) ($pageId ?? config('services.meta.page_id', '')));
        if ($targetPageId === '') {
            return $baseToken;
        }

        $cacheKey = $this->pageTokenCacheKey($targetPageId);
        $cached = Cache::get($cacheKey);
        if (is_string($cached) && $cached !== '') {
            try {
                $decrypted = Crypt::decryptString($cached);
                if ($decrypted !== '') {
                    return $decrypted;
                }
            } catch (\Throwable) {
                Cache::forget($cacheKey);
            }
        }

        $version = trim((string) config('services.meta.graph_version', 'v19.0'));

        // 1. Coba ambil langsung Page Access Token via /{page_id}?fields=access_token.
        try {
            $pageResponse = Http::withToken($baseToken)->timeout(15)->get(
                "https://graph.facebook.com/{$version}/{$targetPageId}",
                ['fields' => 'id,access_token']
            );

            if ($pageResponse->successful()) {
                $resolved = trim((string) $pageResponse->json('access_token', ''));
                if ($resolved !== '') {
                    Cache::put($cacheKey, Crypt::encryptString($resolved), now()->addHours(12));

                    return $resolved;
                }
            }
        } catch (\Throwable $e) {
            Log::warning('Gagal mengambil Page Access Token via /{page_id}.', [
                'page_id' => $targetPageId,
                'error' => $e->getMessage(),
            ]);
        }

        // 2. Fallback: ambil dari /me/accounts (untuk User Token dengan pages_show_list).
        try {
            $accountsResponse = Http::withToken($baseToken)->timeout(15)->get(
                "https://graph.facebook.com/{$version}/me/accounts",
                ['fields' => 'id,name,access_token,tasks']
            );

            if ($accountsResponse->successful()) {
                $accounts = $accountsResponse->json('data', []);
                if (is_array($accounts)) {
                    foreach ($accounts as $account) {
                        if (! is_array($account)) {
                            continue;
                        }
                        if ((string) ($account['id'] ?? '') === $targetPageId) {
                            $resolved = trim((string) ($account['access_token'] ?? ''));
                            if ($resolved !== '') {
                                Cache::put($cacheKey, Crypt::encryptString($resolved), now()->addHours(12));

                                return $resolved;
                            }
                        }
                    }
                }
            }
        } catch (\Throwable $e) {
            Log::warning('Gagal mengambil Page Access Token via /me/accounts.', [
                'page_id' => $targetPageId,
                'error' => $e->getMessage(),
            ]);
        }

        // 3. Cek apakah token yang dikonfigurasi sudah merupakan Page Token untuk $targetPageId.
        try {
            $meResponse = Http::withToken($baseToken)->timeout(15)->get(
                "https://graph.facebook.com/{$version}/me",
                ['fields' => 'id']
            );

            if ($meResponse->successful() && (string) $meResponse->json('id', '') === $targetPageId) {
                Cache::put($cacheKey, Crypt::encryptString($baseToken), now()->addHours(12));

                return $baseToken;
            }
        } catch (\Throwable) {
            // Abaikan dan kembalikan null.
        }

        return null;
    }

    public function forgetPageToken(?string $pageId = null): void
    {
        $targetPageId = trim((string) ($pageId ?? config('services.meta.page_id', '')));
        if ($targetPageId !== '') {
            Cache::forget($this->pageTokenCacheKey($targetPageId));
        }
        Cache::forget('meta:diagnostics');
    }

    private function pageTokenCacheKey(string $pageId): string
    {
        return "meta:page_token:{$pageId}";
    }

    /**
     * @return array<string, mixed>
     */
    public function check(bool $notify = true): array
    {
        $token = trim((string) config('services.meta.page_token', ''));

        if ($token === '') {
            return $this->recordInvalid('missing_token', 'Token akses Meta belum dikonfigurasi.', $notify);
        }

        $version = trim((string) config('services.meta.graph_version', 'v19.0'));
        $appId = trim((string) config('services.meta.app_id', ''));
        $appSecret = trim((string) config('services.meta.app_secret', ''));
        $appCredentialsWarning = $this->appCredentialsWarning();
        $data = [];

        if ($appCredentialsWarning === null) {
            try {
                $response = Http::timeout(15)->get("https://graph.facebook.com/{$version}/debug_token", [
                    'input_token' => $token,
                    'access_token' => $appId.'|'.$appSecret,
                ]);
            } catch (\Throwable) {
                return $this->recordInvalid('network_error', 'Gagal menghubungi Meta untuk memeriksa token.', $notify);
            }

            if ($response->failed()) {
                $error = (array) $response->json('error', []);
                $code = isset($error['code']) ? (string) $error['code'] : (string) $response->status();
                $message = isset($error['message']) ? mb_substr((string) $error['message'], 0, 300) : 'Meta menolak pemeriksaan token.';

                return $this->recordInvalid($code, $message, $notify);
            }

            $data = (array) $response->json('data', []);
            if (! (bool) ($data['is_valid'] ?? false)) {
                $error = (array) ($data['error'] ?? []);
                $code = isset($error['code']) ? (string) $error['code'] : 'invalid_token';
                $message = isset($error['message']) ? mb_substr((string) $error['message'], 0, 300) : 'Token Meta tidak valid.';

                return $this->recordInvalid($code, $message, $notify);
            }
        }

        // Periksa izin yang tergranted pada token via /me/permissions.
        $grantedScopes = isset($data['scopes']) && is_array($data['scopes']) ? $data['scopes'] : [];
        if ($grantedScopes === []) {
            try {
                $permResponse = Http::withToken($token)->timeout(15)->get("https://graph.facebook.com/{$version}/me/permissions");
                if ($permResponse->successful()) {
                    $permRows = $permResponse->json('data', []);
                    if (is_array($permRows)) {
                        foreach ($permRows as $row) {
                            if (is_array($row) && ($row['status'] ?? null) === 'granted' && ! empty($row['permission'])) {
                                $grantedScopes[] = (string) $row['permission'];
                            }
                        }
                    }
                } elseif ($permResponse->status() === 401 || (int) $permResponse->json('error.code', 0) === 190) {
                    $this->forgetPageToken();

                    return $this->recordInvalid('190', 'Token akses Meta tidak valid atau sudah kedaluwarsa.', $notify);
                }
            } catch (\Throwable) {
                // Abaikan bila gagal membaca permissions.
            }
        }

        $grantedScopes = array_values(array_unique($grantedScopes));

        $pageId = trim((string) config('services.meta.page_id', ''));
        $this->forgetPageToken($pageId);
        $resolvedPageToken = $this->resolvePageToken($pageId);

        $permissionChecks = [];
        $missingScopes = [];
        foreach (self::FACEBOOK_REQUIRED_SCOPES as $scope) {
            $ok = in_array($scope, $grantedScopes, true);
            $permissionChecks[] = [
                'scope' => $scope,
                'granted' => $ok,
            ];
            if (! $ok) {
                $missingScopes[] = $scope;
            }
        }

        $fbOk = $resolvedPageToken !== null && $missingScopes === [];
        $fbMessage = $fbOk
            ? 'Page Access Token dan izin balasan Facebook aktif.'
            : ($resolvedPageToken === null
                ? 'Gagal mendapatkan Page Access Token untuk Page ID '.($pageId ?: '-').'.'
                : 'Izin belum lengkap: '.implode(', ', $missingScopes).'.');

        $igOk = in_array('instagram_basic', $grantedScopes, true) && in_array('instagram_manage_comments', $grantedScopes, true);
        $igMessage = $igOk
            ? 'Izin Instagram aktif.'
            : 'Izin Instagram (instagram_basic, instagram_manage_comments) belum lengkap.';

        Cache::put('meta:diagnostics', [
            'app_credentials_warning' => $appCredentialsWarning,
            'facebook' => [
                'ok' => $fbOk,
                'page_id' => $pageId ?: null,
                'page_token_resolved' => $resolvedPageToken !== null,
                'required_permissions' => $permissionChecks,
                'missing_permissions' => $missingScopes,
                'message' => $fbMessage,
            ],
            'instagram' => [
                'ok' => $igOk,
                'ig_user_id' => config('services.meta.ig_user_id'),
                'ig_username' => config('services.meta.ig_username'),
                'message' => $igMessage,
            ],
        ], now()->addHours(12));

        $expiresAt = isset($data['expires_at']) && (int) $data['expires_at'] > 0
            ? Carbon::createFromTimestamp((int) $data['expires_at'])
            : null;
        $expiring = $expiresAt !== null && $expiresAt->lessThanOrEqualTo(now()->addDays(self::EXPIRING_DAYS));

        SocialConnection::updateOrCreate(
            ['provider' => self::PROVIDER],
            [
                'external_channel_id' => (string) config('services.meta.ig_user_id', '') ?: null,
                'channel_title' => isset($data['type'])
                    ? mb_substr((string) $data['type'], 0, 191)
                    : ($resolvedPageToken !== null ? 'USER + PAGE' : 'USER'),
                'expires_at' => $expiresAt,
                'token_expires_at' => $expiresAt,
                'token_status' => $expiring ? 'expiring' : 'valid',
                'last_checked_at' => now(),
                'scopes' => $grantedScopes !== [] ? implode(',', $grantedScopes) : null,
                'status' => $expiring ? SocialConnectionStatus::NeedsReauth : SocialConnectionStatus::Connected,
                'last_error' => $expiring ? 'Token Meta akan kedaluwarsa dalam '.self::EXPIRING_DAYS.' hari.' : null,
                'last_error_code' => null,
                'connected_at' => now(),
            ],
        );

        if ($expiring) {
            $this->storeIssue('Token Meta akan kedaluwarsa dalam '.self::EXPIRING_DAYS.' hari. Perbarui token sekarang.');
        } else {
            Cache::forget('meta:token:issue');
        }

        if ($notify && $expiring) {
            $this->notifyAdmins(
                'Token Meta akan kedaluwarsa',
                'Token Meta akan kedaluwarsa pada '.$expiresAt?->timezone('Asia/Jakarta')->translatedFormat('d F Y H:i').'. Perbarui token.',
                'meta_token_expiring',
            );
        }

        return $this->summary();
    }

    public function markInvalid(string $code, string $message): void
    {
        $safeMessage = Str::limit($message, 300);

        SocialConnection::updateOrCreate(
            ['provider' => self::PROVIDER],
            [
                'status' => SocialConnectionStatus::NeedsReauth,
                'token_status' => 'invalid',
                'last_checked_at' => now(),
                'last_error_code' => $code,
                'last_error' => $safeMessage,
            ],
        );

        $this->notifyAdmins(
            'Token Meta bermasalah',
            'Pengiriman balasan Instagram gagal karena token Meta tidak valid. Perbarui token di Pengaturan.',
            'meta_token_invalid',
        );

        $this->storeIssue('Token Meta tidak valid. Balasan Instagram tidak dapat dikirim sampai token diperbarui.');
    }

    /**
     * Data banner untuk admin; null bila token sehat.
     *
     * @return array{message: string, url: string}|null
     */
    public function issue(): ?array
    {
        $issue = Cache::get('meta:token:issue');

        return is_array($issue) ? $issue : null;
    }

    private function storeIssue(string $message): void
    {
        Cache::put('meta:token:issue', [
            'message' => $message,
            'url' => '/settings/comment-classifier',
        ], now()->addDay());
    }

    private function connection(): ?SocialConnection
    {
        try {
            return SocialConnection::with('connectedBy:id,name')->where('provider', self::PROVIDER)->first();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @return list<string>
     */
    private function scopes(?SocialConnection $connection): array
    {
        $raw = trim((string) ($connection?->scopes ?? ''));
        if ($raw === '') {
            return [];
        }

        return array_values(array_filter(array_map('trim', explode(',', $raw))));
    }

    /**
     * @return array<string, mixed>
     */
    private function recordInvalid(string $code, string $message, bool $notify): array
    {
        $safeMessage = Str::limit($message, 300);

        SocialConnection::updateOrCreate(
            ['provider' => self::PROVIDER],
            [
                'status' => SocialConnectionStatus::NeedsReauth,
                'token_status' => 'invalid',
                'last_checked_at' => now(),
                'last_error_code' => $code,
                'last_error' => $safeMessage,
            ],
        );

        if ($notify) {
            $this->notifyAdmins(
                'Token Meta bermasalah',
                'Token Meta tidak valid: '.$safeMessage,
                'meta_token_invalid',
            );
        }

        $this->storeIssue('Token Meta tidak valid: '.$safeMessage);

        return $this->summary();
    }

    private function notifyAdmins(string $title, string $message, string $type): void
    {
        // Cegah notifikasi berulang setiap scheduler berjalan.
        $dedupeKey = 'meta:token:notified:'.$type.':'.now()->toDateString();
        if (! Cache::add($dedupeKey, true, now()->addDay())) {
            return;
        }

        $admins = User::query()
            ->where('role', UserRole::Admin->value)
            ->where('is_active', true)
            ->pluck('id');

        foreach ($admins as $adminId) {
            DB::table('notifications')->insert([
                'id' => Str::uuid()->toString(),
                'type' => $type,
                'notifiable_type' => User::class,
                'notifiable_id' => (int) $adminId,
                'data' => json_encode([
                    'id' => 0,
                    'ticket_number' => null,
                    'type' => 'integrasi',
                    'title' => $title,
                    'message' => $message,
                    'url' => '/settings/comment-classifier',
                    'actor_name' => null,
                ]),
                'read_at' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }
}
