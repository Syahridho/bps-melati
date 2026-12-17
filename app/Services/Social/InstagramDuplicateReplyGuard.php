<?php

namespace App\Services\Social;

use App\Models\Ticket;
use App\Models\TicketResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

class InstagramDuplicateReplyGuard
{
    public function __construct(
        private readonly InstagramThreadSyncService $syncService,
    ) {}

    /**
     * Sinkronkan thread terbaru lalu cek apakah akun resmi sudah membalas pelapor yang sama
     * setelah komentar terakhir pelapor tersebut.
     *
     * @return array{
     *     duplicate: bool,
     *     official_author?: string,
     *     target_username?: string,
     *     sent_at?: string|null,
     *     excerpt?: string,
     *     message?: string
     * }
     */
    public function check(
        Ticket $ticket,
        string $message,
        ?int $replyToTicketId = null,
        ?int $replyToResponseId = null,
        string $replyChannel = 'comment',
    ): array {
        if ($ticket->socialPlatform() !== 'instagram') {
            return ['duplicate' => false];
        }

        // Balasan DM tidak boleh diblokir oleh riwayat balasan komentar publik.
        if ($replyChannel === 'dm') {
            return ['duplicate' => false];
        }

        // Sinkronisasi otomatis sesaat sebelum pengiriman agar cek memakai data terbaru dari IG.
        $this->syncService->syncTicketThread($ticket);
        $ticket->refresh();

        $targetResponse = $replyToResponseId !== null ? TicketResponse::query()->find($replyToResponseId) : null;
        $targetUsername = $this->resolveTargetUsername($ticket, $message, $replyToTicketId, $targetResponse);
        if ($targetUsername === null) {
            return ['duplicate' => false];
        }

        $normalizedTarget = ltrim(mb_strtolower($targetUsername), '@');
        $rootId = (string) ($ticket->instagramRootId() ?? '');

        $threadTickets = Ticket::query()
            ->where('source_app', 'social_instagram')
            ->where(function ($q) use ($ticket, $rootId): void {
                if ($ticket->instagram_thread_id !== null) {
                    $q->where('instagram_thread_id', $ticket->instagram_thread_id);
                } elseif ($rootId !== '') {
                    $q->where('ig_root_comment_id', $rootId)
                        ->orWhere('ig_comment_id', $rootId);
                } else {
                    $q->whereKey($ticket->id);
                }
            })
            ->get();

        $targetTickets = $threadTickets->filter(
            fn (Ticket $t): bool => ltrim(mb_strtolower((string) ($t->instagramUsername() ?? '')), '@') === $normalizedTarget
        );

        $targetTicketIds = $targetTickets->pluck('id')->all();
        $threadTicketIds = $threadTickets->pluck('id')->push($ticket->id)->unique()->all();

        $responses = TicketResponse::query()
            ->with(['user', 'socialDelivery'])
            ->where('is_internal', false)
            ->where('is_system', false)
            ->where(function ($q) use ($ticket, $threadTicketIds): void {
                if ($ticket->instagram_thread_id !== null) {
                    $q->where('instagram_thread_id', $ticket->instagram_thread_id);
                }
                $q->orWhereIn('ticket_id', $threadTicketIds);
            })
            ->orderByDesc('sent_at')
            ->orderByDesc('created_at')
            ->get();

        // Hitung waktu komentar TERAKHIR dari target (baik sebagai Ticket maupun TicketResponse pelapor).
        $targetTimes = $targetTickets
            ->map(fn (Ticket $t) => $t->external_occurred_at ?? $t->created_at)
            ->filter();

        if ($targetResponse !== null) {
            $respTime = $targetResponse->sent_at ?? $targetResponse->created_at;
            if ($respTime !== null) {
                $targetTimes->push($respTime);
            }
        }

        foreach ($responses as $r) {
            if ($r->user_id !== null || $r->source === 'instagram_direct') {
                continue;
            }
            $rHandle = ltrim(mb_strtolower((string) ($r->ig_username ?? '')), '@');
            if ($rHandle === $normalizedTarget) {
                $rAt = $r->sent_at ?? $r->created_at;
                if ($rAt !== null) {
                    $targetTimes->push($rAt);
                }
            }
        }

        $latestTargetAt = $targetTimes
            ->sortByDesc(fn (Carbon $d): int => $d->getTimestamp())
            ->first();

        foreach ($responses as $resp) {
            // Hanya balasan resmi (petugas atau akun resmi langsung dari IG), bukan komentar pelapor.
            if ($resp->user_id === null && $resp->source !== 'instagram_direct') {
                continue;
            }

            // Abaikan balasan DM saja atau balasan komentar publik yang gagal/dilewati pengirimannya.
            $delivery = $resp->socialDelivery;
            if ($resp->channel_type === 'dm' || $delivery?->reply_channel === 'dm') {
                continue;
            }

            $deliveryStatus = $delivery?->status?->value;
            if ($deliveryStatus !== null && in_array($deliveryStatus, ['failed', 'skipped'], true)) {
                continue;
            }

            $respAt = $resp->sent_at ?? $resp->created_at;
            if ($respAt !== null && $latestTargetAt !== null && $respAt->lessThan($latestTargetAt)) {
                continue;
            }

            $matchesTarget = false;
            if ($replyToResponseId !== null && $resp->reply_to_id !== null && (int) $resp->reply_to_id === $replyToResponseId) {
                $matchesTarget = true;
            } elseif (preg_match('/^@([A-Za-z0-9_.]+)/', trim((string) $resp->message), $m) === 1) {
                $matchesTarget = ltrim(mb_strtolower($m[1]), '@') === $normalizedTarget;
            } elseif ($replyToResponseId === null && $resp->reply_to_ticket_id !== null && in_array($resp->reply_to_ticket_id, $targetTicketIds, true)) {
                $matchesTarget = true;
            }

            if (! $matchesTarget) {
                continue;
            }

            $officialHandle = ltrim((string) ($resp->ig_username ?? config('services.meta.ig_username', '')), '@');
            $officialAuthor = $officialHandle !== '' ? '@'.$officialHandle : ($resp->user?->name ?? 'akun resmi');
            $formattedTime = $respAt !== null
                ? $respAt->copy()->setTimezone((string) config('app.timezone', 'Asia/Jakarta'))->format('d M Y H:i')
                : '-';
            $excerpt = Str::limit(trim((string) $resp->message), 80);

            return [
                'duplicate' => true,
                'official_author' => $officialAuthor,
                'target_username' => $targetUsername,
                'sent_at' => $respAt?->toIso8601String(),
                'excerpt' => $excerpt,
                'message' => "Sudah ada balasan dari {$officialAuthor} untuk @{$targetUsername} pada {$formattedTime}: '{$excerpt}'. Tetap kirim?",
            ];
        }

        return ['duplicate' => false];
    }

    private function resolveTargetUsername(Ticket $ticket, string $message, ?int $replyToTicketId, ?TicketResponse $targetResponse = null): ?string
    {
        if ($targetResponse !== null && $targetResponse->user_id === null && filled($targetResponse->ig_username)) {
            return ltrim(trim((string) $targetResponse->ig_username), '@');
        }

        if (preg_match('/^@([A-Za-z0-9_.]+)/', trim($message), $m) === 1) {
            return ltrim($m[1], '@');
        }

        if ($replyToTicketId !== null) {
            $target = Ticket::query()->find($replyToTicketId);
            if ($target?->instagramUsername() !== null) {
                return $target->instagramUsername();
            }
        }

        return $ticket->instagramUsername();
    }
}
