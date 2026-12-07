<?php

namespace App\Events;

use App\Models\Ticket;
use App\Models\TicketResponse;
use App\Support\ProfanityFilter;
use App\Support\TicketResponsePayload;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PresenceChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Status / isi tiket berubah (balasan baru, pelapor membalas, tiket selesai).
 *
 * Kanal publik `ticket.{ticket_number}` tetap dipertahankan karena halaman
 * /check milik pelapor belum login dan hanya boleh memakai kanal publik. Nama
 * kanal dinormalisasi lewat `Ticket::publicChannelName()` karena nomor tiket
 * memuat `/` yang tidak diizinkan protokol Pusher/Reverb.
 *
 * ShouldBroadcastNow (bukan ShouldBroadcast): halaman /check menunggu status
 * terbaru dari petugas, jadi penundaan akibat antrean `broadcasts` (atau worker
 * yang mati) langsung terasa oleh pelapor. Payload kecil, aman dikirim inline.
 *
 * Tidak ada afterCommit: pemanggil (App\Actions\ReplyToTicket dan
 * CheckTicketController) dispatch setelah transaksi database selesai commit.
 */
class TicketUpdated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public Ticket $ticket,
        public ?TicketResponse $response = null,
        public ?int $actorId = null,
    ) {}

    /**
     * @return array<int, Channel>
     */
    public function broadcastOn(): array
    {
        return [
            new Channel(Ticket::publicChannelName($this->ticket->ticket_number)),
            new PresenceChannel('ticket.'.$this->ticket->id),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        $payload = [
            'ticket_id' => $this->ticket->id,
            'ticket_number' => $this->ticket->ticket_number,
            'status' => $this->ticket->status,
            'version' => $this->ticket->version,
            'assigned_to' => $this->ticket->assigned_to,
            'assigned_to_name' => $this->ticket->assignedTo?->name,
            'assignment_mode' => $this->ticket->assignment_mode,
            'actor_id' => $this->actorId,
            'completed_at' => $this->ticket->completed_at?->toIso8601String(),
            'rating' => $this->ticket->rating,
            'rating_comment' => $this->ticket->rating_comment,
            'rated_at' => $this->ticket->rated_at?->toIso8601String(),
        ];

        if ($this->response !== null && ! (bool) $this->response->is_internal) {
            $payload['response'] = TicketResponsePayload::from(
                $this->response,
                $this->ticket,
                app(ProfanityFilter::class),
                false
            );
        }

        return $payload;
    }

    public function broadcastAs(): string
    {
        return 'ticket.updated';
    }
}
