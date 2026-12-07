<?php

namespace App\Services\Social;

use App\Enums\SocialReplyStatus;
use App\Models\SocialReplyDelivery;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Throwable;

/**
 * Kesehatan antrean untuk admin:
 * - heartbeat worker (ditulis job yang berjalan dan command terjadwal),
 * - jumlah job menunggu, job tertua, dan failed_jobs,
 * - jumlah tanggapan yang macet/gagal dikirim.
 *
 * Semua pembacaan dibungkus try/catch: halaman tetap tampil walau Redis/DB
 * sedang bermasalah, dan banner hanya muncul bila ada bukti masalah.
 */
class QueueHealthService
{
    public const HEARTBEAT_KEY = 'queue:worker_heartbeat';

    private const HEARTBEAT_TTL_SECONDS = 180;

    private const QUEUES = ['default', 'notifications', 'broadcasts'];

    public function touchHeartbeat(): void
    {
        try {
            Cache::put(self::HEARTBEAT_KEY, now()->toIso8601String(), self::HEARTBEAT_TTL_SECONDS);
        } catch (Throwable) {
            // Heartbeat bersifat observabilitas; jangan gagalkan job.
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function snapshot(): array
    {
        $threshold = DeliveryStatus::thresholdMinutes();
        $cutoff = now()->subMinutes($threshold);

        $stuckPending = $this->safeCount(fn (): int => SocialReplyDelivery::query()
            ->where('status', SocialReplyStatus::Pending->value)
            ->whereRaw('COALESCE(queued_at, created_at) < ?', [$cutoff])
            ->count());

        $stuckSending = $this->safeCount(fn (): int => SocialReplyDelivery::query()
            ->where('status', SocialReplyStatus::Sending->value)
            ->whereRaw('COALESCE(last_attempt_at, updated_at) < ?', [$cutoff])
            ->count());

        $failed = $this->safeCount(fn (): int => SocialReplyDelivery::query()
            ->where('status', SocialReplyStatus::Failed->value)
            ->count());

        $heartbeatAt = null;

        try {
            $raw = Cache::get(self::HEARTBEAT_KEY);
            $heartbeatAt = is_string($raw) ? Carbon::parse($raw) : null;
        } catch (Throwable) {
            $heartbeatAt = null;
        }

        $stuck = $stuckPending + $stuckSending;

        return [
            'worker_active' => $heartbeatAt !== null && $heartbeatAt->gt(now()->subMinutes(3)),
            'heartbeat_at' => $heartbeatAt?->toIso8601String(),
            'pending_jobs' => $this->pendingJobCount(),
            'oldest_pending_at' => $this->oldestPendingJobAt(),
            'failed_jobs' => $this->safeCount(fn (): int => (int) DB::table('failed_jobs')->count()),
            'stuck' => $stuck,
            'failed' => $failed,
            'affected' => $stuck + $failed,
            'threshold_minutes' => $threshold,
        ];
    }

    /**
     * Data untuk banner admin (ditambahkan URL filter).
     *
     * @return array<string, mixed>
     */
    public function banner(): array
    {
        return $this->snapshot() + [
            'url' => route('dashboard.admin.incoming-reports.index', ['delivery' => 'attention']),
        ];
    }

    private function pendingJobCount(): int
    {
        $total = 0;

        foreach (self::QUEUES as $queue) {
            try {
                $total += (int) app('queue')->size($queue);
            } catch (Throwable) {
                // Driver tidak mendukung size() untuk nama antrean ini.
            }
        }

        return $total;
    }

    private function oldestPendingJobAt(): ?string
    {
        try {
            $driver = (string) config('queue.default');

            if ($driver === 'database') {
                $timestamp = DB::table('jobs')->min('available_at');

                return $timestamp !== null
                    ? Carbon::createFromTimestamp((int) $timestamp)->toIso8601String()
                    : null;
            }

            if ($driver === 'redis') {
                $redis = Redis::connection((string) config('queue.connections.redis.connection', 'default'));
                $oldest = null;

                foreach (self::QUEUES as $queue) {
                    $payload = $redis->lindex("queues:{$queue}", 0);

                    if (! is_string($payload)) {
                        continue;
                    }

                    $data = json_decode($payload, true);
                    $createdAt = is_array($data) && isset($data['createdAt']) ? (int) $data['createdAt'] : null;

                    if ($createdAt !== null && ($oldest === null || $createdAt < $oldest)) {
                        $oldest = $createdAt;
                    }
                }

                return $oldest !== null ? Carbon::createFromTimestamp($oldest)->toIso8601String() : null;
            }
        } catch (Throwable) {
            return null;
        }

        return null;
    }

    /**
     * @param  callable(): int  $callback
     */
    private function safeCount(callable $callback): int
    {
        try {
            return max(0, (int) $callback());
        } catch (Throwable) {
            return 0;
        }
    }
}
