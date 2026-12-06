<?php

namespace App\Notifications;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\BroadcastMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;

/**
 * Notifikasi fitur Jadwal Operator (pengajuan cuti, hasil keputusan,
 * konflik jadwal, dan operator bertugas yang belum login).
 *
 * Saluran: database + broadcast (pola yang sama dengan LaporanNotification,
 * sehingga lonceng notifikasi memakai event `.notifications` yang sudah ada).
 * Dikirim lewat antrean `notifications` agar tidak memblokir request.
 */
class DutyNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public string $notificationId;

    /**
     * @param  array{title: string, message: string, url?: string|null, actor_name?: string|null, date?: string|null}  $data
     * @param  array<int, int>  $recipientUserIds
     */
    public function __construct(
        public string $type,
        public array $data,
        public array $recipientUserIds = [],
    ) {
        $this->notificationId = (string) Str::uuid();
        $this->onQueue('notifications');
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        if (! config('notifications.enabled', true)) {
            return [];
        }

        return ['database', 'broadcast'];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return $this->payload();
    }

    public function toBroadcast(object $notifiable): BroadcastMessage
    {
        return new BroadcastMessage($this->payload());
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(): array
    {
        return [
            'id' => $this->notificationId,
            'type' => $this->type,
            'title' => $this->data['title'],
            'message' => $this->data['message'],
            'ticket_number' => null,
            'url' => $this->data['url'] ?? null,
            'actor_name' => $this->data['actor_name'] ?? null,
            'read_at' => null,
            'created_at' => now()->toIso8601String(),
        ];
    }

    public function broadcastAs(): string
    {
        return 'notifications';
    }

    /**
     * @return array<int, PrivateChannel>
     */
    public function broadcastOn(): array
    {
        $channels = [];

        foreach ($this->recipientUserIds as $userId) {
            $channels[] = new PrivateChannel('App.Models.User.'.(int) $userId);
        }

        return $channels;
    }
}
