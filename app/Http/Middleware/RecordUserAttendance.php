<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\AttendanceService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Mencatat kehadiran otomatis dari kunjungan halaman pertama user terautentikasi
 * (termasuk sesi "remember me" tanpa login ulang).
 *
 * Hanya kunjungan halaman penuh (GET) oleh user yang dihitung:
 * polling, request otomatis, auth broadcasting Reverb, prefetch, dan partial reload
 * Inertia karena event realtime sengaja diabaikan.
 */
class RecordUserAttendance
{
    /**
     * Prefix path endpoint otomatis/non-halaman yang tidak dihitung sebagai kunjungan user.
     *
     * @var list<string>
     */
    private const IGNORED_PREFIXES = [
        'broadcasting/',
        'api/',
        'session/',
        'notifications/',
        'livewire/',
        '_boost/',
        'horizon',
        'sanctum/',
        'up',
    ];

    public function __construct(private readonly AttendanceService $attendance) {}

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if ($this->shouldRecord($request)) {
            $user = $request->user();
            if ($user instanceof User && $user->is_active && ($user->isOperator() || $user->isOperatorTim())) {
                try {
                    $this->attendance->recordPageActivity($user);
                } catch (\Throwable $e) {
                    report($e);
                }
            }
        }

        return $response;
    }

    private function shouldRecord(Request $request): bool
    {
        if (! $request->isMethod('GET')) {
            return false;
        }

        if ($request->user() === null) {
            return false;
        }

        // Abaikan partial reload Inertia (dipicu event realtime Reverb / polling).
        if ($request->headers->has('X-Inertia-Partial-Data') || $request->headers->has('X-Inertia-Partial-Component')) {
            return false;
        }

        // Abaikan prefetch browser / Inertia.
        $purpose = strtolower((string) ($request->headers->get('Purpose') ?? $request->headers->get('Sec-Purpose') ?? $request->headers->get('X-Purpose') ?? ''));
        if ($purpose !== '' && str_contains($purpose, 'prefetch')) {
            return false;
        }

        // Abaikan request JSON / AJAX murni (polling, fetch API), kecuali navigasi halaman Inertia penuh.
        $isFullInertiaVisit = $request->headers->has('X-Inertia') && ! $request->headers->has('X-Inertia-Partial-Data');
        if (! $isFullInertiaVisit && ($request->expectsJson() || $request->ajax())) {
            return false;
        }

        $path = ltrim($request->path(), '/');
        foreach (self::IGNORED_PREFIXES as $prefix) {
            if ($path === rtrim($prefix, '/') || str_starts_with($path, $prefix)) {
                return false;
            }
        }

        return true;
    }
}
