<?php

namespace App\Console\Commands\Concerns;

use App\Models\Ticket;
use App\Services\AuditLogger;

trait SplitsInstagramThreads
{
    public function handleSplit(): int
    {
        $dryRun = (bool) $this->option('dry-run');

        $tickets = Ticket::query()
            ->where('source_app', 'social_instagram')
            ->orderBy('id')
            ->get();

        $groups = $tickets->groupBy(fn (Ticket $ticket): string => (string) ($ticket->instagramMediaId() ?? ''));

        $mixedGroups = 0;
        $updated = 0;

        foreach ($groups as $mediaId => $group) {
            $roots = $group->map(fn (Ticket $ticket): ?string => $ticket->instagramRootId())
                ->filter()
                ->unique()
                ->values();

            $needsSplit = $group->contains(fn (Ticket $ticket): bool => blank($ticket->ig_root_comment_id));

            if ($roots->count() <= 1) {
                foreach ($group as $ticket) {
                    if (blank($ticket->ig_root_comment_id)) {
                        if (! $dryRun) {
                            $ticket->forceFill(['ig_root_comment_id' => $ticket->instagramRootId()])->saveQuietly();
                        }
                        $updated++;
                    }
                }

                continue;
            }

            $mixedGroups++;

            foreach ($group as $ticket) {
                if (blank($ticket->ig_root_comment_id)) {
                    if (! $dryRun) {
                        $ticket->forceFill(['ig_root_comment_id' => $ticket->instagramRootId()])->saveQuietly();
                    }
                    $updated++;
                }
            }

            if (! $dryRun && $needsSplit) {
                foreach ($roots as $rootId) {
                    $rootTicket = $group->first(
                        fn (Ticket $ticket): bool => (string) $ticket->instagramRootId() === (string) $rootId
                    );

                    AuditLogger::log(
                        eventType: 'instagram_thread.split',
                        category: 'ticket',
                        actor: null,
                        ticket: $rootTicket,
                        meta: [
                            'media_id' => $mediaId,
                            'root_comment_id' => $rootId,
                            'bubble_count' => $group->filter(
                                fn (Ticket $ticket): bool => (string) $ticket->instagramRootId() === (string) $rootId
                            )->count(),
                        ],
                    );
                }
            }
        }

        $this->info(sprintf(
            'Diproses: %d tiket; grup campuran: %d; field diperbarui: %d; dry-run: %s.',
            $tickets->count(),
            $mixedGroups,
            $updated,
            $dryRun ? 'ya' : 'tidak'
        ));

        return self::SUCCESS;
    }
}
