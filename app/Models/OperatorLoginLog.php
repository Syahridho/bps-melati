<?php

namespace App\Models;

use Database\Factories\OperatorLoginLogFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Catatan login operator. Diisi oleh listener event Login bawaan Laravel.
 * Hanya operator (bukan admin/operator_tim) yang dicatat.
 */
class OperatorLoginLog extends Model
{
    /** @use HasFactory<OperatorLoginLogFactory> */
    use HasFactory;

    protected $fillable = [
        'user_id',
        'logged_in_at',
        'date',
        'ip_address',
        'user_agent',
        'is_on_duty',
        'late_minutes',
    ];

    protected function casts(): array
    {
        return [
            'logged_in_at' => 'datetime',
            'date' => 'date',
            'is_on_duty' => 'boolean',
            'late_minutes' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    public function scopeOnDate(Builder $query, string $date): Builder
    {
        return $query->where('date', $date);
    }
}
