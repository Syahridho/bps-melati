<?php

namespace App\Support;

use App\Enums\EmailStatus;
use App\Enums\SocialReplyStatus;
use App\Models\Ticket;
use App\Models\TicketResponse;
use Illuminate\Support\Facades\Storage;

class TicketResponsePayload
{
    /**
     * @return array{
     *     id: int,
     *     user_name: string,
     *     is_reporter: bool,
     *     is_system: bool,
     *     type: string,
     *     message: string,
     *     message_original?: string|null,
     *     has_profanity: bool,
     *     sent_at: string|null,
     *     created_at: string,
     *     email_status: string|null,
     *     email_sent_at: string|null,
     *     email_failed_at: string|null,
     *     email_error: string|null,
     *     attachments: list<array{id: int, original_name: string, mime_type: string|null, size: int, url: string}>
     * }
     */
    public static function from(TicketResponse $response, Ticket $ticket, ?ProfanityFilter $filter = null, bool $includeOriginal = false): array
    {
        $response->loadMissing(['user', 'attachments', 'socialDelivery']);

        $isSystem = (bool) $response->is_system;
        $isReporter = $isSystem || $response->user_id === null || $response->type === 'balasan_pelapor';
        $userName = $isSystem
            ? 'Sistem'
            : ($isReporter
                ? ($ticket->reporter_name ? $ticket->reporter_name.' (Pelapor)' : 'Pelapor')
                : ($response->user?->name ?? '-'));

        $statusValue = $response->email_status instanceof EmailStatus
            ? $response->email_status->value
            : $response->email_status;

        $message = $response->message;
        $masked = $filter ? $filter->censor($message) : $message;
        $hasProfanity = $filter ? $filter->contains($message) : false;

        $socialDelivery = $response->socialDelivery;
        $socialStatus = $socialDelivery?->status instanceof SocialReplyStatus
            ? $socialDelivery->status->value
            : $socialDelivery?->status;

        $result = [
            'id' => $response->id,
            'user_name' => $userName,
            'is_reporter' => $isReporter,
            'is_system' => (bool) $response->is_system,
            'type' => $response->type,
            'message' => $masked,
            'has_profanity' => $hasProfanity,
            'sent_at' => $response->sent_at?->toIso8601String(),
            'created_at' => $response->created_at->toIso8601String(),
            'email_status' => $isReporter ? null : $statusValue,
            'email_sent_at' => $isReporter ? null : $response->email_sent_at?->toIso8601String(),
            'email_failed_at' => $isReporter ? null : $response->email_failed_at?->toIso8601String(),
            'email_error' => $isReporter ? null : $response->email_error,
            'social_delivery' => (! $isReporter && $socialDelivery !== null) ? [
                'id' => $socialDelivery->id,
                'platform' => $socialDelivery->platform,
                'status' => $socialStatus,
                'platform_reply_id' => $socialDelivery->platform_reply_id,
                'last_error_code' => $socialDelivery->last_error_code,
                'last_error_message' => $socialDelivery->last_error_message,
                'sent_at' => $socialDelivery->sent_at?->toIso8601String(),
                'attempts' => (int) $socialDelivery->attempts,
            ] : null,
            'attachments' => $response->attachments->map(fn ($attachment) => [
                'id' => $attachment->id,
                'original_name' => $attachment->original_name,
                'mime_type' => $attachment->mime_type,
                'size' => $attachment->size,
                'url' => Storage::url($attachment->path),
            ])->values()->all(),
        ];

        if ($includeOriginal && $filter) {
            $result['message_original'] = $message;
        }

        return $result;
    }
}
