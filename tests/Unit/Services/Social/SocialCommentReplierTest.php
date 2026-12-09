<?php

use App\Services\Social\Reply\FacebookCommentReplier;
use App\Services\Social\Reply\InstagramCommentReplier;
use App\Services\Social\Reply\SocialCommentReplierResolver;
use App\Services\Social\Reply\YouTubeCommentReplier;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

uses(TestCase::class);

test('instagram comment replier posts reply and returns platform_reply_id without logging token', function () {
    config([
        'services.meta.page_token' => 'secret-meta-token-xyz',
        'services.meta.graph_version' => 'v19.0',
    ]);

    Log::spy();

    Http::fake([
        'https://graph.facebook.com/v19.0/ig-comment-123/replies' => Http::response([
            'id' => 'ig-reply-999',
        ], 200),
    ]);

    $result = app(InstagramCommentReplier::class)->reply('ig-comment-123', 'Terima kasih telah menghubungi BPS Riau.');

    expect($result->success)->toBeTrue()
        ->and($result->platformReplyId)->toBe('ig-reply-999')
        ->and($result->retryable)->toBeFalse();

    Http::assertSent(function ($request): bool {
        return $request->url() === 'https://graph.facebook.com/v19.0/ig-comment-123/replies'
            && $request->hasHeader('Authorization', 'Bearer secret-meta-token-xyz')
            && $request['message'] === 'Terima kasih telah menghubungi BPS Riau.';
    });

    Log::shouldNotHaveReceived('warning', function ($msg, $context = []): bool {
        return str_contains(json_encode([$msg, $context]) ?: '', 'secret-meta-token-xyz');
    });
});

test('instagram comment replier maps retryable errors (rate limit, 5xx, timeout)', function () {
    config([
        'services.meta.page_token' => 'secret-meta-token-xyz',
        'services.meta.graph_version' => 'v19.0',
    ]);

    Http::fake([
        'https://graph.facebook.com/v19.0/c-rate/replies' => Http::response([
            'error' => ['code' => 4, 'message' => 'Application request limit reached'],
        ], 429),
        'https://graph.facebook.com/v19.0/c-500/replies' => Http::response([
            'error' => ['code' => 2, 'message' => 'Temporary error'],
        ], 500),
        'https://graph.facebook.com/v19.0/c-timeout/replies' => fn () => throw new ConnectionException('cURL error 28: Operation timed out'),
    ]);

    $replier = app(InstagramCommentReplier::class);

    $rateLimit = $replier->reply('c-rate', 'Halo');
    expect($rateLimit->success)->toBeFalse()
        ->and($rateLimit->retryable)->toBeTrue()
        ->and($rateLimit->errorCode)->toBe('4');

    $serverErr = $replier->reply('c-500', 'Halo');
    expect($serverErr->success)->toBeFalse()
        ->and($serverErr->retryable)->toBeTrue();

    $timeout = $replier->reply('c-timeout', 'Halo');
    expect($timeout->success)->toBeFalse()
        ->and($timeout->retryable)->toBeTrue()
        ->and($timeout->errorCode)->toBe('connection_error');
});

test('instagram comment replier maps permanent errors (invalid token, permission, hidden/deleted/live)', function () {
    config([
        'services.meta.page_token' => 'secret-meta-token-xyz',
        'services.meta.graph_version' => 'v19.0',
    ]);

    Http::fake([
        'https://graph.facebook.com/v19.0/c-token/replies' => Http::response([
            'error' => ['code' => 190, 'message' => 'Invalid OAuth access token.'],
        ], 401),
        'https://graph.facebook.com/v19.0/c-perm/replies' => Http::response([
            'error' => ['code' => 200, 'message' => 'Permissions error'],
        ], 403),
        'https://graph.facebook.com/v19.0/c-missing/replies' => Http::response([
            'error' => ['code' => 100, 'error_subcode' => 33, 'message' => 'Object with ID does not exist'],
        ], 400),
    ]);

    $replier = app(InstagramCommentReplier::class);

    $invalidToken = $replier->reply('c-token', 'Halo');
    expect($invalidToken->success)->toBeFalse()
        ->and($invalidToken->retryable)->toBeFalse()
        ->and($invalidToken->errorCode)->toBe('190');

    $permErr = $replier->reply('c-perm', 'Halo');
    expect($permErr->success)->toBeFalse()
        ->and($permErr->retryable)->toBeFalse()
        ->and($permErr->errorCode)->toBe('200');

    $missingErr = $replier->reply('c-missing', 'Halo');
    expect($missingErr->success)->toBeFalse()
        ->and($missingErr->retryable)->toBeFalse()
        ->and($missingErr->errorCode)->toBe('100');
});

