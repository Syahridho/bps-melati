<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DutyScheduleOverride extends Model
{
    protected $fillable = [
        'duty_schedule_id',
        'date',
        'original_user_id',
        'replacement_user_id',
        'created_by',
        'reason',
    ];

    protected function casts(): array
    {
        return [
            'date' => 'date',
        ];
    }

    public function dutySchedule(): BelongsTo
    {
        return $this->belongsTo(DutySchedule::class);
    }

    public function originalOperator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'original_user_id')->withTrashed();
    }

    public function replacementOperator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'replacement_user_id')->withTrashed();
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by')->withTrashed();
    }
}
