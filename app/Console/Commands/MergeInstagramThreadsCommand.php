<?php

namespace App\Console\Commands;

use App\Enums\EmailStatus;
use App\Models\InstagramThread;
use App\Models\Ticket;
use App\Models\TicketAttachment;
use App\Models\TicketResponse;
use App\Services\AuditLogger;
use App\Services\Social\InstagramReplyQuoteResolver;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class MergeInstagramThreadsCommand extends Command
{
    protected $signature = 'tickets:merge-instagram-threads
        {--dry-run : Mode simulasi tanpa mengubah data (bawaan)}
        {--execute : Jalankan penggabungan nyata ke database}
        {--limit=0 : Batas jumlah thread yang diproses}
        {--thread= : Filter berdasarkan ID instagram_threads atau top_level_comment_id}';

    protected $description = 'Gabungkan tiket duplikat dalam satu thread komentar Instagram menjadi satu tiket akar (default dry-run).';

    public function handle(InstagramReplyQuoteResolver $quoteResolver): int
    {
        $execute = (bool) $this->option('execute');
        $limit = max(0, (int) $this->option('limit'));
        $threadFilter = trim((string) ($this->option('thread') ?? ''));

        $this->info($execute ? 'Mode EKSEKUSI: menggabungkan tiket duplikat thread Instagram...' : 'Mode DRY-RUN (simulasi, tidak ada data yang diubah)...');

        $query = InstagramThread::query()->orderBy('id');
        if ($threadFilter !== '') {
            $query->where(function ($q) use ($threadFilter): void {
                if (is_numeric($threadFilter)) {
                    $q->where('id', (int) $threadFilter)
                        ->orWhere('top_level_comment_id', $threadFilter);
                } else {
                    $q->where('top_level_comment_id', $threadFilter);
                }
            });
        }

        $rows = [];
        $processed = 0;

        $query->chunkById(50, function ($threads) use (&$rows, &$processed, $limit, $execute, $quoteResolver): bool {
            foreach ($threads as $thread) {
                if ($limit > 0 && $processed >= $limit) {
                    return false;
                }

                $tickets = Ticket::query()
                    ->with(['assignedTo:id,name', 'responses', 'attachments'])
                    ->where('source_app', 'social_instagram')
                    ->whereNull('merged_into_id')
                    ->where(function ($q) use ($thread): void {
                        $q->where('instagram_thread_id', $thread->id)
                            ->orWhere('ig_root_comment_id', $thread->top_level_comment_id)
                            ->orWhere('ig_comment_id', $thread->top_level_comment_id);
                    })
                    ->orderByRaw('COALESCE(external_occurred_at, created_at) asc')
                    ->orderBy('id')
                    ->get();

                if ($tickets->count() <= 1) {
                    continue;
                }

                $processed++;

                /** @var Ticket $root */
                $root = $tickets->firstWhere('ig_comment_id', $thread->top_level_comment_id) ?? $tickets->first();
                $duplicates = $tickets->filter(fn (Ticket $t): bool => $t->id !== $root->id)->values();

                $movedMessagesCount = 0;
                $movedFlags = [];
                $effectivePic = $root->assignedTo?->name ?? 'Tidak ada';
                $picTransfer = '-';

                foreach ($duplicates as $dup) {
                    // 1 komentar duplikat menjadi 1 pesan balasan_pelapor + tanggapan yang sudah ada padanya.
                    $movedMessagesCount += 1 + $dup->responses->count();
                    if (! $root->is_flagged && $dup->is_flagged) {
                        $movedFlags[] = $dup->ticket_number;
                    }
                    if ($root->assigned_to === null && $dup->assigned_to !== null && $picTransfer === '-') {
                        $picTransfer = ($dup->assignedTo?->name ?? 'User#'.$dup->assigned_to)." (dari {$dup->ticket_number})";
                    }
                }

                $picSummary = $root->assigned_to !== null
                    ? "{$effectivePic} (dipertahankan)"
                    : ($picTransfer !== '-' ? "Diambil: {$picTransfer}" : 'Kosong');

                $rows[] = [
                    'thread_id' => $thread->id,
                    'top_level' => $thread->top_level_comment_id,
                    'root_ticket' => $root->ticket_number,
                    'merged_tickets' => $duplicates->pluck('ticket_number')->implode(', '),
                    'messages_moved' => $movedMessagesCount,
                    'pic_rule' => $picSummary,
                    'flags_moved' => $movedFlags !== [] ? implode(', ', $movedFlags) : 'Tidak ada',
                ];

                if ($execute) {
                    $this->executeMerge($thread, $root, $duplicates, $quoteResolver);
                }
            }

            return true;
        });

        if ($rows === []) {
            $this->info('Tidak ada thread Instagram dengan tiket duplikat yang perlu digabung.');

            return self::SUCCESS;
        }

        $this->table(
            ['Thread ID', 'Top-Level Comment', 'Tiket Akar', 'Tiket Digabung', 'Pesan Dipindah', 'PIC', 'Flag Dipindah'],
            $rows
        );

        $this->info('Total thread duplikat diproses: '.count($rows));

        return self::SUCCESS;
    }

    /**
     * @param  Collection<int, Ticket>  $duplicates
     */
    private function executeMerge(InstagramThread $thread, Ticket $root, $duplicates, InstagramReplyQuoteResolver $quoteResolver): void
    {
        DB::transaction(function () use ($thread, $root, $duplicates, $quoteResolver): void {
            foreach ($duplicates as $dup) {
                $occurredAt = $dup->external_occurred_at ?? $dup->created_at ?? now();

                // 1. Pindahkan komentar utama tiket duplikat sebagai balasan_pelapor di tiket akar (idempoten).
                if ($dup->ig_comment_id !== null && ! TicketResponse::query()->where('ig_comment_id', $dup->ig_comment_id)->exists()) {
                    $resp = TicketResponse::create([
                        'ticket_id' => $root->id,
                        'instagram_thread_id' => $thread->id,
                        'user_id' => null,
                        'type' => 'balasan_pelapor',
                        'is_internal' => false,
                        'is_system' => false,
                        'message' => $dup->content,
                        'ig_comment_id' => $dup->ig_comment_id,
                        'ig_parent_comment_id' => $dup->ig_parent_id ?? $thread->top_level_comment_id,
                        'ig_username' => $dup->instagramUsername(),
                        'email_status' => EmailStatus::Skipped,
                        'sent_at' => $occurredAt,
                    ]);
                    $resp->forceFill(['created_at' => $occurredAt, 'updated_at' => $occurredAt])->saveQuietly();
                }

                // 2. Pindahkan tanggapan yang sudah ada di tiket duplikat ke tiket akar.
                TicketResponse::query()
                    ->where('ticket_id', $dup->id)
                    ->update([
                        'ticket_id' => $root->id,
                        'instagram_thread_id' => $thread->id,
                    ]);

                // 3. Pindahkan lampiran ke tiket akar.
                TicketAttachment::query()
                    ->where('ticket_id', $dup->id)
                    ->update(['ticket_id' => $root->id]);

                // 4. Pindahkan flag bila tiket akar belum diflag.
                if (! $root->is_flagged && $dup->is_flagged) {
                    $root->forceFill([
                        'is_flagged' => true,
                        'flagged_at' => $dup->flagged_at,
                        'flagged_by' => $dup->flagged_by,
                        'flag_note' => $dup->flag_note,
                    ])->save();
                }

                // 5. PIC tiket akar menang; jika PIC akar kosong, ambil dari duplikat pertama yang ber-PIC.
                if ($root->assigned_to === null && $dup->assigned_to !== null) {
                    $root->forceFill([
                        'assigned_to' => $dup->assigned_to,
                        'assigned_at' => $dup->assigned_at,
                    ])->save();
                }

                // 6. Tandai tiket duplikat digabung & soft delete (tidak menghapus permanen).
                $dup->forceFill(['merged_into_id' => $root->id])->save();
                $dup->delete();

                AuditLogger::log(
                    eventType: 'ticket.merged_instagram_thread',
                    category: 'ticket',
                    ticket: $root,
                    meta: [
                        'merged_ticket_id' => $dup->id,
                        'merged_ticket_number' => $dup->ticket_number,
                        'thread_id' => $thread->id,
                    ],
                    broadcast: false,
                );
            }

            $quoteResolver->reindexThread($thread);
        });
    }
}
