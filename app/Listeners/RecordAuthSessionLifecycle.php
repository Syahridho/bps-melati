<?php

namespace App\Listeners;

use App\Models\User;
use App\Support\AuthLogger;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;

/**
 * Listener siklus sesi autentikasi (Login, Logout, Failed) untuk semua role
 * ke tabel `auth_logs` tanpa pencatatan ganda.
 *
 * `operator_login_logs` tetap ditangani terpisah oleh `RecordOperatorLogin`.
 */
class RecordAuthSessionLifecycle
{
    public function handleLogin(Login $event): void
    {
        if (AuthLogger::isSuppressingLoginListener()) {
            return;
        }

        $user = $event->user;

        if (! $user instanceof User) {
            return;
        }

        $request = request();
        $sessionId = $user->current_session_id ?: ($request->hasSession() ? $request->session()->getId() : null);

        AuthLogger::record(
            event: AuthLogger::LOGIN_SUCCESS,
            request: $request,
            user: $user,
            attemptedEmail: $user->email,
            context: $request->is('api/*') ? 'api' : 'web',
            extra: ['guard' => $event->guard, 'remember' => $event->remember],
            sessionId: $sessionId,
        );
    }

    public function handleLogout(Logout $event): void
    {
        $user = $event->user;

        if (! $user instanceof User) {
            return;
        }

        $request = request();
        $sessionId = $user->current_session_id ?: ($request->hasSession() ? $request->session()->getId() : null);

        AuthLogger::markSessionEnded($user, $sessionId, 'logout');
    }

    public function handleFailed(Failed $event): void
    {
        $request = request();

        if (AuthLogger::wasFailedRecordedFor($request)) {
            return;
        }

        $user = $event->user instanceof User ? $event->user : null;
        $attemptedEmail = isset($event->credentials['email']) && is_string($event->credentials['email'])
            ? $event->credentials['email']
            : null;

        // Password tidak pernah diteruskan atau dicatat.
        AuthLogger::record(
            event: AuthLogger::LOGIN_FAILED,
            request: $request,
            user: $user,
            attemptedEmail: $attemptedEmail,
            context: $request->is('api/*') ? 'api' : 'web',
            extra: ['reason' => 'invalid_credentials', 'guard' => $event->guard],
        );
    }
}
