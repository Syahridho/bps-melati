<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CommentImportRun extends Model
{
    public const LOCK_TIMEOUT_SECONDS = 180;

    protected $fillable = [
        'platform',
        'status',
        'started_at',
        'finished_at',
        'fetched',
        'created',
        'skipped',
        'skipped_reasons',
        'error_message',
        'triggered_by',
        'user_id',
    ];

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'fetched' => 'integer',
            'created' => 'integer',
            'skipped' => 'integer',
            'skipped_reasons' => 'array',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isStaleRunning(): bool
    {
        if ($this->status !== 'running') {
            return false;
        }

        $started = $this->started_at ?? $this->created_at;
        if ($started === null) {
            return true;
        }

        return $started->diffInSeconds(now()) >= self::LOCK_TIMEOUT_SECONDS;
    }

    /**
     * Format ringkas status platform untuk respons API & props Inertia.
     *
     * @return array<string, mixed>
     */
    public static function statusPayloadFor(string $platform): array
    {
        $latest = self::query()
            ->where('platform', $platform)
            ->latest('id')
            ->first();

        if ($latest === null) {
            return [
                'platform' => $platform,
                'status' => 'idle',
                'started_at' => null,
                'finished_at' => null,
                'fetched' => 0,
                'created' => 0,
                'skipped' => 0,
                'skipped_reasons' => [],
                'error_message' => null,
            ];
        }

        // Jangan biarkan status running menggantung selamanya bila worker mati.
        if ($latest->isStaleRunning()) {
            $latest->update([
                'status' => 'failed',
                'finished_at' => now(),
                'error_message' => $latest->error_message ?: 'Proses impor terhenti sebelum selesai (timeout).',
            ]);
        }

        return [
            'platform' => $platform,
            'status' => $latest->status,
            'started_at' => $latest->started_at?->toIso8601String(),
            'finished_at' => $latest->finished_at?->toIso8601String(),
            'fetched' => (int) $latest->fetched,
            'created' => (int) $latest->created,
            'skipped' => (int) $latest->skipped,
            'skipped_reasons' => (array) ($latest->skipped_reasons ?? []),
            'error_message' => $latest->error_message,
        ];
    }
}
