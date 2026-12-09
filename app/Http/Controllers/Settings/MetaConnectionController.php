<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Services\Social\MetaTokenService;
use Illuminate\Http\RedirectResponse;

class MetaConnectionController extends Controller
{
    public function test(MetaTokenService $service): RedirectResponse
    {
        $result = $service->check(notify: false);

        if (in_array($result['token_status'] ?? null, ['invalid', 'missing'], true)) {
            return back()->with('flash', [
                'error' => 'Uji koneksi Meta gagal: '.($result['last_error'] ?? 'token tidak valid.'),
            ]);
        }

        return back()->with('flash', [
            'success' => 'Koneksi Meta valid'.(($result['never_expires'] ?? false) ? ' dan tidak kedaluwarsa.' : '.'),
        ]);
    }
}
