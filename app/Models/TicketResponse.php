<?php

namespace App\Models;

use App\Enums\EmailStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class TicketResponse extends Model
{
    protected $fillable = [
        'ticket_id',
        'instagram_thread_id',
        'source_response_id',
        'reply_to_id',
        'reply_to_ticket_id',
        'target_username',
        'ig_comment_id',
        'external_message_id',
        'ig_parent_comment_id',
        'ig_username',
        'sender_igsid',
        'source',
        'channel_type',
        'is_echo',
        'ig_deleted_at',
        'user_id',
        'type',
        'is_internal',
        'is_system',
        'message',
        'dm_attachments',
        'idempotency_key',
        'sent_at',
        'email_sent_at',
        'email_status',
        'email_failed_at',
        'email_error',
        'email_bounced_at',
    ];

    protected function casts(): array
    {
        return [
            'is_internal' => 'boolean',
            'is_system' => 'boolean',
            'is_echo' => 'boolean',
            'dm_attachments' => 'array',
            'email_status' => EmailStatus::class,
            'sent_at' => 'datetime',
            'email_sent_at' => 'datetime',
            'email_failed_at' => 'datetime',
            'email_bounced_at' => 'datetime',
            'ig_deleted_at' => 'datetime',
        ];
    }

    /**
     * Kunci idempotensi untuk mendeteksi request kembar (double submit / retry).
     */
    public function scopeWithIdempotencyKey($query, ?string $key)
    {
        return $key === null ? $query : $query->where('idempotency_key', $key);
    }

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class);
    }

    public function instagramThread(): BelongsTo
    {
        return $this->belongsTo(InstagramThread::class, 'instagram_thread_id');
    }

    public function sourceResponse(): BelongsTo
    {
        return $this->belongsTo(self::class, 'source_response_id');
    }

    public function deliveredResponse(): HasOne
    {
        return $this->hasOne(self::class, 'source_response_id');
    }

    public function replyTo(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reply_to_id');
    }

    public function replyToTicket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class, 'reply_to_ticket_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(ResponseAttachment::class);
    }

    public function socialDelivery(): HasOne
    {
        return $this->hasOne(SocialReplyDelivery::class);
    }

    protected static function booted(): void
    {
        // Setiap balasan petugas menggeser titik awal hitungan auto close.
        // Dipusatkan di model agar semua jalur (web, API, Input Data, Import)
        // konsisten tanpa perlu menambahkannya di tiap service.
        static::created(function (self $response): void {
            if ($response->user_id === null || $response->is_system) {
                return;
            }

            Ticket::query()
                ->whereKey($response->ticket_id)
                ->update([
                    'last_staff_response_at' => $response->sent_at ?? $response->created_at ?? now(),
                ]);
        });
    }
}
