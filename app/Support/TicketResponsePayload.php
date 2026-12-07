<?php

namespace App\Support;

use App\Enums\EmailStatus;
use App\Models\Ticket;
use App\Models\TicketResponse;
use App\Services\Social\DeliveryStatus;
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
        $response->loadMissing(['user', 'attachments', 'socialDelivery', 'deliveredResponse.user', 'deliveredResponse.socialDelivery']);

        $isSystem = (bool) $response->is_system;
        $isInternal = (bool) $response->is_internal;
        $isReporter = $isSystem || $response->user_id === null || $response->type === 'balasan_pelapor';
        $hideDeliveryStatus = $isReporter || $isInternal;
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
        $socialStatus = DeliveryStatus::value($socialDelivery);

        $deliveredResponse = $isInternal ? $response->deliveredResponse : null;
        $deliveredSocial = $deliveredResponse?->socialDelivery;
        $deliveredStatus = $deliveredSocial !== null
            ? DeliveryStatus::value($deliveredSocial)
            : ($deliveredResponse?->email_status instanceof EmailStatus
                ? $deliveredResponse->email_status->value
                : $deliveredResponse?->email_status);

        $result = [
            'id' => $response->id,
            'user_name' => $userName,
            'is_reporter' => $isReporter,
            'is_system' => $isSystem,
            'is_internal' => $isInternal,
            'source_response_id' => $response->source_response_id,
            'delivered_at' => $isInternal
                ? ($response->deliveredResponse?->sent_at?->toIso8601String() ?? $response->deliveredResponse?->created_at?->toIso8601String())
                : null,
            'delivered_by' => $isInternal ? $response->deliveredResponse?->user?->name : null,
            // Catatan internal berisi teks sistem/tempelan berulang: jangan
            // dijadikan nilai awal dialog "Kirim ke pelapor?".
            'source_flagged' => $isInternal
                ? SystemUiTextDetector::isFlaggedForDelivery($message, $ticket)
                : false,
            'delivered_response' => $deliveredResponse !== null ? [
                'id' => $deliveredResponse->id,
                'status' => $deliveredStatus,
                'platform' => $deliveredSocial?->platform,
                'sent_at' => $deliveredResponse->sent_at?->toIso8601String(),
                'error' => $deliveredSocial?->last_error_message,
            ] : null,
            'type' => $response->type,
            'message' => $masked,
            'has_profanity' => $hasProfanity,
            'sent_at' => $response->sent_at?->toIso8601String(),
            'created_at' => $response->created_at->toIso8601String(),
            'email_status' => $hideDeliveryStatus ? null : $statusValue,
            'email_sent_at' => $hideDeliveryStatus ? null : $response->email_sent_at?->toIso8601String(),
            'email_failed_at' => $hideDeliveryStatus ? null : $response->email_failed_at?->toIso8601String(),
            'email_error' => $hideDeliveryStatus ? null : $response->email_error,
            'social_delivery' => (! $hideDeliveryStatus && $socialDelivery !== null) ? [
                'id' => $socialDelivery->id,
                'platform' => $socialDelivery->platform,
                'status' => $socialStatus,
                'platform_reply_id' => $socialDelivery->platform_reply_id,
                'external_url' => ($socialDelivery->platform === 'youtube' && filled($socialDelivery->platform_reply_id) && filled($ticket->external_parent_id))
                    ? "https://www.youtube.com/watch?v={$ticket->external_parent_id}&lc={$socialDelivery->platform_reply_id}"
                    : null,
                'last_error_code' => $socialDelivery->last_error_code,
                'last_error_message' => $socialDelivery->last_error_message,
                'sent_at' => $socialDelivery->sent_at?->toIso8601String(),
                'queued_at' => $socialDelivery->queued_at?->toIso8601String(),
                'last_attempt_at' => $socialDelivery->last_attempt_at?->toIso8601String(),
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
