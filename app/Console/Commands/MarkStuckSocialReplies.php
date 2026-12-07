<?php

namespace App\Console\Commands;

use App\Enums\SocialReplyStatus;
use App\Enums\UserRole;
use App\Models\SocialReplyDelivery;
use App\Models\User;
use App\Services\Social\QueueHealthService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class MarkStuckSocialReplies extends Command
{
    protected $signature = 'social:mark-stuck-replies';

    protected $description = 'Tandai tanggapan media sosial yang macet dan beri tahu admin sekali per tanggapan.';

    public function handle(QueueHealthService $health): int
    {
        // Command terjadwal ini juga bukti bahwa scheduler/worker hidup.
        $health->touchHeartbeat();

        if (! config('services.social_import.reply.notify_stuck', true)) {
            $this->info('Notifikasi tanggapan macet dinonaktifkan.');

            return self::SUCCESS;
        }

        $cutoff = now()->subMinutes(max(1, (int) config('services.social_import.reply.stuck_after_minutes', 2)));
        $notified = 0;

        SocialReplyDelivery::with(['ticketResponse.ticket'])
            ->whereIn('status', [SocialReplyStatus::Pending->value, SocialReplyStatus::Sending->value])
            ->whereNull('stuck_notified_at')
            ->where(function ($query) use ($cutoff): void {
                $query
                    ->where(fn ($q) => $q->where('status', SocialReplyStatus::Pending->value)
                        ->whereRaw('COALESCE(queued_at, created_at) < ?', [$cutoff]))
                    ->orWhere(fn ($q) => $q->where('status', SocialReplyStatus::Sending->value)
                        ->whereRaw('COALESCE(last_attempt_at, updated_at) < ?', [$cutoff]));
            })
            ->chunkById(50, function ($deliveries) use (&$notified): void {
                foreach ($deliveries as $delivery) {
                    $ticket = $delivery->ticketResponse?->ticket;

                    if ($ticket === null) {
                        continue;
                    }

                    $admins = User::query()
                        ->where('role', UserRole::Admin->value)
                        ->where('is_active', true)
                        ->pluck('id');

                    foreach ($admins as $adminId) {
                        DB::table('notifications')->insert([
                            'id' => Str::uuid()->toString(),
                            'type' => 'social_reply_stuck',
                            'notifiable_type' => User::class,
                            'notifiable_id' => (int) $adminId,
                            'data' => json_encode([
                                'id' => $ticket->id,
                                'ticket_number' => $ticket->ticket_number,
                                'type' => $ticket->classification,
                                'title' => 'Pengiriman balasan tertunda',
                                'message' => 'Balasan untuk '.$ticket->ticket_number.' belum terkirim. Pastikan queue worker berjalan.',
                                'url' => '/dashboard/admin/incoming-reports/'.$ticket->ticket_number,
                                'actor_name' => null,
                            ]),
                            'read_at' => null,
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]);
                    }

                    $delivery->update(['stuck_notified_at' => now()]);
                    $notified++;
                }
            });

        $this->info("Tanggapan macet ditandai: {$notified}.");

        return self::SUCCESS;
    }
}