test('facebook comment replier posts reply to /comments with full comment id and returns platform_reply_id', function () {
    config([
        'services.meta.page_id' => '1508992122294273',
        'services.meta.page_token' => 'secret-meta-token-xyz',
        'services.meta.graph_version' => 'v19.0',
    ]);
    Cache::forget('meta:page_token:1508992122294273');

    Log::spy();

    $commentId = '122095171419568782_1611601573605865';

    Http::fake([
        'https://graph.facebook.com/v19.0/1508992122294273?*' => Http::response([
            'id' => '1508992122294273',
            'access_token' => 'secret-meta-page-token-abc',
        ], 200),
        'https://graph.facebook.com/v19.0/'.$commentId.'/comments' => Http::response([
            'id' => '122095171419568782_9988776655443322',
        ], 200),
    ]);

    $result = app(FacebookCommentReplier::class)->reply($commentId, 'Terima kasih telah menghubungi BPS Riau.');

    expect($result->success)->toBeTrue()
        ->and($result->platformReplyId)->toBe('122095171419568782_9988776655443322')
        ->and($result->retryable)->toBeFalse();

    Http::assertSent(function ($request) use ($commentId): bool {
        return $request->url() === 'https://graph.facebook.com/v19.0/'.$commentId.'/comments'
            && $request->hasHeader('Authorization', 'Bearer secret-meta-page-token-abc')
            && $request['message'] === 'Terima kasih telah menghubungi BPS Riau.';
    });

    Log::shouldNotHaveReceived('warning', function ($msg, $context = []): bool {
        $encoded = json_encode([$msg, $context]) ?: '';

        return str_contains($encoded, 'secret-meta-token-xyz') || str_contains($encoded, 'secret-meta-page-token-abc');
    });
});

test('facebook comment replier maps retryable errors (rate limit, temporary, 5xx, timeout)', function () {
    config([
        'services.meta.page_id' => '1508992122294273',
        'services.meta.page_token' => 'secret-meta-token-xyz',
        'services.meta.graph_version' => 'v19.0',
    ]);
    Cache::forget('meta:page_token:1508992122294273');

    Http::fake([
        'https://graph.facebook.com/v19.0/1508992122294273?*' => Http::response([
            'id' => '1508992122294273',
            'access_token' => 'secret-meta-page-token-abc',
        ], 200),
        'https://graph.facebook.com/v19.0/c-rate/comments' => Http::response([
            'error' => ['code' => 4, 'message' => 'Application request limit reached'],
        ], 429),
        'https://graph.facebook.com/v19.0/c-temp/comments' => Http::response([
            'error' => ['code' => 1, 'message' => 'Unknown error'],
        ], 400),
        'https://graph.facebook.com/v19.0/c-500/comments' => Http::response([
            'error' => ['code' => 2, 'message' => 'Temporary error'],
        ], 500),
        'https://graph.facebook.com/v19.0/c-timeout/comments' => fn () => throw new ConnectionException('cURL error 28: Operation timed out'),
    ]);

    $replier = app(FacebookCommentReplier::class);

    $rateLimit = $replier->reply('c-rate', 'Halo');
    expect($rateLimit->success)->toBeFalse()
        ->and($rateLimit->retryable)->toBeTrue()
        ->and($rateLimit->errorCode)->toBe('4');

    $temporary = $replier->reply('c-temp', 'Halo');
    expect($temporary->success)->toBeFalse()
        ->and($temporary->retryable)->toBeTrue()
        ->and($temporary->errorCode)->toBe('1');

    $serverErr = $replier->reply('c-500', 'Halo');
    expect($serverErr->success)->toBeFalse()
        ->and($serverErr->retryable)->toBeTrue();

    $timeout = $replier->reply('c-timeout', 'Halo');
    expect($timeout->success)->toBeFalse()
        ->and($timeout->retryable)->toBeTrue()
        ->and($timeout->errorCode)->toBe('connection_error');
});

