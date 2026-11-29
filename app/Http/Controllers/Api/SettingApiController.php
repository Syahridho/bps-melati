<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\AppSettings;
use Illuminate\Http\JsonResponse;

class SettingApiController extends Controller
{
    /**
     * GET /api/settings/rating
     *
     * Status fitur "Penilaian Pelapor" untuk klien mobile. Nilai dibaca lewat
     * AppSettings (sumber yang sama dengan halaman web) sehingga perubahan
     * ON/OFF admin langsung terlihat.
     */
    public function rating(): JsonResponse
    {
        return response()
            ->json([
                'success' => true,
                'data' => [
                    'rating_enabled' => AppSettings::ratingEnabled(),
                ],
            ])
            ->header('Cache-Control', 'no-store, max-age=0');
    }
}
