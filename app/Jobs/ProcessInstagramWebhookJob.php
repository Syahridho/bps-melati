<?php

namespace App\Jobs;

use App\Services\Social\InstagramDmService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

class ProcessInstagramWebhookJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 60;

    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(public array $payload) {}

    public function handle(InstagramDmService $dmService): void
    {
        $entries = is_array($this->payload['entry'] ?? null) ? $this->payload['entry'] : [];

        $counts = [
            'events' => 0,
            'created' => 0,
            'appended' => 0,
            'reopened' => 0,
            'echo' => 0,
            'skipped' => 0,
            'duplicate' => 0,
        ];

        foreach ($entries as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $messagingList = is_array($entry['messaging'] ?? null) ? $entry['messaging'] : [];
            foreach ($messagingList as $messaging) {
                if (! is_array($messaging)) {
                    continue;
                }

                $counts['events']++;

                if (! is_array($messaging['message'] ?? null)) {
                    Log::debug('[IG-DM-WEBHOOK] Event non-pesan dilewati.', [
                        'keys' => array_keys($messaging),
                    ]);
                    $counts['skipped']++;

                    continue;
                }

                $result = $dmService->ingest($messaging);
                $status = $result['status'];
                if (array_key_exists($status, $counts)) {
                    $counts[$status]++;
                }
            }
        }

        Log::info('[IG-DM-WEBHOOK] Payload webhook diproses.', $counts);
    }
}
