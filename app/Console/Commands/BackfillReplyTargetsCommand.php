<?php

namespace App\Console\Commands;

use App\Models\TicketResponse;
use Illuminate\Console\Command;

class BackfillReplyTargetsCommand extends Command
{
    protected $signature = 'social:backfill-reply-targets {--execute : Simpan target_username ke database (default dry-run)}';

    protected $description = 'Backfill target_username pada balasan admin yang belum memilikinya secara idempoten.';

    public function handle(): int
    {
        $execute = (bool) $this->option('execute');
        $mode = $execute ? 'EXECUTE' : 'DRY-RUN';
        $this->info("[{$mode}] Memindai balasan admin tanpa target_username...");

        $candidates = TicketResponse::query()
            ->with(['ticket', 'replyTo', 'replyToTicket', 'socialDelivery'])
            ->whereNotNull('user_id')
            ->where('is_internal', false)
            ->where('is_system', false)
            ->whereNull('target_username')
            ->whereHas('ticket', fn ($q) => $q->where('source_app', 'social_instagram'))
            ->orderBy('id')
            ->get();

        $updated = 0;

        foreach ($candidates as $resp) {
            $raw = $resp->socialDelivery?->tag_username
                ?? ($resp->replyTo?->user_id === null ? $resp->replyTo?->ig_username : null)
                ?? $resp->replyToTicket?->instagramUsername();

            if ($raw === null && preg_match('/^@([A-Za-z0-9_.]+)/', trim((string) $resp->message), $m) === 1) {
                $raw = $m[1];
            }

            $clean = $raw !== null ? ltrim(trim((string) $raw), '@') : '';
            if ($clean === '') {
                continue;
            }

            $this->line(sprintf('  [Response #%d (Ticket #%d)] target_username: null -> %s', $resp->id, $resp->ticket_id, $clean));

            if ($execute) {
                $resp->forceFill(['target_username' => $clean])->saveQuietly();
            }

            $updated++;
        }

        $this->info($execute
            ? "Selesai: {$updated} balasan diperbarui."
            : "Mode dry-run: {$updated} kandidat ditemukan. Jalankan dengan --execute untuk menyimpan.");

        return self::SUCCESS;
    }
}
