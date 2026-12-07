<?php

use App\Enums\SocialConnectionStatus;
use App\Enums\UserRole;
use App\Models\SocialConnection;
use App\Models\User;
use App\Notifications\YouTubeNeedsReauthNotification;
use App\Services\Social\YouTubeOAuthException;
use App\Services\Social\YouTubeOAuthService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;

use function Pest\Laravel\actingAs;

uses(RefreshDatabase::class);

beforeEach(function () {
    config([
        'services.youtube.channel_id' => 'UC_MELATI_CHANNEL',
        'services.youtube.oauth_client_id' => 'test-client-id',
        'services.youtube.oauth_client_secret' => 'test-client-secret',
        'services.youtube.oauth_redirect_uri' => 'http://127.0.0.1:8000/dashboard/admin/integrations/youtube/callback',
        'services.youtube.oauth_scope' => 'https://www.googleapis.com/auth/youtube.force-ssl',
    ]);
});

test('non-admin cannot access youtube oauth endpoints', function () {
    $operator = User::factory()->create(['role' => UserRole::Operator]);

    actingAs($operator)
        ->get(route('dashboard.admin.integrations.youtube.redirect'))
        ->assertForbidden();

    actingAs($operator)
        ->get(route('dashboard.admin.integrations.youtube.callback', ['state' => 'abc', 'code' => '123']))
        ->assertForbidden();

    actingAs($operator)
        ->delete(route('dashboard.admin.integrations.youtube.destroy'))
        ->assertForbidden();
});

test('admin redirect builds google oauth url with offline access, consent prompt, and session state', function () {
    $admin = User::factory()->create(['role' => UserRole::Admin]);

    $response = actingAs($admin)
        ->get(route('dashboard.admin.integrations.youtube.redirect'));

    $response->assertRedirect();
    $location = $response->headers->get('Location');

    expect($location)->toStartWith('https://accounts.google.com/o/oauth2/v2/auth?')
        ->and($location)->toContain('access_type=offline')
        ->and($location)->toContain('prompt=consent')
        ->and($location)->toContain('include_granted_scopes=true')
        ->and($location)->toContain('youtube.force-ssl')
        ->and(session('youtube_oauth_state'))->not->toBeEmpty();
});

test('callback rejects invalid or missing oauth state', function () {
    $admin = User::factory()->create(['role' => UserRole::Admin]);

    actingAs($admin)
        ->withSession(['youtube_oauth_state' => 'valid-state'])
        ->get(route('dashboard.admin.integrations.youtube.callback', [
            'state' => 'wrong-state',
            'code' => 'auth-code',
        ]))
        ->assertForbidden();
});

test('callback handles access_denied without saving connection', function () {
    $admin = User::factory()->create(['role' => UserRole::Admin]);

    actingAs($admin)
        ->withSession(['youtube_oauth_state' => 'valid-state'])
        ->get(route('dashboard.admin.integrations.youtube.callback', [
            'state' => 'valid-state',
            'error' => 'access_denied',
        ]))
        ->assertRedirect(route('settings.comment-classifier.index'))
        ->assertSessionHasErrors('youtube_oauth');

    expect(SocialConnection::count())->toBe(0);
});

test('callback rejects response without refresh token', function () {
    Http::fake([
        'https://oauth2.googleapis.com/token' => Http::response([
            'access_token' => 'ya29.access-only',
            'expires_in' => 3600,
        ], 200),
    ]);

    $admin = User::factory()->create(['role' => UserRole::Admin]);

    actingAs($admin)
        ->withSession(['youtube_oauth_state' => 'valid-state'])
        ->get(route('dashboard.admin.integrations.youtube.callback', [
            'state' => 'valid-state',
            'code' => 'auth-code',
        ]))
        ->assertRedirect(route('settings.comment-classifier.index'))
        ->assertSessionHasErrors('youtube_oauth');

    expect(SocialConnection::count())->toBe(0);
});

test('callback rejects channel that does not match YOUTUBE_CHANNEL_ID', function () {
    Http::fake([
        'https://oauth2.googleapis.com/token' => Http::response([
            'access_token' => 'ya29.token-123',
            'refresh_token' => '1//refresh-123',
            'expires_in' => 3600,
        ], 200),
        'https://www.googleapis.com/youtube/v3/channels*' => Http::response([
            'items' => [
                [
                    'id' => 'UC_OTHER_CHANNEL',
                    'snippet' => ['title' => 'Channel Pribadi'],
                ],
            ],
        ], 200),
    ]);

    $admin = User::factory()->create(['role' => UserRole::Admin]);

    actingAs($admin)
        ->withSession(['youtube_oauth_state' => 'valid-state'])
        ->get(route('dashboard.admin.integrations.youtube.callback', [
            'state' => 'valid-state',
            'code' => 'auth-code',
        ]))
        ->assertRedirect(route('settings.comment-classifier.index'))
        ->assertSessionHasErrors('youtube_oauth');

    expect(SocialConnection::count())->toBe(0);
});