test('facebook comment replier maps permanent errors (invalid token, permission, missing comment)', function () {
    config([
        'services.meta.page_id' => '1508992122294273',
        'services.meta.page_token' => 'secret-meta-token-xyz',
        'services.meta.graph_version' => 'v19.0',
    ]);
    Cache::forget('meta:page_token:1508992122294273');

    Http::fake([
        'https://graph.facebook.com/v19.0/1508992122294273?*' => Http::response([
            'id' => '1508992122294273',
            'access_token' => 'secret-meta-page-token-abc',
        ], 200),
        'https://graph.facebook.com/v19.0/c-token/comments' => Http::response([
            'error' => ['code' => 190, 'message' => 'Invalid OAuth access token.'],
        ], 401),
        'https://graph.facebook.com/v19.0/c-perm/comments' => Http::response([
            'error' => ['code' => 10, 'message' => 'Permissions error'],
        ], 403),
        'https://graph.facebook.com/v19.0/c-perm-200/comments' => Http::response([
            'error' => ['code' => 200, 'message' => 'Permissions error'],
        ], 403),
        'https://graph.facebook.com/v19.0/c-missing/comments' => Http::response([
            'error' => ['code' => 100, 'error_subcode' => 33, 'message' => 'Object with ID does not exist'],
        ], 400),
        'https://graph.facebook.com/v19.0/c-803/comments' => Http::response([
            'error' => ['code' => 803, 'message' => 'Some of the aliases you requested do not exist'],
        ], 400),
    ]);

    $replier = app(FacebookCommentReplier::class);

    $invalidToken = $replier->reply('c-token', 'Halo');
    expect($invalidToken->success)->toBeFalse()
        ->and($invalidToken->retryable)->toBeFalse()
        ->and($invalidToken->errorCode)->toBe('190')
        ->and($invalidToken->errorMessage)->toContain('tidak valid');

    $permErr = $replier->reply('c-perm', 'Halo');
    expect($permErr->success)->toBeFalse()
        ->and($permErr->retryable)->toBeFalse()
        ->and($permErr->errorCode)->toBe('10')
        ->and($permErr->errorMessage)->toContain('pages_manage_engagement');

    $permErr200 = $replier->reply('c-perm-200', 'Halo');
    expect($permErr200->success)->toBeFalse()
        ->and($permErr200->retryable)->toBeFalse()
        ->and($permErr200->errorCode)->toBe('200');

    $missingErr = $replier->reply('c-missing', 'Halo');
    expect($missingErr->success)->toBeFalse()
        ->and($missingErr->retryable)->toBeFalse()
        ->and($missingErr->errorCode)->toBe('100')
        ->and($missingErr->errorMessage)->toContain('tidak dapat dibalas');

    $aliasErr = $replier->reply('c-803', 'Halo');
    expect($aliasErr->success)->toBeFalse()
        ->and($aliasErr->retryable)->toBeFalse()
        ->and($aliasErr->errorCode)->toBe('803');
});

test('facebook comment replier rejects missing token without calling the API', function () {
    config([
        'services.meta.page_token' => '',
        'services.meta.graph_version' => 'v19.0',
    ]);

    Http::fake();

    $result = app(FacebookCommentReplier::class)->reply('fb-comment-1', 'Halo');

    expect($result->success)->toBeFalse()
        ->and($result->retryable)->toBeFalse()
        ->and($result->errorCode)->toBe('missing_token');

    Http::assertNothingSent();
});

test('resolver maps platforms and youtube remains not implemented', function () {
    $resolver = app(SocialCommentReplierResolver::class);

    $ig = $resolver->resolve('instagram');
    $fb = $resolver->resolve('facebook');
    $yt = $resolver->resolve('youtube');

    expect($ig)->toBeInstanceOf(InstagramCommentReplier::class)
        ->and($fb)->toBeInstanceOf(FacebookCommentReplier::class)
        ->and($yt)->toBeInstanceOf(YouTubeCommentReplier::class);

    $ytRes = $yt->reply('yt-1', 'Halo');

    expect($ytRes->success)->toBeFalse()
        ->and($ytRes->retryable)->toBeFalse()
        ->and($ytRes->errorMessage)->toContain('YouTube belum tersedia');
});
