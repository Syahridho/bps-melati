<?php

namespace App\Events;

use App\Enums\SocialReplyStatus;
use App\Models\SocialReplyDelivery;
use App\Models\Ticket;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PresenceChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class TicketResponseSocialStatusUpdated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public SocialReplyDelivery $delivery,
        public Ticket $ticket,
    ) {}

    /**
     * @return array<int, Channel>
     */
    public function broadcastOn(): array
    {
        // Presence channel yang sama dengan event tiket lain (`ticket.{id}`),
        // karena halaman detail berlangganan lewat Echo `join()`.
        return [
            new PresenceChannel('ticket.'.$this->ticket->id),
        ];
    }

    public function broadcastAs(): string
    {
        return 'ticket.response.social-status-updated';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        $status = $this->delivery->status instanceof SocialReplyStatus
            ? $this->delivery->status->value
            : (string) $this->delivery->status;

        return [
            'ticket_id' => $this->ticket->id,
            'ticket_number' => $this->ticket->ticket_number,
            'response_id' => $this->delivery->ticket_response_id,
            'social_delivery' => [
                'id' => $this->delivery->id,
                'platform' => $this->delivery->platform,
                'status' => $status,
                'platform_reply_id' => $this->delivery->platform_reply_id,
                'last_error_code' => $this->delivery->last_error_code,
                'last_error_message' => $this->delivery->last_error_message,
                'sent_at' => $this->delivery->sent_at?->toIso8601String(),
                'attempts' => (int) $this->delivery->attempts,
            ],
        ];
    }
}
