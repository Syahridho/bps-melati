<?php

namespace App\Models;

use App\Enums\DutyStatus;
use App\Support\DutyCache;
use Database\Factories\DutyScheduleFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * Jadwal piket operator: satu tanggal hanya boleh diisi satu operator.
 *
 * Hari ini dan hari yang sudah lewat terkunci (`isLocked() === true`) dan
 * tidak dapat diubah atau dihapus, kecuali melalui jalur terkontrol
 * (`withoutLockGuard`) seperti command koreksi khusus.
 */
class DutySchedule extends Model
{
    /** @use HasFactory<DutyScheduleFactory> */
    use HasFactory;

    public const LOCKED_MESSAGE = 'Jadwal hari ini dan hari yang sudah lewat tidak dapat diubah.';

    private static bool $bypassLockGuard = false;

    protected $fillable = [
        'date',
        'user_id',
        'assigned_by',
        'note',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'date' => 'date',
            'status' => DutyStatus::class,
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (DutySchedule $schedule): void {
            if (self::$bypassLockGuard) {
                return;
            }

            $originalDate = $schedule->getRawOriginal('date');
            if ($originalDate !== null && self::isDateLocked((string) $originalDate)) {
                throw new LogicException(self::LOCKED_MESSAGE);
            }

            if ($schedule->date !== null && self::isDateLocked($schedule->date)) {
                throw new LogicException(self::LOCKED_MESSAGE);
            }
        });

        static::deleting(function (DutySchedule $schedule): void {
            if (self::$bypassLockGuard) {
                return;
            }

            $originalDate = $schedule->getRawOriginal('date') ?? $schedule->date;
            if ($originalDate !== null && self::isDateLocked($originalDate)) {
                throw new LogicException(self::LOCKED_MESSAGE);
            }
        });
    }

    /**
     * Jalankan callback dengan melewati guard penguncian model (hanya untuk
     * command koreksi khusus atau seeding pengujian).
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public static function withoutLockGuard(callable $callback): mixed
    {
        $previous = self::$bypassLockGuard;
        self::$bypassLockGuard = true;

        try {
            return $callback();
        } finally {
            self::$bypassLockGuard = $previous;
        }
    }

    public static function isDateLocked(Carbon|string $date): bool
    {
        $tz = DutyCache::timezone();
        $target = $date instanceof Carbon
            ? $date->copy()->timezone($tz)->startOfDay()
            : Carbon::parse($date, $tz)->startOfDay();

        return $target->lte(DutyCache::today());
    }

    public function isLocked(): bool
    {
        if ($this->date === null) {
            return false;
        }

        return self::isDateLocked($this->date);
    }

    public function isEditable(): bool
    {
        return ! $this->isLocked();
    }

    public function operator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id')->withTrashed();
    }

    public function assignedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_by')->withTrashed();
    }

    public function override(): HasOne
    {
        return $this->hasOne(DutyScheduleOverride::class, 'duty_schedule_id');
    }

    public function scopeBetweenDates(Builder $query, Carbon $start, Carbon $end): Builder
    {
        return $query->whereBetween('date', [$start->toDateString(), $end->toDateString()]);
    }

    public function scopeForOperator(Builder $query, User $user): Builder
    {
        return $query->where('user_id', $user->id);
    }

    public function isConflict(): bool
    {
        return $this->status === DutyStatus::Conflict;
    }
}
