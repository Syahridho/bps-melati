<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Social\YouTubeOAuthException;
use App\Services\Social\YouTubeOAuthService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class YouTubeOAuthController extends Controller
{
    private const SESSION_STATE_KEY = 'youtube_oauth_state';

    public function __construct(private YouTubeOAuthService $oauth) {}

    public function redirect(Request $request): Response
    {
        $user = $request->user();
        abort_unless($user instanceof User && $user->isAdmin(), 403);

        try {
            $state = Str::random(40);
            $request->session()->put(self::SESSION_STATE_KEY, $state);
            $url = $this->oauth->buildAuthorizationUrl($state);
        } catch (YouTubeOAuthException $e) {
            $request->session()->forget(self::SESSION_STATE_KEY);

            return redirect()
                ->route('settings.comment-classifier.index')
                ->withErrors(['youtube_oauth' => $e->getMessage()]);
        }

        return redirect()->away($url);
    }

    public function callback(Request $request): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User && $user->isAdmin(), 403);

        $expectedState = (string) $request->session()->pull(self::SESSION_STATE_KEY, '');
        $receivedState = (string) $request->query('state', '');

        if ($expectedState === '' || $receivedState === '' || ! hash_equals($expectedState, $receivedState)) {
            abort(403, 'Parameter state OAuth tidak valid atau sudah kedaluwarsa.');
        }

        $oauthError = trim((string) $request->query('error', ''));
        if ($oauthError !== '') {
            $message = $oauthError === 'access_denied'
                ? 'Otorisasi YouTube dibatalkan oleh pengguna.'
                : 'Otorisasi YouTube gagal ('.$oauthError.').';

            return redirect()
                ->route('settings.comment-classifier.index')
                ->withErrors(['youtube_oauth' => $message]);
        }

        $code = trim((string) $request->query('code', ''));
        if ($code === '') {
            return redirect()
                ->route('settings.comment-classifier.index')
                ->withErrors(['youtube_oauth' => 'Kode otorisasi Google tidak ditemukan.']);
        }

        try {
            $connection = $this->oauth->exchangeAndConnect($code, $user);
        } catch (YouTubeOAuthException $e) {
            return redirect()
                ->route('settings.comment-classifier.index')
                ->withErrors(['youtube_oauth' => $e->getMessage()]);
        }

        return redirect()
            ->route('settings.comment-classifier.index')
            ->with('flash', [
                'success' => 'YouTube berhasil dihubungkan ke channel '.($connection->channel_title ?? $connection->external_channel_id).'.',
            ]);
    }

    public function destroy(Request $request): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User && $user->isAdmin(), 403);

        $this->oauth->disconnect($user);

        return redirect()
            ->route('settings.comment-classifier.index')
            ->with('flash', [
                'success' => 'Koneksi YouTube telah diputuskan.',
            ]);
    }
}
