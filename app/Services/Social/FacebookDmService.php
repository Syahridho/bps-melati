<?php

namespace App\Services\Social;

use App\Enums\CommentSkipReason;
use App\Enums\EmailStatus;
use App\Enums\UserRole;
use App\Events\InboxUpdated;
use App\Events\TicketCreated;
use App\Events\TicketUpdated;
use App\Models\Channel;
use App\Models\CommentImportRun;
use App\Models\SocialReplyDelivery;
use App\Models\Ticket;
use App\Models\TicketResponse;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\NewReportNotificationService;
use App\Services\TicketAssignmentService;
use App\Services\TicketCacheInvalidator;
use App\Services\TicketNumberGenerator;
use App\Support\SafeBroadcast;
use App\Support\WibDate;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class FacebookDmService
{
    public function __construct(
        private readonly TicketAssignmentService $assignmentService,
        private readonly NewReportNotificationService $notifier,
        private readonly RuleRepository $ruleRepository,
        private readonly CommentClassifier $classifier,
        private readonly ResolveFacebookDmTicket $ticketResolver,
    ) {}

    /**
     * Proses satu event DM Facebook Messenger (dari webhook maupun polling conversations).
     *
     * @param  array<string, mixed>  $event
     * @return array{
     *     status: 'created'|'appended'|'reopened'|'echo'|'skipped'|'duplicate',
     *     ticket_id: int|null,
     *     classification: string|null,
     *     skip_reason: CommentSkipReason|null,
     *     reason: string|null
     * }
     */
    public function ingest(array $event, ?int $importRunId = null, bool $isBackfill = false): array
    {
        $parsed = $this->normalizeEvent($event);
        if ($parsed === null) {
            return [
                'status' => 'skipped',
                'ticket_id' => null,
                'classification' => null,
                'skip_reason' => CommentSkipReason::IgnoredOnly,
                'reason' => 'non_message_or_empty',
            ];
        }

        $mid = $parsed['mid'];
        if ($this->isAlreadyIngested($mid)) {
            return [
                'status' => 'duplicate',
                'ticket_id' => null,
                'classification' => null,
                'skip_reason' => CommentSkipReason::Duplicate,
                'reason' => 'already_ingested',
            ];
        }

        if ($parsed['is_echo']) {
            return $this->handleEcho($parsed, $isBackfill);
        }

        $psid = $parsed['sender_id'];
        if ($psid === '') {
            return [
                'status' => 'skipped',
                'ticket_id' => null,
                'classification' => null,
                'skip_reason' => CommentSkipReason::Unclassified,
                'reason' => 'missing_sender',
            ];
        }

        $channel = CommentImportRun::resolveChannelFor('facebook_dm', true);
        if ($channel === null) {
            Log::warning('[FB-DM-SYNC] Channel sosial Facebook (sosial-media-facebook) tidak ditemukan atau tidak aktif.');

            return [
                'status' => 'skipped',
                'ticket_id' => null,
                'classification' => null,
                'skip_reason' => CommentSkipReason::Unclassified,
                'reason' => 'missing_channel',
            ];
        }

        $display = $this->resolveDisplayName($psid, $parsed['sender_name_hint']);
        $lock = Cache::lock("fb-dm:sender:{$psid}", 15);

        return $lock->block(10, function () use ($parsed, $psid, $display, $channel, $importRunId, $isBackfill): array {
            if ($this->isAlreadyIngested($parsed['mid'])) {
                return [
                    'status' => 'duplicate',
                    'ticket_id' => null,
                    'classification' => null,
                    'skip_reason' => CommentSkipReason::Duplicate,
                    'reason' => 'already_ingested',
                ];
            }

            $resolution = DB::transaction(fn (): array => $this->ticketResolver->resolve(
                $channel,
                $psid,
                $parsed['occurred_at'],
                $parsed['mid'],
            ), 3);

            if ($resolution['action'] === 'append' && $resolution['target'] instanceof Ticket) {
                return $this->appendToExistingTicket($resolution['target'], $parsed, $display, $isBackfill);
            }

            return $this->createNewDmTicket(
                $channel,
                $parsed,
                $display,
                $importRunId,
                $isBackfill,
                $resolution['parent_ticket'],
                $resolution['reason_label'],
            );
        });
    }

    /**
     * @param  array<string, mixed>  $event
     * @return array{
     *     mid: string,
     *     sender_id: string,
     *     recipient_id: string,
     *     sender_name_hint: string|null,
     *     is_echo: bool,
     *     text: string,
     *     attachments: list<array{type: string, url: string|null, name: string|null}>,
     *     occurred_at: Carbon
     * }|null
     */
    private function normalizeEvent(array $event): ?array
    {
        $message = is_array($event['message'] ?? null) ? $event['message'] : [];
        $mid = trim((string) ($message['mid'] ?? $event['mid'] ?? $event['id'] ?? ''));
        if ($mid === '') {
            return null;
        }

        $sender = is_array($event['sender'] ?? null) ? $event['sender'] : (is_array($event['from'] ?? null) ? $event['from'] : []);
        $recipient = is_array($event['recipient'] ?? null) ? $event['recipient'] : [];
        if ($recipient === [] && is_array($event['to']['data'][0] ?? null)) {
            $recipient = $event['to']['data'][0];
        }

        $senderId = trim((string) ($sender['id'] ?? ''));
        $recipientId = trim((string) ($recipient['id'] ?? ''));
        $ownPageId = trim((string) config('services.meta.page_id', ''));

        $senderNameHint = isset($sender['name']) ? trim((string) $sender['name']) : null;
        if ($senderNameHint === '') {
            $senderNameHint = null;
        }

        $isEcho = (bool) ($message['is_echo'] ?? $event['is_echo'] ?? false)
            || ($ownPageId !== '' && $senderId === $ownPageId);

        $rawText = is_array($event['message'] ?? null)
            ? ($message['text'] ?? '')
            : ($event['text'] ?? $event['message'] ?? '');
        $text = trim((string) $rawText);

        $rawAttachments = $message['attachments']
            ?? ($event['attachments']['data'] ?? $event['attachments'] ?? []);
        $attachments = $this->normalizeAttachments(is_array($rawAttachments) ? $rawAttachments : []);

        if ($text === '' && $attachments === []) {
            return null;
        }

        if ($text === '' && $attachments !== []) {
            $text = '[Lampiran]';
        }

        $occurredAt = $this->parseTimestamp($event['timestamp'] ?? $event['created_time'] ?? null);

        return [
            'mid' => $mid,
            'sender_id' => $senderId,
            'recipient_id' => $recipientId,
            'sender_name_hint' => $senderNameHint,
            'is_echo' => $isEcho,
            'text' => $text,
            'attachments' => $attachments,
            'occurred_at' => $occurredAt,
        ];
    }

    /**
     * @param  array<int|string, mixed>  $rawAttachments
     * @return list<array{type: string, url: string|null, name: string|null}>
     */
    private function normalizeAttachments(array $rawAttachments): array
    {
        $items = [];
        foreach ($rawAttachments as $att) {
            if (! is_array($att)) {
                continue;
            }
            $type = trim((string) ($att['type'] ?? $att['mime_type'] ?? 'file'));
            $payload = is_array($att['payload'] ?? null) ? $att['payload'] : [];
            $url = $payload['url']
                ?? $att['image_data']['url']
                ?? $att['video_data']['url']
                ?? $att['file_url']
                ?? $att['url']
                ?? null;
            $name = $att['name'] ?? null;

            $items[] = [
                'type' => $type !== '' ? $type : 'file',
                'url' => is_string($url) && $url !== '' ? $url : null,
                'name' => is_string($name) && $name !== '' ? $name : null,
            ];
        }

        return $items;
    }

    private function parseTimestamp(mixed $raw): Carbon
    {
        $tz = (string) config('app.timezone', 'Asia/Jakarta');

        if (is_int($raw) || (is_string($raw) && ctype_digit($raw))) {
            $num = (int) $raw;
            if ($num > 1_000_000_000_000) {
                return Carbon::createFromTimestampMsUTC($num)->setTimezone($tz);
            }
            if ($num > 0) {
                return Carbon::createFromTimestampUTC($num)->setTimezone($tz);
            }
        }

        if (is_string($raw) && trim($raw) !== '') {
            return WibDate::parse($raw);
        }

        return now($tz);
    }

    private function resolveDisplayName(string $psid, ?string $nameHint): string
    {
        if ($nameHint !== null && $nameHint !== '') {
            return $nameHint;
        }

        $lastFour = mb_strlen($psid) >= 4 ? mb_substr($psid, -4) : $psid;

        return "Pengguna Facebook (…{$lastFour})";
    }

    private function isAlreadyIngested(string $mid): bool
    {
        return TicketResponse::query()->where('external_message_id', $mid)->exists()
            || Ticket::withTrashed()->where('external_id', $mid)->exists();
    }

    /**
     * @param  array<string, mixed>  $parsed
     * @return array{
     *     status: 'echo'|'duplicate',
     *     ticket_id: int|null,
     *     classification: null,
     *     skip_reason: CommentSkipReason|null,
     *     reason: string|null
     * }
     */
    private function handleEcho(array $parsed, bool $isBackfill): array
    {
        $mid = $parsed['mid'];

        if (SocialReplyDelivery::query()->where('dm_message_id', $mid)->exists()) {
            return [
                'status' => 'echo',
                'ticket_id' => null,
                'classification' => null,
                'skip_reason' => CommentSkipReason::OwnReply,
                'reason' => 'sent_from_melati',
            ];
        }

        $counterpartPsid = $parsed['recipient_id'];
        $channel = CommentImportRun::resolveChannelFor('facebook_dm', true);

        $ticket = ($channel !== null && $counterpartPsid !== '')
            ? Ticket::query()
                ->where('channel_id', $channel->id)
                ->where('source_app', 'social_facebook')
                ->where('channel_type', 'dm')
                ->where('psid', $counterpartPsid)
                ->latest('id')
                ->first()
            : null;

        if ($ticket === null) {
            return [
                'status' => 'echo',
                'ticket_id' => null,
                'classification' => null,
                'skip_reason' => CommentSkipReason::OwnAccount,
                'reason' => 'echo_without_ticket',
            ];
        }

        try {
            $resp = TicketResponse::create([
                'ticket_id' => $ticket->id,
                'user_id' => null,
                'type' => 'respon_substantif',
                'is_internal' => false,
                'is_system' => false,
                'is_echo' => true,
                'message' => $parsed['text'],
                'dm_attachments' => $parsed['attachments'] !== [] ? $parsed['attachments'] : null,
                'external_message_id' => $mid,
                'source' => 'facebook_dm_direct',
                'channel_type' => 'dm',
                'email_status' => EmailStatus::Skipped,
                'sent_at' => $parsed['occurred_at'],
            ]);

            $resp->forceFill([
                'created_at' => $parsed['occurred_at'],
                'updated_at' => $parsed['occurred_at'],
            ])->saveQuietly();
        } catch (QueryException $e) {
            if ($this->isUniqueViolation($e)) {
                return [
                    'status' => 'duplicate',
                    'ticket_id' => $ticket->id,
                    'classification' => null,
                    'skip_reason' => CommentSkipReason::Duplicate,
                    'reason' => 'already_ingested',
                ];
            }

            throw $e;
        }

        if (! $isBackfill) {
            SafeBroadcast::send('TicketUpdated', fn () => TicketUpdated::dispatch($ticket, $resp), [
                'ticket_id' => $ticket->id,
                'ticket_number' => $ticket->ticket_number,
                'response_id' => $resp->id,
            ]);
        }

        return [
            'status' => 'echo',
            'ticket_id' => $ticket->id,
            'classification' => null,
            'skip_reason' => CommentSkipReason::OwnReply,
            'reason' => 'echo_from_facebook_direct',
        ];
    }

    /**
     * @param  array<string, mixed>  $parsed
     * @return array<string, mixed>
     */
    private function appendToExistingTicket(Ticket $ticket, array $parsed, string $display, bool $isBackfill): array
    {
        $response = DB::transaction(function () use ($ticket, $parsed, $isBackfill): ?TicketResponse {
            $locked = Ticket::query()->whereKey($ticket->id)->lockForUpdate()->first();
            if ($locked === null) {
                return null;
            }

            try {
                $resp = TicketResponse::create([
                    'ticket_id' => $locked->id,
                    'user_id' => null,
                    'type' => 'balasan_pelapor',
                    'is_internal' => false,
                    'is_system' => false,
                    'is_echo' => false,
                    'message' => $parsed['text'],
                    'dm_attachments' => $parsed['attachments'] !== [] ? $parsed['attachments'] : null,
                    'external_message_id' => $parsed['mid'],
                    'source' => 'facebook_dm',
                    'channel_type' => 'dm',
                    'email_status' => EmailStatus::Skipped,
                    'sent_at' => $parsed['occurred_at'],
                ]);

                $resp->forceFill([
                    'created_at' => $parsed['occurred_at'],
                    'updated_at' => $parsed['occurred_at'],
                ])->saveQuietly();
            } catch (QueryException $e) {
                if ($this->isUniqueViolation($e)) {
                    return null;
                }

                throw $e;
            }

            $updates = [];
            if ($locked->last_inbound_dm_at === null || $locked->last_inbound_dm_at->lt($parsed['occurred_at'])) {
                $updates['last_inbound_dm_at'] = $parsed['occurred_at'];
                $updates['dm_window_expires_at'] = Ticket::computeDmWindowExpiresAt($parsed['occurred_at']);
            }
            if (! $isBackfill) {
                $updates['is_read'] = false;
                if (blank($locked->psid)) {
                    $updates['psid'] = $parsed['sender_id'];
                }
            }
            if ($updates !== []) {
                $locked->update($updates);
                if (! $isBackfill) {
                    $locked->touch();
                }
            }

            return $resp;
        }, 3);

        if ($response === null) {
            return [
                'status' => 'duplicate',
                'ticket_id' => $ticket->id,
                'classification' => null,
                'skip_reason' => CommentSkipReason::Duplicate,
                'reason' => 'already_ingested',
            ];
        }

        $fresh = $ticket->fresh() ?? $ticket;

        if (! $isBackfill) {
            app(TicketCacheInvalidator::class)->invalidateTicket($fresh);
            $this->notifyDmAppended($fresh, $display, $parsed['text']);
            $context = [
                'ticket_id' => $fresh->id,
                'ticket_number' => $fresh->ticket_number,
                'response_id' => $response->id,
            ];
            SafeBroadcast::send('TicketUpdated', fn () => TicketUpdated::dispatch($fresh, $response), $context);
            SafeBroadcast::send('InboxUpdated', fn () => InboxUpdated::dispatch($fresh, $display), $context);
        }

        return [
            'status' => 'appended',
            'ticket_id' => $fresh->id,
            'classification' => null,
            'skip_reason' => null,
            'reason' => 'appended_to_ticket',
        ];
    }

    /**
     * @param  array<string, mixed>  $parsed
     * @return array<string, mixed>
     */
    private function createNewDmTicket(
        Channel $channel,
        array $parsed,
        string $display,
        ?int $importRunId,
        bool $isBackfill,
        ?Ticket $parentTicket = null,
        ?string $creationReasonLabel = null,
    ): array {
        $rules = $this->ruleRepository->rules();
        $classification = null;

        if ($parsed['text'] === '[Lampiran]' && $parsed['attachments'] !== []) {
            $classification = $parentTicket?->classification
                ?? (string) config('services.social_import.default_classification', 'permintaan_informasi');
        } else {
            $result = $this->classifier->classify($parsed['text'], $rules);
            $classification = $result['jenis'] ?? null;

            if ($classification === null && $parentTicket !== null) {
                $classification = $parentTicket->classification
                    ?: (string) config('services.social_import.default_classification', 'permintaan_informasi');
            }

            if ($classification === null) {
                return [
                    'status' => 'skipped',
                    'ticket_id' => null,
                    'classification' => null,
                    'skip_reason' => $this->mapSkipReason((string) ($result['alasan'] ?? ''), $parsed['text'], $rules),
                    'reason' => (string) ($result['alasan'] ?? 'unclassified'),
                ];
            }
        }

        $period = $parsed['occurred_at']->format('Y-m');
        $generated = app(TicketNumberGenerator::class)->generate($classification, $period);

        try {
            $ticket = $this->assignmentService->createTicket([
                'ticket_number' => $generated['ticket_number'],
                'period' => $period,
                'sequence' => $generated['sequence'],
                'classification' => $classification,
                'title' => Str::limit($parsed['text'], 100),
                'service_type' => null,
                'satuan_tugas' => null,
                'channel_id' => $channel->id,
                'reporter_name' => $display,
                'reporter_email' => null,
                'reporter_wa' => null,
                'content' => $parsed['text'],
                'access_code' => Str::random(32),
                'status' => 'baru',
                'is_read' => false,
                'source_app' => 'social_facebook',
                'channel_type' => 'dm',
                'parent_ticket_id' => $parentTicket?->id,
                'is_backfill' => $isBackfill,
                'import_run_id' => $importRunId,
                'created_by' => null,
                'external_id' => $parsed['mid'],
                'external_occurred_at' => $parsed['occurred_at'],
                'last_inbound_dm_at' => $parsed['occurred_at'],
                'dm_window_expires_at' => Ticket::computeDmWindowExpiresAt($parsed['occurred_at']),
                'external_author_handle' => $parsed['sender_id'],
                'psid' => $parsed['sender_id'],
            ], 'Ditugaskan otomatis (Facebook DM)');
        } catch (QueryException $e) {
            if ($this->isUniqueViolation($e)) {
                return [
                    'status' => 'duplicate',
                    'ticket_id' => null,
                    'classification' => null,
                    'skip_reason' => CommentSkipReason::Duplicate,
                    'reason' => 'already_ingested',
                ];
            }

            throw $e;
        }

        if ($isBackfill) {
            $ticket->forceFill([
                'created_at' => $parsed['occurred_at'],
                'updated_at' => $parsed['occurred_at'],
            ])->saveQuietly();
        } else {
            app(TicketCacheInvalidator::class)->invalidateTicket($ticket);
            SafeBroadcast::send('TicketCreated', fn () => TicketCreated::dispatch($ticket), [
                'ticket_id' => $ticket->id,
                'ticket_number' => $ticket->ticket_number,
            ]);
            $this->notifier->notifyBatch('Facebook DM', [$ticket]);
        }

        if ($parentTicket !== null) {
            $reasonSuffix = filled($creationReasonLabel) ? " ({$creationReasonLabel})" : '';
            $systemNote = TicketResponse::create([
                'ticket_id' => $parentTicket->id,
                'user_id' => null,
                'type' => 'sistem',
                'is_internal' => false,
                'is_system' => true,
                'message' => "Pelapor mengirim DM baru. Dilanjutkan di tiket {$ticket->ticket_number}{$reasonSuffix}.",
                'sent_at' => $parsed['occurred_at'],
            ]);

            if (filled($creationReasonLabel)) {
                TicketResponse::create([
                    'ticket_id' => $ticket->id,
                    'user_id' => null,
                    'type' => 'sistem',
                    'is_internal' => false,
                    'is_system' => true,
                    'message' => "{$creationReasonLabel}.",
                    'sent_at' => $parsed['occurred_at'],
                ]);
            }

            if (! $isBackfill) {
                app(TicketCacheInvalidator::class)->invalidateTicket($parentTicket);
                SafeBroadcast::send('TicketUpdated', fn () => TicketUpdated::dispatch($parentTicket, $systemNote), [
                    'ticket_id' => $parentTicket->id,
                    'ticket_number' => $parentTicket->ticket_number,
                    'response_id' => $systemNote->id,
                ]);
            }
        }

        AuditLogger::log(
            eventType: 'social_import.facebook_dm_ticket_created',
            category: 'ticket',
            actor: null,
            ticket: $ticket,
            meta: [
                'platform' => 'facebook_dm',
                'mid' => $parsed['mid'],
                'psid' => $parsed['sender_id'],
            ],
        );

        return [
            'status' => 'created',
            'ticket_id' => $ticket->id,
            'classification' => $classification,
            'skip_reason' => null,
            'reason' => null,
        ];
    }

    /**
     * @param  array<string, mixed>  $rules
     */
    private function mapSkipReason(string $alasan, string $content, array $rules): CommentSkipReason
    {
        $trimmed = trim($content);
        if ($alasan === 'hanya sapaan/pujian' || $alasan === 'hanya emoji/angka/link') {
            return CommentSkipReason::IgnoredOnly;
        }
        if (mb_strlen($trimmed) < (int) ($rules['min_length'] ?? 10)) {
            return CommentSkipReason::TooShort;
        }
        $wordCount = count(preg_split('/\s+/u', $trimmed, -1, PREG_SPLIT_NO_EMPTY) ?: []);
        if ($wordCount < (int) ($rules['min_words'] ?? 3)) {
            return CommentSkipReason::TooFewWords;
        }

        return CommentSkipReason::Unclassified;
    }

    private function notifyDmAppended(Ticket $ticket, string $senderLabel, string $message): void
    {
        $recipients = User::query()
            ->where('is_active', true)
            ->where(function ($q) use ($ticket): void {
                $q->where('role', UserRole::Admin->value);
                if ($ticket->assigned_to !== null) {
                    $q->orWhere('id', $ticket->assigned_to);
                }
            })
            ->get();

        foreach ($recipients as $user) {
            $user->notifications()->create([
                'id' => Str::uuid()->toString(),
                'type' => 'App\\Notifications\\FacebookDmReceivedNotification',
                'data' => [
                    'title' => "DM Messenger baru pada {$ticket->ticket_number}",
                    'message' => "{$senderLabel}: ".Str::limit($message, 120),
                    'ticket_id' => $ticket->id,
                    'ticket_number' => $ticket->ticket_number,
                    'url' => route($user->isAdmin() ? 'dashboard.admin.incoming-reports.show' : 'dashboard.operator.incoming-reports.show', [
                        'ticketNumber' => $ticket->ticket_number,
                    ]),
                ],
            ]);
        }
    }

    private function isUniqueViolation(QueryException $e): bool
    {
        $sqlState = (string) ($e->errorInfo[0] ?? $e->getCode());

        return in_array($sqlState, ['23000', '23505', '19'], true);
    }
}
