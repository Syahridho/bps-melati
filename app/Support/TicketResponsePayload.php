<?php

namespace App\Support;

use App\Enums\EmailStatus;
use App\Enums\SocialReplyStatus;
use App\Models\SocialReplyDelivery;
use App\Models\Ticket;
use App\Models\TicketResponse;
use App\Services\Social\DeliveryStatus;
use App\Services\Social\ReplyChannelResolver;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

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
    /**
     * Satu pintu pemetaan status pengiriman untuk filter Riwayat Tanggapan:
     * - 'pending' = belum terkirim ke pelapor (internal belum dikirim, menunggu, sending, macet, gagal, email pending/failed/bounced)
     * - 'sent'    = sudah terkirim/tersampaikan (sent, skipped, balasan_pelapor, sistem, instagram_direct, internal sudah dikirim)
     */
    public static function deliveryState(TicketResponse $response): string
    {
        $response->loadMissing(['socialDelivery', 'deliveredResponse']);

        if ((bool) $response->is_system || $response->source === 'instagram_direct') {
            return 'sent';
        }

        if ((bool) $response->is_internal) {
            return $response->deliveredResponse === null ? 'pending' : 'sent';
        }

        if ($response->type === 'balasan_pelapor' || $response->user_id === null) {
            return 'sent';
        }

        if ($response->socialDelivery !== null) {
            $socialStatus = DeliveryStatus::value($response->socialDelivery);
            $dmStatus = $response->socialDelivery->dm_status?->value;
            $pendingStates = ['pending', 'sending', 'stuck', 'failed'];

            $commentPending = ($response->socialDelivery->reply_channel ?? 'comment') !== 'dm'
                && in_array($socialStatus, $pendingStates, true);
            $dmPending = $dmStatus !== null && in_array($dmStatus, $pendingStates, true);

            return ($commentPending || $dmPending) ? 'pending' : 'sent';
        }

        $emailStatus = $response->email_status instanceof EmailStatus
            ? $response->email_status->value
            : $response->email_status;

        return in_array($emailStatus, ['pending', 'failed', 'bounced'], true) ? 'pending' : 'sent';
    }

    public static function from(TicketResponse $response, Ticket $ticket, ?ProfanityFilter $filter = null, bool $includeOriginal = false): array
    {
        $response->loadMissing(['user', 'attachments', 'socialDelivery', 'deliveredResponse.user', 'deliveredResponse.socialDelivery', 'replyTo.user', 'replyToTicket', 'ticket']);

        $isSystem = (bool) $response->is_system;
        $isInternal = (bool) $response->is_internal;
        $isInstagramDirect = $response->source === 'instagram_direct';
        $isPlatformDirect = in_array($response->source, [
            'instagram_direct',
            'facebook_direct',
            'youtube_direct',
            'instagram_dm_direct',
            'facebook_dm_direct',
        ], true);
        $isReporter = ! $isPlatformDirect && ($isSystem || $response->user_id === null || $response->type === 'balasan_pelapor');
        $hideDeliveryStatus = $isReporter || $isInternal || $isPlatformDirect;
        $igHandle = $response->ig_username
            ? ($isInstagramDirect ? '@'.ltrim($response->ig_username, '@') : $response->ig_username)
            : ($ticket->channel?->name ?? 'Akun Resmi');
        $rootReporterHandle = ltrim(mb_strtolower((string) ($ticket->instagramUsername() ?? '')), '@');
        $responseHandle = ltrim(mb_strtolower((string) ($response->ig_username ?? '')), '@');
        $isOtherParty = $isReporter
            && ! $isSystem
            && $ticket->socialPlatform() === 'instagram'
            && $responseHandle !== ''
            && $rootReporterHandle !== ''
            && $responseHandle !== $rootReporterHandle;

        $userName = $isSystem
            ? 'Sistem'
            : ($isPlatformDirect
                ? $igHandle
                : ($isReporter
                    ? ($response->ig_username
                        ? '@'.ltrim($response->ig_username, '@').($isOtherParty ? '' : ' (Pelapor)')
                        : ($ticket->reporter_name ? $ticket->reporter_name.' (Pelapor)' : 'Pelapor'))
                    : ($response->user?->name ?? '-')));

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

        $replyTo = null;
        if ($response->replyTo !== null) {
            $quoted = $response->replyTo;
            $quotedAuthor = $quoted->is_system
                ? 'Sistem'
                : ($quoted->ig_username
                    ? '@'.ltrim($quoted->ig_username, '@')
                    : ($quoted->source === 'instagram_direct'
                        ? 'Instagram'
                        : ($quoted->user?->name ?? ($ticket->reporter_name ?: 'Pelapor'))));
            $replyTo = [
                'kind' => 'response',
                'id' => $quoted->id,
                'author_name' => $quotedAuthor,
                'excerpt' => Str::limit(trim((string) ($filter ? $filter->censor($quoted->message) : $quoted->message)), 120),
                'anchor_id' => 'timeline-response-'.$quoted->id,
            ];
        } elseif ($response->replyToTicket !== null) {
            $quotedTicket = $response->replyToTicket;
            $quotedAuthor = $quotedTicket->instagramUsername() !== null
                ? '@'.$quotedTicket->instagramUsername()
                : ($quotedTicket->reporter_name ?: 'Pelapor');
            $replyTo = [
                'kind' => 'ticket',
                'id' => $quotedTicket->id,
                'author_name' => $quotedAuthor,
                'excerpt' => Str::limit(trim((string) ($filter ? $filter->censor((string) $quotedTicket->content) : $quotedTicket->content)), 120),
                'anchor_id' => 'timeline-ig-'.$quotedTicket->id,
            ];
        }

        $targetTicket = null;
        $targetUsername = null;
        if ($ticket->socialPlatform() === 'instagram' && ! $isInternal && ! $isSystem) {
            if (preg_match('/^@([A-Za-z0-9_.]+)/', trim((string) $response->message), $m) === 1) {
                $mentionedHandle = ltrim(mb_strtolower($m[1]), '@');
                $currentReporterHandle = ltrim(mb_strtolower((string) ($ticket->instagramUsername() ?? '')), '@');
                if ($mentionedHandle !== $currentReporterHandle) {
                    $targetTicket = Ticket::query()
                        ->where('source_app', 'social_instagram')
                        ->where(function ($q) use ($ticket): void {
                            if ($ticket->instagram_thread_id !== null) {
                                $q->where('instagram_thread_id', $ticket->instagram_thread_id);
                            } elseif ($ticket->instagramRootId() !== null) {
                                $q->where('ig_root_comment_id', $ticket->instagramRootId())
                                    ->orWhere('ig_comment_id', $ticket->instagramRootId());
                            }
                        })
                        ->whereRaw('LOWER(ig_username) = ?', [$mentionedHandle])
                        ->first();
                    $targetUsername = $targetTicket?->instagramUsername() ?? $m[1];
                }
            } elseif ($response->ticket_id !== $ticket->id && $response->ticket !== null) {
                $targetTicket = $response->ticket;
                $targetUsername = $targetTicket->instagramUsername();
            }
        }

        $replyTargetUsername = null;
        if (! $isReporter && ! $isInternal && ! $isSystem) {
            $rawTarget = $response->target_username
                ?? ($response->replyTo?->user_id === null ? $response->replyTo?->ig_username : null)
                ?? $response->replyToTicket?->instagramUsername()
                ?? $socialDelivery?->tag_username;
            if (is_string($rawTarget) && trim($rawTarget) !== '') {
                $replyTargetUsername = ltrim(trim($rawTarget), '@');
            }
        }

        $routePrefix = auth()->user()?->isAdmin() ? 'dashboard.admin' : 'dashboard.operator';

        $result = [
            'id' => $response->id,
            'ticket_id' => $response->ticket_id,
            'is_other_ticket' => $targetTicket !== null || ($response->ticket_id !== $ticket->id && $targetUsername !== null),
            'target_username' => $targetUsername,
            'reply_target_username' => $replyTargetUsername,
            'target_ticket_number' => $targetTicket?->ticket_number,
            'target_ticket_url' => $targetTicket !== null
                ? route("{$routePrefix}.incoming-reports.show", ['ticketNumber' => $targetTicket->ticket_number])
                : null,
            'user_name' => $userName,
            'is_reporter' => $isReporter,
            'is_other_party' => $isOtherParty,
            'ig_username' => $response->ig_username,
            'ig_comment_id' => $response->ig_comment_id,
            'dm_already_sent' => ($isReporter && $ticket->socialPlatform() === 'instagram' && filled($response->ig_comment_id))
                ? SocialReplyDelivery::query()
                    ->where('platform', 'instagram')
                    ->where('target_external_id', (string) $response->ig_comment_id)
                    ->where(function ($q): void {
                        $q->where('dm_status', SocialReplyStatus::Sent->value)
                            ->orWhereNotNull('dm_message_id');
                    })
                    ->exists()
                : false,
            'is_system' => $isSystem,
            'is_internal' => $isInternal,
            'source' => $response->source,
            'channel_type' => $response->channel_type,
            'is_echo' => (bool) $response->is_echo,
            'reply_channels' => ($includeOriginal && $isReporter && $ticket->socialPlatform() !== null)
                ? app(ReplyChannelResolver::class)->resolve($ticket, null, $response)
                : null,
            'is_from_ig_direct' => $isInstagramDirect,
            'ig_deleted_at' => $response->ig_deleted_at?->toIso8601String(),
            'source_response_id' => $response->source_response_id,
            'resent_via_comment' => ! $isInternal
                && $response->socialDelivery?->dm_status === SocialReplyStatus::Failed
                && $response->deliveredResponse !== null,
            'reply_to_id' => $response->reply_to_id,
            'reply_to_ticket_id' => $response->reply_to_ticket_id,
            'reply_to' => $replyTo,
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
            'delivery_state' => self::deliveryState($response),
            'social_delivery' => (! $hideDeliveryStatus && $socialDelivery !== null) ? [
                'id' => $socialDelivery->id,
                'platform' => $socialDelivery->platform,
                'reply_channel' => $socialDelivery->reply_channel ?? 'comment',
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
                'tag_requested' => (bool) $socialDelivery->tag_requested,
                'tag_mode' => $socialDelivery->tag_mode,
                'tag_error_code' => $socialDelivery->tag_error_code,
                'tag_error_message' => $socialDelivery->tag_error_message,
                'dm_status' => $socialDelivery->dm_status?->value,
                'dm_message_id' => $socialDelivery->dm_message_id,
                'dm_error_code' => $socialDelivery->dm_error_code,
                'dm_error_subcode' => $socialDelivery->dm_error_subcode,
                'dm_error_message' => $socialDelivery->dm_error_message,
                'dm_sent_at' => $socialDelivery->dm_sent_at?->toIso8601String(),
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
