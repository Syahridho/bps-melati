<?php

namespace App\Console\Commands;

use App\Models\Ticket;
use App\Models\TicketResponse;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

class BackfillInstagramDmWindowsCommand extends Command
{
    protected $signature = 'instagram:backfill-dm-windows {--dry-run : Tampilkan ringkasan perubahan tanpa menyimpan ke database}';

    protected $description = 'Backfill sender_igsid, last_inbound_dm_at, dan dm_window_expires_at pada tiket Instagram lama secara idempoten.';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');

        // Kumpulkan peta username -> sender_igsid dari data yang sudah ada.
        $usernameToIgsid = [];
        Ticket::query()
            ->where('source_app', 'social_instagram')
            ->whereNotNull('sender_igsid')
            ->where('sender_igsid', '!=', '')
            ->get(['sender_igsid', 'ig_username', 'external_author_handle'])
            ->each(function (Ticket $t) use (&$usernameToIgsid): void {
                $igsid = trim((string) $t->sender_igsid);
                foreach ([$t->ig_username, $t->external_author_handle] as $handle) {
                    $norm = ltrim(mb_strtolower(trim((string) $handle)), '@');
                    if ($norm !== '' && ! ctype_digit($norm) && ! isset($usernameToIgsid[$norm])) {
                        $usernameToIgsid[$norm] = $igsid;
                    }
                }
            });

        TicketResponse::query()
            ->whereNotNull('sender_igsid')
            ->where('sender_igsid', '!=', '')
            ->where('is_echo', false)
            ->get(['sender_igsid', 'ig_username'])
            ->each(function (TicketResponse $r) use (&$usernameToIgsid): void {
                $igsid = trim((string) $r->sender_igsid);
                $norm = ltrim(mb_strtolower(trim((string) $r->ig_username)), '@');
                if ($norm !== '' && ! ctype_digit($norm) && ! isset($usernameToIgsid[$norm])) {
                    $usernameToIgsid[$norm] = $igsid;
                }
            });

        $scanned = 0;
        $updated = 0;
        $samples = [];

        Ticket::query()
            ->where('source_app', 'social_instagram')
            ->orderBy('id')
            ->chunkById(200, function ($tickets) use ($dryRun, $usernameToIgsid, &$scanned, &$updated, &$samples): void {
                foreach ($tickets as $ticket) {
                    $scanned++;

                    $latestInboundDm = TicketResponse::query()
                        ->where('ticket_id', $ticket->id)
                        ->whereNull('user_id')
                        ->where('is_system', false)
                        ->where('is_echo', false)
                        ->where('channel_type', 'dm')
                        ->orderByDesc('sent_at')
                        ->orderByDesc('id')
                        ->first(['sender_igsid', 'sent_at', 'created_at']);

                    $resolvedIgsid = trim((string) ($ticket->sender_igsid ?? ''));
                    if ($resolvedIgsid === '' && $latestInboundDm !== null && filled($latestInboundDm->sender_igsid)) {
                        $resolvedIgsid = trim((string) $latestInboundDm->sender_igsid);
                    }
                    if ($resolvedIgsid === '') {
                        $handle = ltrim(mb_strtolower(trim((string) ($ticket->ig_username ?? $ticket->external_author_handle ?? ''))), '@');
                        if ($handle !== '' && isset($usernameToIgsid[$handle])) {
                            $resolvedIgsid = $usernameToIgsid[$handle];
                        }
                    }

                    $resolvedLastDmAt = null;
                    if ($latestInboundDm !== null) {
                        $raw = $latestInboundDm->sent_at ?? $latestInboundDm->created_at;
                        $resolvedLastDmAt = $raw instanceof Carbon ? $raw : ($raw !== null ? Carbon::parse($raw) : null);
                    } elseif ($ticket->channel_type === 'dm') {
                        $resolvedLastDmAt = $ticket->external_occurred_at ?? $ticket->created_at;
                    }

                    $resolvedExpiresAt = $resolvedLastDmAt !== null
                        ? Ticket::computeDmWindowExpiresAt($resolvedLastDmAt)
                        : null;

                    $changes = [];
                    if ($resolvedIgsid !== '' && (string) ($ticket->sender_igsid ?? '') !== $resolvedIgsid) {
                        $changes['sender_igsid'] = $resolvedIgsid;
                    }
                    if ($resolvedLastDmAt !== null) {
                        $currentLast = $ticket->last_inbound_dm_at?->toIso8601String();
                        if ($currentLast !== $resolvedLastDmAt->toIso8601String()) {
                            $changes['last_inbound_dm_at'] = $resolvedLastDmAt;
                        }
                    }
                    if ($resolvedExpiresAt !== null) {
                        $currentExp = $ticket->dm_window_expires_at?->toIso8601String();
                        if ($currentExp !== $resolvedExpiresAt->toIso8601String()) {
                            $changes['dm_window_expires_at'] = $resolvedExpiresAt;
                        }
                    }

                    if ($changes === []) {
                        continue;
                    }

                    $updated++;
                    if (count($samples) < 10) {
                        $samples[] = [
                            $ticket->ticket_number,
                            $changes['sender_igsid'] ?? ($ticket->sender_igsid ?? '-'),
                            isset($changes['last_inbound_dm_at']) ? $changes['last_inbound_dm_at']->toIso8601String() : ($ticket->last_inbound_dm_at?->toIso8601String() ?? '-'),
                            isset($changes['dm_window_expires_at']) ? $changes['dm_window_expires_at']->toIso8601String() : ($ticket->dm_window_expires_at?->toIso8601String() ?? '-'),
                        ];
                    }

                    if (! $dryRun) {
                        $ticket->forceFill($changes)->saveQuietly();
                    }
                }
            });

        $modeLabel = $dryRun ? '[DRY-RUN] ' : '';
        $this->info("{$modeLabel}Dipindai: {$scanned} tiket Instagram. Diperbarui: {$updated} tiket.");

        if ($samples !== []) {
            $this->table(
                ['Nomor Tiket', 'sender_igsid', 'last_inbound_dm_at', 'dm_window_expires_at'],
                $samples,
            );
        }

        return self::SUCCESS;
    }
}
