<?php

namespace App\Console\Commands;

use App\Models\Ticket;
use App\Services\Social\InstagramCommentFetcher;
use Illuminate\Console\Command;

class BackfillInstagramComments extends Command
{
    protected $signature = 'social:backfill-instagram
        {--limit=0 : Batasi jumlah tiket yang diproses (0 = semua)}
        {--dry-run : Tampilkan hasil tanpa menyimpan}';

    protected $description = 'Lengkapi ig_comment_id, ig_username, dan ig_parent_id dari Graph API.';

    public function handle(InstagramCommentFetcher $fetcher): int
    {
        $limit = max(0, (int) $this->option('limit'));
        $dryRun = (bool) $this->option('dry-run');

        $query = Ticket::query()
            ->where('source_app', 'social_instagram')
            ->whereNotNull('external_id')
            ->orderBy('id');

        if ($limit > 0) {
            $query->limit($limit);
        }

        $updated = 0;
        $missing = 0;
        $checked = 0;

        foreach ($query->cursor() as $ticket) {
            $checked++;
            $commentId = (string) ($ticket->ig_comment_id ?? $ticket->external_id);
            $data = $fetcher->fetchComment($commentId);

            if ($data === null) {
                $missing++;

                continue;
            }

            $updates = ['ig_comment_id' => $commentId];
            if (isset($data['username']) && trim((string) $data['username']) !== '') {
                $updates['ig_username'] = ltrim(trim((string) $data['username']), '@');
            }
            $parentId = null;
            if (isset($data['parent_id']) && trim((string) $data['parent_id']) !== '') {
                $parentId = trim((string) $data['parent_id']);
                $updates['ig_parent_id'] = $parentId;
            }
            $updates['ig_root_comment_id'] = $parentId !== null && $parentId !== ''
                ? $parentId
                : $commentId;
            $updates['media_id'] = $ticket->external_parent_id ?: $ticket->media_id;

            if (! $dryRun) {
                $ticket->forceFill($updates)->saveQuietly();
            }

            $updated++;
        }

        $this->info("Diperiksa: {$checked}; diperbarui: {$updated}; tidak ditemukan/dihapus: {$missing}.");

        return self::SUCCESS;
    }
}
