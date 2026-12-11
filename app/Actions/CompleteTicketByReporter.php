<?php

namespace App\Actions;

use App\Events\InboxUpdated;
use App\Events\TicketClosedByReporter;
use App\Events\TicketUpdated;
use App\Models\Ticket;
use App\Models\TicketStatusHistory;
use App\Models\User;
use App\Support\AppSettings;
use App\Support\SafeBroadcast;
use Illuminate\Support\Facades\DB;

/**
 * Satu pintu penutupan laporan oleh pelapor untuk web dan REST API.
 *
 * Menangani:
 *  - normalisasi rating/komentar mengikuti setting "Penilaian Pelapor",
 *  - aturan validasi rating yang sama di kedua jalur,
 *  - transisi status selesai dengan row lock (aman dari balapan),
 *  - broadcast perubahan ke dashboard/operator.
 */
class CompleteTicketByReporter
{
    /**
     * Normalisasi input rating sesuai status fitur. Saat fitur OFF, rating
     * dan komentar dibuang tanpa error agar klien lama tetap bisa menutup
     * laporan.
     *
     * @return array{rating: int|null, comment: string|null}
     */
    public function ratingPayload(mixed $rating, mixed $comment): array
    {
        if (! AppSettings::ratingEnabled()) {
            return ['rating' => null, 'comment' => null];
        }

        $normalizedRating = ($rating !== null && $rating !== '') ? (int) $rating : null;

        $normalizedComment = $comment !== null ? trim((string) $comment) : null;

        if ($normalizedComment === '') {
            $normalizedComment = null;
        }

        return ['rating' => $normalizedRating, 'comment' => $normalizedComment];
    }

    /**
     * Aturan validasi rating/komentar. Saat fitur OFF tidak ada batasan nilai
     * supaya klien versi lama tidak gagal menutup laporan.
     *
     * @return array<string, list<string>>
     */
    public function ratingRules(): array
    {
        if (! AppSettings::ratingEnabled()) {
            return [
                'rating' => ['nullable'],
                'comment' => ['nullable'],
            ];
        }

        return [
            'rating' => ['nullable', 'integer', 'min:1', 'max:5'],
            'comment' => ['nullable', 'string', 'max:'.self::commentMax()],
        ];
    }

    /**
     * Tandai tiket selesai dan simpan rating/komentar.
     *
     * @return bool true bila tiket benar-benar baru ditutup oleh pemanggilan ini.
     */
    public function handle(Ticket $ticket, ?int $rating, ?string $comment): bool
    {
        if ($ticket->status === 'selesai') {
            return false;
        }

        $didComplete = DB::transaction(function () use ($ticket, $rating, $comment): bool {
            $locked = Ticket::query()->lockForUpdate()->find($ticket->id);

            if ($locked === null || $locked->status === 'selesai') {
                return false;
            }

            $completedAt = now();
            $previousStatus = $locked->status;

            $payload = [
                'status' => 'selesai',
                'completed_at' => $completedAt,
                'first_completed_at' => $locked->first_completed_at ?? $completedAt,
                'has_been_completed' => true,
                'closed_reason' => 'reporter',
            ];

            if ($locked->rating === null && $locked->first_completed_at === null) {
                $payload['rating'] = $rating;
                $payload['rating_comment'] = $comment;
                $payload['rated_at'] = ($rating !== null || $comment !== null) ? $completedAt : null;
                $payload['rating_source'] = $rating !== null ? AutoCloseTickets::RATING_SOURCE_REPORTER : null;
            }

            $locked->update($payload);

            TicketStatusHistory::query()->create([
                'ticket_id' => $locked->id,
                'from_status' => $previousStatus,
                'to_status' => 'selesai',
                'reason' => 'reporter',
                'created_at' => $completedAt,
            ]);

            return true;
        }, 3);

        if (! $didComplete) {
            return false;
        }

        $ticket->refresh();

        $context = ['ticket_id' => $ticket->id, 'ticket_number' => $ticket->ticket_number];

        SafeBroadcast::send('InboxUpdated', fn () => InboxUpdated::dispatch($ticket, 'Pelapor'), $context);
        SafeBroadcast::send('TicketUpdated', fn () => TicketUpdated::dispatch($ticket), $context);

        $operatorUserIds = $this->operatorRecipients($ticket);

        SafeBroadcast::send('TicketClosedByReporter', fn () => TicketClosedByReporter::dispatch(
            ticketId: (int) $ticket->id,
            ticketNumber: (string) $ticket->ticket_number,
            status: (string) $ticket->status,
            rating: $ticket->rating,
            ratingComment: $ticket->rating_comment,
            ratedAt: $ticket->rated_at?->toIso8601String(),
            closedAt: $ticket->completed_at?->toIso8601String(),
            operatorUserIds: $operatorUserIds,
        ), $context);

        return true;
    }

    /**
     * Batas maksimum komentar rating (default 1000, sama untuk web & API).
     */
    public static function commentMax(): int
    {
        $candidates = [
            config('ticket.rating_comment_max'),
            config('ticket.rating_comment_max_length'),
            config('ticket.rating.comment_max'),
            config('ticket.rating.comment_max_length'),
            config('ticket.rating.max_comment_length'),
            config('rating.comment_max'),
            config('rating.comment_max_length'),
            config('rating.max_comment_length'),
            config('rating.rating_comment_max'),
            config('tickets.rating_comment_max'),
            config('tickets.rating_comment_max_length'),
            config('tickets.rating.comment_max'),
            config('feedback.rating_comment_max'),
            config('feedback.comment_max'),
            config('feedback.comment_max_length'),
            config('feedback.max_comment_length'),
        ];

        foreach ($candidates as $value) {
            if (is_numeric($value) && (int) $value > 0) {
                return (int) $value;
            }
        }

        return 1000;
    }

    /**
     * Operator (dan operator tim) yang perlu menerima sinyal laporan ditutup.
     *
     * @return list<int>
     */
    private function operatorRecipients(Ticket $ticket): array
    {
        $operatorUserIds = [];

        foreach ([$ticket->created_by, $ticket->assigned_to] as $candidateUserId) {
            if (! $candidateUserId) {
                continue;
            }

            $candidate = User::find($candidateUserId);

            if ($candidate && ($candidate->isOperator() || $candidate->isOperatorTim())) {
                $operatorUserIds[] = (int) $candidateUserId;
            }
        }

        return array_values(array_unique($operatorUserIds));
    }
}