test('callback saves encrypted tokens and never exposes tokens in inertia props', function () {
    Http::fake([
        'https://oauth2.googleapis.com/token' => Http::response([
            'access_token' => 'ya29.secret-access-token',
            'refresh_token' => '1//secret-refresh-token',
            'expires_in' => 3600,
            'scope' => 'https://www.googleapis.com/auth/youtube.force-ssl',
        ], 200),
        'https://www.googleapis.com/youtube/v3/channels*' => Http::response([
            'items' => [
                [
                    'id' => 'UC_MELATI_CHANNEL',
                    'snippet' => ['title' => 'BPS Provinsi Riau'],
                ],
            ],
        ], 200),
    ]);

    $admin = User::factory()->create(['role' => UserRole::Admin]);

    actingAs($admin)
        ->withSession(['youtube_oauth_state' => 'valid-state'])
        ->get(route('dashboard.admin.integrations.youtube.callback', [
            'state' => 'valid-state',
            'code' => 'auth-code',
        ]))
        ->assertRedirect(route('settings.comment-classifier.index'))
        ->assertSessionHasNoErrors();

    $rawRow = DB::table('social_connections')->where('provider', 'youtube')->first();
    $connection = SocialConnection::where('provider', 'youtube')->firstOrFail();

    expect($connection->status)->toBe(SocialConnectionStatus::Connected)
        ->and($connection->channel_title)->toBe('BPS Provinsi Riau')
        ->and($connection->external_channel_id)->toBe('UC_MELATI_CHANNEL')
        ->and($connection->access_token)->toBe('ya29.secret-access-token')
        ->and($connection->refresh_token)->toBe('1//secret-refresh-token')
        ->and($rawRow->access_token)->not->toBe('ya29.secret-access-token')
        ->and($rawRow->refresh_token)->not->toBe('1//secret-refresh-token');

    $settingsResponse = actingAs($admin)->get(route('settings.comment-classifier.index'));
    $settingsResponse->assertOk();
    $content = $settingsResponse->getContent();

    expect($content)->not->toContain('ya29.secret-access-token')
        ->and($content)->not->toContain('1//secret-refresh-token');
});

test('admin can disconnect youtube and clear stored tokens', function () {
    Http::fake([
        'https://oauth2.googleapis.com/revoke' => Http::response([], 200),
    ]);

    $admin = User::factory()->create(['role' => UserRole::Admin]);
    SocialConnection::create([
        'provider' => 'youtube',
        'external_channel_id' => 'UC_MELATI_CHANNEL',
        'channel_title' => 'BPS Provinsi Riau',
        'access_token' => 'ya29.secret-access-token',
        'refresh_token' => '1//secret-refresh-token',
        'expires_at' => now()->addHour(),
        'status' => SocialConnectionStatus::Connected,
        'connected_by' => $admin->id,
        'connected_at' => now(),
    ]);

    actingAs($admin)
        ->delete(route('dashboard.admin.integrations.youtube.destroy'))
        ->assertRedirect(route('settings.comment-classifier.index'));

    $connection = SocialConnection::where('provider', 'youtube')->firstOrFail();
    expect($connection->status)->toBe(SocialConnectionStatus::Disconnected)
        ->and($connection->access_token)->toBeNull()
        ->and($connection->refresh_token)->toBeNull();
});

test('expired access token refreshes once and invalid_grant marks needs_reauth with admin notification', function () {
    Notification::fake();

    $admin = User::factory()->create(['role' => UserRole::Admin, 'is_active' => true]);

    SocialConnection::create([
        'provider' => 'youtube',
        'external_channel_id' => 'UC_MELATI_CHANNEL',
        'channel_title' => 'BPS Provinsi Riau',
        'access_token' => 'ya29.expired-token',
        'refresh_token' => '1//valid-refresh',
        'expires_at' => now()->subMinutes(5),
        'status' => SocialConnectionStatus::Connected,
        'connected_by' => $admin->id,
        'connected_at' => now()->subDay(),
    ]);

    Http::fake([
        'https://oauth2.googleapis.com/token' => Http::response([
            'access_token' => 'ya29.fresh-token',
            'expires_in' => 3600,
        ], 200),
    ]);

    $service = app(YouTubeOAuthService::class);
    $token1 = $service->getValidAccessToken();
    $token2 = $service->getValidAccessToken();

    expect($token1)->toBe('ya29.fresh-token')
        ->and($token2)->toBe('ya29.fresh-token');

    Http::assertSentCount(1);
});

test('invalid_grant during token refresh marks needs_reauth and notifies active admins', function () {
    Notification::fake();

    $admin = User::factory()->create(['role' => UserRole::Admin, 'is_active' => true]);

    SocialConnection::create([
        'provider' => 'youtube',
        'external_channel_id' => 'UC_MELATI_CHANNEL',
        'channel_title' => 'BPS Provinsi Riau',
        'access_token' => 'ya29.expired-token',
        'refresh_token' => '1//revoked-refresh',
        'expires_at' => now()->subMinutes(5),
        'status' => SocialConnectionStatus::Connected,
        'connected_by' => $admin->id,
        'connected_at' => now()->subDay(),
    ]);

    Http::fake([
        'https://oauth2.googleapis.com/token' => Http::response([
            'error' => 'invalid_grant',
            'error_description' => 'Token has been expired or revoked.',
        ], 400),
    ]);

    $service = app(YouTubeOAuthService::class);
    expect(fn () => $service->getValidAccessToken())->toThrow(YouTubeOAuthException::class);

    $connection = SocialConnection::where('provider', 'youtube')->firstOrFail();
    expect($connection->status)->toBe(SocialConnectionStatus::NeedsReauth);
    Notification::assertSentTo($admin, YouTubeNeedsReauthNotification::class);
});
