<?php

namespace App\Models;

use App\Enums\DutyStatus;
use Database\Factories\DutyScheduleFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Jadwal piket operator: satu tanggal hanya boleh diisi satu operator.
 *
 * Status `conflict` berarti jadwal sudah ada tetapi operatornya kemudian cuti
 * disetujui / tanggalnya menjadi hari libur. Jadwal TIDAK dihapus otomatis;
 * admin yang memilih pengganti.
 */
class DutySchedule extends Model
{
    /** @use HasFactory<DutyScheduleFactory> */
    use HasFactory;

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

    public function operator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id')->withTrashed();
    }

    public function assignedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_by')->withTrashed();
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
