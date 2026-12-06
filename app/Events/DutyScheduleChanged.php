<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Perubahan jadwal piket (assign/ganti/hapus, konflik karena cuti/libur).
 *
 * Payload sengaja ringan: klien hanya memicu partial reload halaman yang
 * sudah terotorisasi, bukan menerima data operator lewat payload mentah.
 */
class DutyScheduleChanged implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public string $reason,
        public ?string $date = null,
        public ?int $userId = null,
    ) {}

    /**
     * @return array<int, PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return [new PrivateChannel('duty.schedule')];
    }

    public function broadcastAs(): string
    {
        return 'duty.schedule.changed';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'reason' => $this->reason,
            'date' => $this->date,
            'user_id' => $this->userId,
        ];
    }
}
