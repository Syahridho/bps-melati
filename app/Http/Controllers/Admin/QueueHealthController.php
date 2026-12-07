<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Social\QueueHealthService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class QueueHealthController extends Controller
{
    public function __invoke(Request $request, QueueHealthService $health): JsonResponse
    {
        abort_unless($request->user()?->isAdmin(), 403);

        return response()->json([
            'success' => true,
            'data' => $health->snapshot(),
        ]);
    }
}
