<?php

namespace App\Http\Controllers\Webhooks;

use App\Http\Controllers\Controller;
use App\Jobs\ProcessFacebookWebhookJob;
use App\Jobs\ProcessInstagramWebhookJob;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

class InstagramWebhookController extends Controller
{
    public function verify(Request $request): Response
    {
        // PHP mengubah titik pada query string menjadi underscore (hub.mode -> hub_mode).
        $mode = (string) ($request->query('hub_mode') ?? $request->query('hub.mode') ?? '');
        $token = (string) ($request->query('hub_verify_token') ?? $request->query('hub.verify_token') ?? '');
        $challenge = (string) ($request->query('hub_challenge') ?? $request->query('hub.challenge') ?? '');

        $expectedToken = trim((string) config('services.meta.webhook_verify_token', ''));

        if ($mode !== 'subscribe' || $expectedToken === '' || ! hash_equals($expectedToken, $token)) {
            Log::warning('[IG-DM-WEBHOOK] Verifikasi webhook ditolak.', [
                'mode' => $mode,
                'has_expected_token' => $expectedToken !== '',
            ]);

            return response('Forbidden', 403, ['Content-Type' => 'text/plain']);
        }

        Log::info('[IG-DM-WEBHOOK] Verifikasi webhook berhasil.');

        return response($challenge, 200, ['Content-Type' => 'text/plain']);
    }

    public function handle(Request $request): Response
    {
        $rawBody = (string) $request->getContent();
        $signatureHeader = (string) $request->header('X-Hub-Signature-256', '');
        $appSecret = trim((string) config('services.meta.app_secret', ''));

        if ($appSecret === '' || ! str_starts_with($signatureHeader, 'sha256=')) {
            Log::warning('[IG-DM-WEBHOOK] Request ditolak: app_secret kosong atau header signature tidak ada.', [
                'has_app_secret' => $appSecret !== '',
                'has_signature' => $signatureHeader !== '',
            ]);

            return response('Forbidden', 403, ['Content-Type' => 'text/plain']);
        }

        $expectedSignature = 'sha256='.hash_hmac('sha256', $rawBody, $appSecret);
        if (! hash_equals($expectedSignature, $signatureHeader)) {
            Log::warning('[IG-DM-WEBHOOK] Signature X-Hub-Signature-256 tidak valid.');

            return response('Forbidden', 403, ['Content-Type' => 'text/plain']);
        }

        $payload = json_decode($rawBody, true);
        if (! is_array($payload)) {
            Log::warning('[IG-DM-WEBHOOK] Payload JSON tidak valid.');

            return response('Bad Request', 400, ['Content-Type' => 'text/plain']);
        }

        $object = (string) ($payload['object'] ?? '');
        $entries = is_array($payload['entry'] ?? null) ? $payload['entry'] : [];
        $eventCount = 0;
        foreach ($entries as $entry) {
            if (is_array($entry) && is_array($entry['messaging'] ?? null)) {
                $eventCount += count($entry['messaging']);
            }
        }

        Log::info('[IG-DM-WEBHOOK] Event diterima.', [
            'received_at' => now()->toIso8601String(),
            'object' => $object,
            'entry_count' => count($entries),
            'event_count' => $eventCount,
        ]);

        if ($object === 'instagram' && $eventCount > 0) {
            ProcessInstagramWebhookJob::dispatch($payload);
        } elseif ($object === 'page' && $eventCount > 0) {
            ProcessFacebookWebhookJob::dispatch($payload);
        }

        return response('EVENT_RECEIVED', 200, ['Content-Type' => 'text/plain']);
    }
}
