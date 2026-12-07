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
        'queued_at',
        'last_attempt_at',
        'stuck_notified_at',
        'sent_at',
    ];

    protected function casts(): array
    {
        return [
            'status' => SocialReplyStatus::class,
            'attempts' => 'integer',
            'queued_at' => 'datetime',
            'last_attempt_at' => 'datetime',
            'stuck_notified_at' => 'datetime',
            'sent_at' => 'datetime',
        ];
    }

    public function ticketResponse(): BelongsTo
    {
        return $this->belongsTo(TicketResponse::class);
    }
}
