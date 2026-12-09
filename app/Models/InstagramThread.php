<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class InstagramThread extends Model
{
    protected $fillable = [
        'media_id',
        'top_level_comment_id',
        'own_username',
        'last_synced_at',
    ];

    protected function casts(): array
    {
        return [
            'last_synced_at' => 'datetime',
        ];
    }

    public function tickets(): HasMany
    {
        return $this->hasMany(Ticket::class, 'instagram_thread_id');
    }

    public function responses(): HasMany
    {
        return $this->hasMany(TicketResponse::class, 'instagram_thread_id');
    }
}
