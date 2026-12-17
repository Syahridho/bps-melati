<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Penyimpanan khusus status jadwal "Off" per user per tanggal.
 * On Duty diambil dari `duty_schedules`, dan Cuti dari `leave_requests` (approved).
 */
class UserOffDay extends Model
{
    protected $fillable = [
        'user_id',
        'date',
        'note',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'date' => 'date',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by')->withTrashed();
    }
}
