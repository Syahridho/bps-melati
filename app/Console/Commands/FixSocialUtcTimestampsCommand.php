<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class FixSocialUtcTimestampsCommand extends Command
{
    protected $signature = 'social:fix-utc-timestamps {--execute : Terapkan koreksi +7 jam ke database (default dry-run)}';

    protected $description = 'Koreksi timestamp Instagram/Facebook lama yang tersimpan sebagai UTC mentah ke Asia/Jakarta (WIB), idempoten.';

    private const TICKET_AUDIT_EVENT = 'social.utc_to_wib_ticket_fixed';

    private const RESPONSE_AUDIT_EVENT = 'social.utc_to_wib_response_fixed';

    public function handle(): int
    {
        $execute = (bool) $this->option('execute');
        $modeLabel = $execute ? 'EXECUTE' : 'DRY-RUN';
        $this->info("[{$modeLabel}] Memindai data timestamp media sosial yang tersimpan sebagai UTC mentah...");

        $fixedTicketIds = AuditLog::query()
            ->where('event_type', self::TICKET_AUDIT_EVENT)
            ->pluck('ticket_id')
            ->filter()
            ->map(fn ($id): int => (int) $id)
            ->all();

        $fixedResponseIds = AuditLog::query()
            ->where('event_type', self::RESPONSE_AUDIT_EVENT)
            ->get(['meta'])
            ->pluck('meta.response_id')
            ->filter()
            ->map(fn ($id): int => (int) $id)
            ->all();

        $cutoff = Carbon::parse('2026-12-10 08:58:00', 'Asia/Jakarta');

        $ticketRows = DB::table('tickets')
            ->whereIn('source_app', ['social_instagram', 'social_facebook'])
            ->whereNotNull('external_occurred_at')
            ->where('created_at', '<=', $cutoff->format('Y-m-d H:i:s'))
            ->when($fixedTicketIds !== [], fn ($q) => $q->whereNotIn('id', $fixedTicketIds))
            ->orderBy('id')
            ->get(['id', 'ticket_number', 'source_app', 'is_backfill', 'external_occurred_at', 'created_at']);

        $responseRows = DB::table('ticket_responses')
            ->whereNotNull('ig_comment_id')
            ->whereNull('user_id')
            ->where('created_at', '<=', $cutoff->format('Y-m-d H:i:s'))
            ->when($fixedResponseIds !== [], fn ($q) => $q->whereNotIn('id', $fixedResponseIds))
            ->orderBy('id')
            ->get(['id', 'ticket_id', 'sent_at', 'created_at']);

        $this->line(sprintf('Kandidat tiket: %d baris | Kandidat tanggapan pelapor IG: %d baris', $ticketRows->count(), $responseRows->count()));

        foreach ($ticketRows as $row) {
            $before = (string) $row->external_occurred_at;
            $after = Carbon::createFromFormat('Y-m-d H:i:s', $before, 'UTC')->setTimezone('Asia/Jakarta')->format('Y-m-d H:i:s');
            $this->line(sprintf('  [Ticket #%d %s] external_occurred_at: %s -> %s', $row->id, $row->ticket_number, $before, $after));
        }

        foreach ($responseRows as $row) {
            $before = (string) ($row->sent_at ?? $row->created_at);
            $after = Carbon::createFromFormat('Y-m-d H:i:s', $before, 'UTC')->setTimezone('Asia/Jakarta')->format('Y-m-d H:i:s');
            $this->line(sprintf('  [Response #%d (Ticket #%d)] sent_at/created_at: %s -> %s', $row->id, $row->ticket_id, $before, $after));
        }

        if (! $execute) {
            $this->warn('Mode dry-run: tidak ada data yang diubah. Jalankan dengan --execute untuk menerapkan.');

            return self::SUCCESS;
        }

        DB::transaction(function () use ($ticketRows, $responseRows): void {
            foreach ($ticketRows as $row) {
                $beforeOccurred = (string) $row->external_occurred_at;
                $afterOccurred = Carbon::createFromFormat('Y-m-d H:i:s', $beforeOccurred, 'UTC')
                    ->setTimezone('Asia/Jakarta')
                    ->format('Y-m-d H:i:s');

                $updates = ['external_occurred_at' => $afterOccurred];
                if ((bool) $row->is_backfill && (string) $row->created_at === $beforeOccurred) {
                    $updates['created_at'] = $afterOccurred;
                    $updates['updated_at'] = $afterOccurred;
                }

                DB::table('tickets')->where('id', $row->id)->update($updates);

                AuditLog::create([
                    'event_type' => self::TICKET_AUDIT_EVENT,
                    'category' => 'system',
                    'ticket_id' => $row->id,
                    'meta' => [
                        'ticket_number' => $row->ticket_number,
                        'before' => $beforeOccurred,
                        'after' => $afterOccurred,
                    ],
                ]);
            }

            foreach ($responseRows as $row) {
                $beforeSent = $row->sent_at !== null ? (string) $row->sent_at : null;
                $beforeCreated = (string) $row->created_at;
                $afterSent = $beforeSent !== null
                    ? Carbon::createFromFormat('Y-m-d H:i:s', $beforeSent, 'UTC')->setTimezone('Asia/Jakarta')->format('Y-m-d H:i:s')
                    : null;
                $afterCreated = Carbon::createFromFormat('Y-m-d H:i:s', $beforeCreated, 'UTC')
                    ->setTimezone('Asia/Jakarta')
                    ->format('Y-m-d H:i:s');

                DB::table('ticket_responses')->where('id', $row->id)->update([
                    'sent_at' => $afterSent,
                    'created_at' => $afterCreated,
                    'updated_at' => $afterCreated,
                ]);

                AuditLog::create([
                    'event_type' => self::RESPONSE_AUDIT_EVENT,
                    'category' => 'system',
                    'ticket_id' => $row->ticket_id,
                    'meta' => [
                        'response_id' => $row->id,
                        'before' => $beforeSent ?? $beforeCreated,
                        'after' => $afterSent ?? $afterCreated,
                    ],
                ]);
            }
        });

        $this->info(sprintf('Selesai: %d tiket dan %d tanggapan pelapor IG berhasil dikoreksi ke WIB.', $ticketRows->count(), $responseRows->count()));

        return self::SUCCESS;
    }
}
