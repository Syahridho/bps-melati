<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\UpdateDashboardLiveRequest;
use App\Http\Requests\Settings\UpdateRatingSettingRequest;
use App\Models\Setting;
use App\Services\RatingSettingService;
use App\Support\AppSettings;
use App\Support\DashboardStats;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Cache;
use Inertia\Inertia;
use Inertia\Response;

class NotificationController extends Controller
{
    /**
     * Tampilkan halaman pengaturan notifikasi (push browser + realtime dashboard).
     * Tersedia untuk semua role yang boleh masuk dashboard (admin, operator, operator_tim).
     */
    public function index(): Response
    {
        $user = auth()->user();
        $isAdmin = $user?->isAdmin() ?? false;

        $props = [
            'dashboardLiveEnabled' => (bool) Setting::get('dashboard_live_enabled', true),
            'canManageGlobal' => $isAdmin,
        ];

        // Rating setting hanya dikirim ke admin (tidak bocor ke operator).
        if ($isAdmin) {
            $props['ratingEnabled'] = AppSettings::ratingEnabled();
            $props['rating_enabled'] = AppSettings::ratingEnabled();
        }

        return Inertia::render('settings/notification/index', $props);
    }

    /**
     * Perbarui pengaturan pembaruan realtime dashboard (hanya admin).
     */
    public function updateDashboardLive(UpdateDashboardLiveRequest $request): RedirectResponse
    {
        $enabled = (bool) $request->validated('dashboard_live_enabled');

        Setting::set('dashboard_live_enabled', $enabled ? '1' : '0');

        // Bump versi cache dashboard agar payload langsung sinkron di semua role.
        Cache::add(DashboardStats::VERSION_KEY, 0);
        Cache::increment(DashboardStats::VERSION_KEY);

        return back()->with('flash', [
            'success' => 'Pengaturan pembaruan realtime dashboard diperbarui.',
        ]);
    }

    /**
     * Perbarui pengaturan penilaian pelapor (hanya admin).
     */
    public function updateRating(UpdateRatingSettingRequest $request): RedirectResponse
    {
        $validated = $request->validated();

        RatingSettingService::setRatingEnabled((bool) $validated['rating_enabled'], $request->user());

        return back()->with('flash', [
            'success' => 'Pengaturan penilaian pelapor berhasil diperbarui!',
        ]);
    }
}
