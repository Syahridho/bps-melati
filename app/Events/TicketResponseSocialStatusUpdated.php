<?php

namespace App\Events;

use App\Models\SocialReplyDelivery;
use App\Models\Ticket;
use App\Services\Social\DeliveryStatus;
use App\Support\TicketResponsePayload;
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
        $status = DeliveryStatus::value($this->delivery) ?? (string) $this->delivery->status;

        $response = $this->delivery->ticketResponse;

        return [
            'ticket_id' => $this->ticket->id,
            'ticket_number' => $this->ticket->ticket_number,
            'response_id' => $this->delivery->ticket_response_id,
            'delivery_state' => $response !== null ? TicketResponsePayload::deliveryState($response) : null,
            'social_delivery' => [
                'id' => $this->delivery->id,
                'platform' => $this->delivery->platform,
                'status' => $status,
                'platform_reply_id' => $this->delivery->platform_reply_id,
                'last_error_code' => $this->delivery->last_error_code,
                'last_error_message' => $this->delivery->last_error_message,
                'sent_at' => $this->delivery->sent_at?->toIso8601String(),
                'queued_at' => $this->delivery->queued_at?->toIso8601String(),
                'last_attempt_at' => $this->delivery->last_attempt_at?->toIso8601String(),
                'attempts' => (int) $this->delivery->attempts,
            ],
        ];
    }
}
