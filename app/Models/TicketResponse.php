<?php

namespace App\Models;

use App\Actions\AutoCloseTickets;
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
        // Alur SLA 2 arah:
        //  1. Balasan publik operator -> mulai hitung mundur "menunggu pelapor"
        //     (`sla_waiting_for = reporter`), aktifkan kembali tiket bila sebelumnya
        //     Kedaluwarsa (`is_expired = false`), dan isi `responded_at` pada catatan
        //     keterlambatan tanpa menghapus riwayatnya.
        //  2. Balasan pelapor (setelah pernah dibalas petugas) -> mulai hitung mundur
        //     "menunggu operator" (`sla_waiting_for = operator`). Pesan susulan dari
        //     pelapor saat sudah menunggu operator TIDAK mengulang hitungan.
        static::created(function (self $response): void {
            if ($response->is_system) {
                return;
            }

            if ($response->user_id !== null) {
                if ((bool) $response->is_internal) {
                    return;
                }

                $respondedAt = $response->sent_at ?? $response->created_at ?? now();
                $ticket = Ticket::query()->find($response->ticket_id);
                $deadline = $ticket !== null
                    ? AutoCloseTickets::computeDeadlineFor($ticket, $respondedAt)
                    : null;

                Ticket::query()
                    ->whereKey($response->ticket_id)
                    ->update([
                        'last_staff_response_at' => $respondedAt,
                        'sla_deadline_at' => $deadline,
                        'sla_waiting_for' => $deadline !== null ? AutoCloseTickets::WAITING_FOR_REPORTER : null,
                        'is_expired' => false,
                        'expired_at' => null,
                    ]);

                // Tutup catatan keterlambatan aktif tanpa menghapus riwayatnya.
                TicketSlaBreach::query()
                    ->where('ticket_id', $response->ticket_id)
                    ->whereNull('responded_at')
                    ->update([
                        'responded_at' => $respondedAt,
                        'responded_by' => $response->user_id,
                    ]);

                return;
            }

            // Balasan dari pelapor (bukan echo akun resmi).
            if ((bool) $response->is_echo) {
                return;
            }

            $ticket = Ticket::query()->find($response->ticket_id);
            if ($ticket === null) {
                return;
            }

            // Laporan baru yang belum pernah dibalas petugas: hitung mundur belum berjalan.
            if ($ticket->last_staff_response_at === null && $ticket->status === 'baru') {
                return;
            }

            // Pesan susulan dari pelapor saat sudah menunggu operator tidak mengulang hitungan.
            if ($ticket->sla_waiting_for === AutoCloseTickets::WAITING_FOR_OPERATOR) {
                return;
            }

            $repliedAt = $response->sent_at ?? $response->created_at ?? now();
            $deadline = AutoCloseTickets::computeDeadlineFor($ticket, $repliedAt);

            Ticket::query()
                ->whereKey($response->ticket_id)
                ->update([
                    'sla_deadline_at' => $deadline,
                    'sla_waiting_for' => $deadline !== null ? AutoCloseTickets::WAITING_FOR_OPERATOR : null,
                ]);
        });
    }
}
