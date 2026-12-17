<?php

namespace App\Console\Commands;

use App\Actions\AutoCloseTickets;
use App\Models\Setting;
use App\Models\Ticket;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class BackfillSlaExpiryCommand extends Command
{
    protected $signature = 'tickets:backfill-sla-expiry
        {--dry-run : Simulasi backfill tanpa mengubah data database}';

    protected $description = 'Backfill idempotent sla_waiting_for & sla_deadline_at untuk tiket terbuka (tanpa menghukum operator secara surut).';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $now = now()->timezone('Asia/Jakarta');

        $rawStart = trim((string) Setting::get('sla_breach_tracking_started_at', ''));
        $featureStart = $rawStart !== ''
            ? Carbon::parse($rawStart, 'Asia/Jakarta')
            : $now;

        $waitingReporterCount = 0;
        $willAutoCloseCount = 0;
        $waitingOperatorCount = 0;

        Ticket::query()
            ->whereIn('status', AutoCloseTickets::CANDIDATE_STATUSES)
            ->whereNotNull('last_staff_response_at')
            ->whereNull('sla_deadline_at')
            ->select(['id', 'ticket_number', 'classification', 'is_pengawasan', 'last_staff_response_at'])
            ->chunkById(200, function ($tickets) use (
                $dryRun,
                $now,
                $featureStart,
                &$waitingReporterCount,
                &$willAutoCloseCount,
                &$waitingOperatorCount,
            ): void {
                foreach ($tickets as $ticket) {
                    $hasLaterReporterReply = DB::table('ticket_responses')
                        ->where('ticket_id', $ticket->id)
                        ->where('is_system', false)
                        ->whereNull('user_id')
                        ->whereRaw('COALESCE(sent_at, created_at) >= ?', [$ticket->last_staff_response_at])
                        ->exists();

                    if ($hasLaterReporterReply) {
                        // Tiket sedang menunggu operator -> beri batas baru mulai dari saat fitur aktif
                        // agar operator tidak dihukum secara surut.
                        $deadline = AutoCloseTickets::computeDeadlineFor($ticket, $featureStart);
                        if ($deadline === null) {
                            continue;
                        }

                        $waitingOperatorCount++;
                        if (! $dryRun) {
                            DB::table('tickets')
                                ->where('id', $ticket->id)
                                ->whereNull('sla_deadline_at')
                                ->update([
                                    'sla_waiting_for' => AutoCloseTickets::WAITING_FOR_OPERATOR,
                                    'sla_deadline_at' => $deadline,
                                ]);
                        }

                        continue;
                    }

                    // Tiket sedang menunggu pelapor -> hitung dari last_staff_response_at.
                    $deadline = AutoCloseTickets::computeDeadlineFor($ticket, $ticket->last_staff_response_at);
                    if ($deadline === null) {
                        continue;
                    }

                    $waitingReporterCount++;
                    if ($deadline->copy()->timezone('Asia/Jakarta')->lessThanOrEqualTo($now)) {
                        $willAutoCloseCount++;
                    }

                    if (! $dryRun) {
                        DB::table('tickets')
                            ->where('id', $ticket->id)
                            ->whereNull('sla_deadline_at')
                            ->update([
                                'sla_waiting_for' => AutoCloseTickets::WAITING_FOR_REPORTER,
                                'sla_deadline_at' => $deadline,
                            ]);
                    }
                }
            });

        if ($dryRun) {
            $this->comment('=== DRY RUN BACKFILL SLA (tidak ada data yang diubah) ===');
        } else {
            $this->info('=== BACKFILL SLA SELESAI ===');
        }

        $this->line("  Tiket menunggu pelapor diisi sla_deadline_at         : {$waitingReporterCount}");
        $this->line("  Tiket menunggu pelapor akan langsung auto-close      : {$willAutoCloseCount}");
        $this->line("  Tiket menunggu operator diberi batas baru (non-surut): {$waitingOperatorCount}");

        return self::SUCCESS;
    }
}
