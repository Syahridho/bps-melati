<?php

namespace App\Models;

use App\Enums\SocialReplyStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SocialReplyDelivery extends Model
{
    protected $fillable = [
        'ticket_response_id',
        'platform',
        'status',
        'target_external_id',
        'platform_reply_id',
        'attempts',
        'last_error_code',
        'last_error_message',
        'sent_at',
    ];

    protected function casts(): array
    {
        return [
            'status' => SocialReplyStatus::class,
            'attempts' => 'integer',
            'sent_at' => 'datetime',
        ];
    }

    public function ticketResponse(): BelongsTo
    {
        return $this->belongsTo(TicketResponse::class);
    }
}
