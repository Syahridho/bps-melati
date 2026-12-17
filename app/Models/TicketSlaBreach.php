<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Riwayat keterlambatan (kedaluwarsa SLA) ketika operator/PIC tidak membalas
 * balasan pelapor sampai melewati batas hari yang ditetapkan.
 *
 * Catatan keterlambatan tidak pernah dihapus meski tiket sudah dibalas kembali
 * atau PIC diganti; `responded_at` diisi saat operator akhirnya membalas.
 */
class TicketSlaBreach extends Model
{
    protected $fillable = [
        'ticket_id',
        'pic_user_id',
        'deadline_at',
        'expired_at',
        'responded_at',
        'responded_by',
    ];

    protected function casts(): array
    {
        return [
            'deadline_at' => 'datetime',
            'expired_at' => 'datetime',
            'responded_at' => 'datetime',
        ];
    }

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class)->withTrashed();
    }

    public function pic(): BelongsTo
    {
        return $this->belongsTo(User::class, 'pic_user_id')->withTrashed();
    }

    public function responder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responded_by')->withTrashed();
    }
}
