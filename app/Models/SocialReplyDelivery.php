<?php

namespace App\Models;

use App\Enums\SocialReplyStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SocialReplyDelivery extends Model
{
    protected $fillable = [
        'ticket_response_id',
        'reply_to_ticket_id',
        'tag_username',
        'extra_tags',
        'platform',
        'idempotency_key',
        'status',
        'target_external_id',
        'platform_reply_id',
        'ig_reply_id',
        'attempts',
        'last_error_code',
        'last_error_message',
        'error_code',
        'error_message',
        'queued_at',
        'last_attempt_at',
        'stuck_notified_at',
        'sent_at',
    ];

    protected function casts(): array
    {
        return [
            'status' => SocialReplyStatus::class,
            'extra_tags' => 'array',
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

    public function replyToTicket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class, 'reply_to_ticket_id');
    }

    public function effectiveReplyId(): ?string
    {
        $id = trim((string) ($this->ig_reply_id ?? $this->platform_reply_id ?? ''));

        return $id !== '' ? $id : null;
    }

    public function effectiveErrorCode(): ?string
    {
        return $this->error_code ?? $this->last_error_code;
    }
}
