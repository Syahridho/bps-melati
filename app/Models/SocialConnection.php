<?php

namespace App\Models;

use App\Enums\SocialConnectionStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SocialConnection extends Model
{
    protected $fillable = [
        'provider',
        'external_channel_id',
        'channel_title',
        'access_token',
        'refresh_token',
        'expires_at',
        'token_status',
        'token_expires_at',
        'last_checked_at',
        'scopes',
        'status',
        'connected_by',
        'connected_at',
        'last_error',
        'last_error_code',
        'last_used_at',
    ];

    protected $hidden = [
        'access_token',
        'refresh_token',
    ];

    protected function casts(): array
    {
        return [
            'access_token' => 'encrypted',
            'refresh_token' => 'encrypted',
            'expires_at' => 'datetime',
            'token_expires_at' => 'datetime',
            'last_checked_at' => 'datetime',
            'connected_at' => 'datetime',
            'last_used_at' => 'datetime',
            'status' => SocialConnectionStatus::class,
        ];
    }

    public function connectedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'connected_by');
    }

    public function isConnected(): bool
    {
        return $this->status === SocialConnectionStatus::Connected && filled($this->access_token);
    }

    /**
     * Ringkasan aman untuk UI tanpa pernah menyertakan token atau kredensial.
     *
     * @return array{
     *     provider: string,
     *     status: string,
     *     external_channel_id: string|null,
     *     channel_title: string|null,
     *     connected_at: string|null,
     *     connected_by_name: string|null,
     *     last_error: string|null,
     *     last_used_at: string|null,
     *     channel_mismatch: bool,
     *     configured_channel_id: string|null,
     *     oauth_configured: bool,
     *     app_testing: bool
     * }
     */
    public function toPublicSummary(?string $configuredChannelId = null, bool $oauthConfigured = false, bool $appTesting = false): array
    {
        $statusValue = $this->status instanceof SocialConnectionStatus
            ? $this->status->value
            : (string) $this->status;

        $channelMismatch = $statusValue === SocialConnectionStatus::Connected->value
            && filled($configuredChannelId)
            && filled($this->external_channel_id)
            && $this->external_channel_id !== $configuredChannelId;

        return [
            'provider' => $this->provider,
            'status' => $statusValue,
            'external_channel_id' => $this->external_channel_id,
            'channel_title' => $this->channel_title,
            'connected_at' => $this->connected_at?->toIso8601String(),
            'connected_by_name' => $this->connectedBy?->name,
            'last_error' => $this->last_error,
            'last_used_at' => $this->last_used_at?->toIso8601String(),
            'token_status' => $this->token_status,
            'token_expires_at' => $this->token_expires_at?->toIso8601String(),
            'last_checked_at' => $this->last_checked_at?->toIso8601String(),
            'last_error_code' => $this->last_error_code,
            'channel_mismatch' => $channelMismatch,
            'configured_channel_id' => $configuredChannelId ?: null,
            'oauth_configured' => $oauthConfigured,
            'app_testing' => $appTesting,
        ];
    }

    /**
     * Ringkasan default saat belum ada record koneksi di database.
     *
     * @return array<string, mixed>
     */
    public static function disconnectedSummary(string $provider = 'youtube', ?string $configuredChannelId = null, bool $oauthConfigured = false, bool $appTesting = false): array
    {
        return [
            'provider' => $provider,
            'status' => SocialConnectionStatus::Disconnected->value,
            'external_channel_id' => null,
            'channel_title' => null,
            'connected_at' => null,
            'connected_by_name' => null,
            'last_error' => null,
            'last_used_at' => null,
            'token_status' => null,
            'token_expires_at' => null,
            'last_checked_at' => null,
            'last_error_code' => null,
            'channel_mismatch' => false,
            'configured_channel_id' => $configuredChannelId ?: null,
            'oauth_configured' => $oauthConfigured,
            'app_testing' => $appTesting,
        ];
    }
}
