<?php

namespace App\Services\Social;

use App\Enums\CommentSkipReason;
use App\Enums\EmailStatus;
use App\Enums\UserRole;
use App\Events\InboxUpdated;
use App\Events\TicketCreated;
use App\Events\TicketUpdated;
use App\Models\Channel;
use App\Models\SocialReplyDelivery;
use App\Models\Ticket;
use App\Models\TicketResponse;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\NewReportNotificationService;
use App\Services\TicketAssignmentService;
use App\Services\TicketCacheInvalidator;
use App\Services\TicketLifecycleService;
use App\Services\TicketNumberGenerator;
use App\Support\SafeBroadcast;
use App\Support\WibDate;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class InstagramDmService
{
    public function __construct(
        private readonly MetaTokenService $metaTokens,
        private readonly TicketAssignmentService $assignmentService,
        private readonly NewReportNotificationService $notifier,
        private readonly TicketLifecycleService $lifecycleService,
        private readonly RuleRepository $ruleRepository,
        private readonly CommentClassifier $classifier,
        private readonly ResolveInstagramDmTicket $ticketResolver,
    ) {}

    /**
     * Proses satu event DM Instagram (dari webhook maupun polling conversations).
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

        $senderIgsid = $parsed['sender_id'];
        if ($senderIgsid === '') {
            return [
                'status' => 'skipped',
                'ticket_id' => null,
                'classification' => null,
                'skip_reason' => CommentSkipReason::Unclassified,
                'reason' => 'missing_sender',
            ];
        }

        $channel = Channel::query()->where('slug', 'sosial-media-instagram')->first();
        if ($channel === null) {
            Log::warning('[IG-DM-WEBHOOK] Channel sosial-media-instagram tidak ditemukan.');

            return [
                'status' => 'skipped',
                'ticket_id' => null,
                'classification' => null,
                'skip_reason' => CommentSkipReason::Unclassified,
                'reason' => 'missing_channel',
            ];
        }

        $knownTicketByIgsid = $this->findRelatedTicketByIgsid($channel, $senderIgsid);
        $knownUsername = $knownTicketByIgsid?->instagramUsername();

        $profile = $this->resolveSenderProfile(
            $senderIgsid,
            $parsed['sender_username_hint'] ?? $knownUsername,
            $parsed['sender_name_hint'],
        );

        if (filled($profile['username'])) {
            $this->backfillSenderIdentity($channel, $senderIgsid, (string) $profile['username']);
        }

        $lock = Cache::lock("ig-dm:sender:{$senderIgsid}", 15);

        return $lock->block(10, function () use ($parsed, $profile, $channel, $importRunId, $isBackfill): array {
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
                $parsed['sender_id'],
                $profile['username'],
                $parsed['occurred_at'],
                $parsed['mid'],
            ), 3);

            if ($resolution['action'] === 'append' && $resolution['target'] instanceof Ticket) {
                return $this->appendToExistingTicket($resolution['target'], $parsed, $profile, $isBackfill);
            }

            return $this->createNewDmTicket(
                $channel,
                $parsed,
                $profile,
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
     *     sender_username_hint: string|null,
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

        $senderId = trim((string) ($sender['id'] ?? ''));
        $recipientId = trim((string) ($recipient['id'] ?? ''));

        $ownIgId = trim((string) config('services.meta.ig_user_id', ''));
        $ownPageId = trim((string) config('services.meta.page_id', ''));
        $ownUsername = ltrim(mb_strtolower(trim((string) config('services.meta.ig_username', ''))), '@');

        $senderUsernameHint = isset($sender['username']) ? ltrim(trim((string) $sender['username']), '@') : null;
        if ($senderUsernameHint === '') {
            $senderUsernameHint = null;
        }
        $senderNameHint = isset($sender['name']) ? trim((string) $sender['name']) : null;
        if ($senderNameHint === '') {
            $senderNameHint = null;
        }

        $isEcho = (bool) ($message['is_echo'] ?? $event['is_echo'] ?? false)
            || ($ownIgId !== '' && $senderId === $ownIgId)
            || ($ownPageId !== '' && $senderId === $ownPageId)
            || ($ownUsername !== '' && $senderUsernameHint !== null && mb_strtolower($senderUsernameHint) === $ownUsername);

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
            'sender_username_hint' => $senderUsernameHint,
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

        $counterpartIgsid = $parsed['recipient_id'];
        $channel = Channel::query()->where('slug', 'sosial-media-instagram')->first();

        $ticket = ($channel !== null && $counterpartIgsid !== '')
            ? $this->findRelatedTicket($channel, $counterpartIgsid, null)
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

        $ownUsername = ltrim(trim((string) config('services.meta.ig_username', 'bps_palas')), '@');

        try {
            $response = TicketResponse::create([
                'ticket_id' => $ticket->id,
                'user_id' => null,
                'type' => 'respon_substantif',
                'is_internal' => false,
                'is_system' => false,
                'is_echo' => true,
                'message' => $parsed['text'],
                'dm_attachments' => $parsed['attachments'] !== [] ? $parsed['attachments'] : null,
                'external_message_id' => $mid,
                'ig_username' => $ownUsername !== '' ? $ownUsername : 'akun_resmi',
                'sender_igsid' => $parsed['sender_id'] !== '' ? $parsed['sender_id'] : null,
                'source' => 'instagram_dm_direct',
                'channel_type' => 'dm',
                'email_status' => EmailStatus::Skipped,
                'sent_at' => $parsed['occurred_at'],
            ]);

            $response->forceFill([
                'created_at' => $parsed['occurred_at'],
                'updated_at' => $parsed['occurred_at'],
            ])->saveQuietly();

            if (! $isBackfill) {
                app(TicketCacheInvalidator::class)->invalidateTicket($ticket);
                SafeBroadcast::send('TicketUpdated', fn () => TicketUpdated::dispatch($ticket, $response), [
                    'ticket_id' => $ticket->id,
                    'ticket_number' => $ticket->ticket_number,
                    'response_id' => $response->id,
                ]);
            }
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

        return [
            'status' => 'echo',
            'ticket_id' => $ticket->id,
            'classification' => null,
            'skip_reason' => CommentSkipReason::OwnReply,
            'reason' => 'official_direct_dm',
        ];
    }

    /**
     * Ambil & cache profil pengirim dari Graph API (`GET /{igsid}?fields=name,username`).
     *
     * @return array{username: string|null, name: string|null, display: string}
     */
    public function resolveSenderProfile(string $igsid, ?string $usernameHint = null, ?string $nameHint = null): array
    {
        $cacheKey = "ig_dm:profile:{$igsid}";
        $cached = Cache::get($cacheKey);
        if (is_array($cached) && (filled($cached['username'] ?? null) || filled($cached['name'] ?? null))) {
            return $cached;
        }

        $username = $usernameHint;
        $name = $nameHint;
        $failedCacheKey = "ig_dm:profile_failed:{$igsid}";

        if ($username === null && ! Cache::get($failedCacheKey, false)) {
            $pageId = trim((string) config('services.meta.page_id', ''));
            $token = $this->metaTokens->resolvePageToken($pageId !== '' ? $pageId : null);
            $version = trim((string) config('services.meta.graph_version', 'v19.0'));

            if ($token !== null) {
                try {
                    $res = Http::withToken($token)
                        ->timeout(8)
                        ->get("https://graph.facebook.com/{$version}/{$igsid}", [
                            'fields' => 'name,username',
                        ]);

                    if ($res->successful()) {
                        $fetchedUser = ltrim(trim((string) $res->json('username', '')), '@');
                        $fetchedName = trim((string) $res->json('name', ''));
                        if ($fetchedUser !== '') {
                            $username = $fetchedUser;
                        }
                        if ($fetchedName !== '') {
                            $name = $fetchedName;
                        }
                    } else {
                        Cache::put($failedCacheKey, true, now()->addHours(24));
                        Log::info('[IG-DM-WEBHOOK] Profil pengirim tidak dapat diambil dari Graph API; memakai identitas fallback.', [
                            'igsid' => $igsid,
                            'status' => $res->status(),
                            'error_code' => $res->json('error.code'),
                        ]);
                    }
                } catch (\Throwable $e) {
                    Cache::put($failedCacheKey, true, now()->addHours(24));
                    Log::info('[IG-DM-WEBHOOK] Exception saat mengambil profil pengirim; memakai identitas fallback.', [
                        'igsid' => $igsid,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }

        $lastFour = mb_strlen($igsid) >= 4 ? mb_substr($igsid, -4) : $igsid;
        $display = $username !== null && $username !== ''
            ? '@'.$username
            : ($name !== null && $name !== '' ? $name : "Pengguna Instagram (…{$lastFour})");

        $profile = [
            'username' => $username,
            'name' => $name,
            'display' => $display,
        ];

        if ($username !== null || $name !== null) {
            Cache::put($cacheKey, $profile, now()->addHours(24));
        }

        return $profile;
    }

    private function findRelatedTicketByIgsid(Channel $channel, string $igsid): ?Ticket
    {
        $baseQuery = Ticket::query()
            ->where('channel_id', $channel->id)
            ->where('source_app', 'social_instagram')
            ->where('sender_igsid', $igsid);

        $openTicket = (clone $baseQuery)
            ->where('status', '!=', 'selesai')
            ->latest('id')
            ->first();

        if ($openTicket !== null) {
            return $openTicket;
        }

        return (clone $baseQuery)
            ->where('status', 'selesai')
            ->latest('id')
            ->first();
    }

    private function backfillSenderIdentity(Channel $channel, string $igsid, string $username): void
    {
        $clean = ltrim(trim($username), '@');
        if ($clean === '') {
            return;
        }

        Ticket::query()
            ->where('channel_id', $channel->id)
            ->where('sender_igsid', $igsid)
            ->where(function ($q) use ($igsid): void {
                $q->whereNull('ig_username')
                    ->orWhere('reporter_name', $igsid)
                    ->orWhere('reporter_name', 'like', 'Pengguna Instagram (%');
            })
            ->update([
                'ig_username' => $clean,
                'external_author_handle' => $clean,
                'reporter_name' => '@'.$clean,
            ]);

        TicketResponse::query()
            ->where('sender_igsid', $igsid)
            ->whereNull('ig_username')
            ->update(['ig_username' => $clean]);
    }

    private function findRelatedTicket(Channel $channel, string $igsid, ?string $username): ?Ticket
    {
        $baseQuery = Ticket::query()
            ->where('channel_id', $channel->id)
            ->where('source_app', 'social_instagram')
            ->where(function ($q) use ($igsid, $username): void {
                $q->where('sender_igsid', $igsid);

                if ($username !== null && $username !== '') {
                    $normalized = ltrim(mb_strtolower($username), '@');
                    $q->orWhereRaw('LOWER(TRIM(LEADING "@" FROM COALESCE(external_author_handle, ""))) = ?', [$normalized])
                        ->orWhereRaw('LOWER(TRIM(LEADING "@" FROM COALESCE(ig_username, ""))) = ?', [$normalized]);
                }
            });

        $openTicket = (clone $baseQuery)
            ->where('status', '!=', 'selesai')
            ->latest('id')
            ->first();

        if ($openTicket !== null) {
            return $openTicket;
        }

        return (clone $baseQuery)
            ->where('status', 'selesai')
            ->latest('id')
            ->first();
    }

    /**
     * @param  array<string, mixed>  $parsed
     * @param  array{username: string|null, name: string|null, display: string}  $profile
     * @return array<string, mixed>
     */
    private function appendToExistingTicket(Ticket $ticket, array $parsed, array $profile, bool $isBackfill): array
    {
        $response = DB::transaction(function () use ($ticket, $parsed, $profile, $isBackfill): ?TicketResponse {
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
                    'ig_username' => $profile['username'],
                    'sender_igsid' => $parsed['sender_id'],
                    'source' => 'instagram_dm',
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
                if (blank($locked->sender_igsid)) {
                    $updates['sender_igsid'] = $parsed['sender_id'];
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
        $reopened = false;

        if (! $isBackfill && $fresh->status === 'selesai') {
            $reopened = $this->lifecycleService->reopenFromInboundMessage(
                $fresh,
                $response,
                $parsed['occurred_at'],
                $profile['display'],
                $parsed['mid'],
                false,
            );
        }

        if (! $isBackfill && ! $reopened) {
            app(TicketCacheInvalidator::class)->invalidateTicket($fresh);
            $this->notifyDmAppended($fresh, $profile['display'], $parsed['text']);
            $context = [
                'ticket_id' => $fresh->id,
                'ticket_number' => $fresh->ticket_number,
                'response_id' => $response->id,
            ];
            SafeBroadcast::send('TicketUpdated', fn () => TicketUpdated::dispatch($fresh, $response), $context);
            SafeBroadcast::send('InboxUpdated', fn () => InboxUpdated::dispatch($fresh, $profile['display']), $context);
        }

        return [
            'status' => $reopened ? 'reopened' : 'appended',
            'ticket_id' => $fresh->id,
            'classification' => null,
            'skip_reason' => null,
            'reason' => $reopened ? 'reopened_completed_ticket' : 'appended_to_ticket',
        ];
    }

    /**
     * @param  array<string, mixed>  $parsed
     * @param  array{username: string|null, name: string|null, display: string}  $profile
     * @return array<string, mixed>
     */
    private function createNewDmTicket(
        Channel $channel,
        array $parsed,
        array $profile,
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
                'reporter_name' => $profile['display'],
                'reporter_email' => null,
                'reporter_wa' => null,
                'content' => $parsed['text'],
                'access_code' => Str::random(32),
                'status' => 'baru',
                'is_read' => false,
                'source_app' => 'social_instagram',
                'channel_type' => 'dm',
                'parent_ticket_id' => $parentTicket?->id,
                'is_backfill' => $isBackfill,
                'import_run_id' => $importRunId,
                'created_by' => null,
                'external_id' => $parsed['mid'],
                'external_occurred_at' => $parsed['occurred_at'],
                'last_inbound_dm_at' => $parsed['occurred_at'],
                'dm_window_expires_at' => Ticket::computeDmWindowExpiresAt($parsed['occurred_at']),
                'external_author_handle' => $profile['username'] ?? $parsed['sender_id'],
                'sender_igsid' => $parsed['sender_id'],
                'ig_username' => $profile['username'],
            ], 'Ditugaskan otomatis (Instagram DM)');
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
            $this->notifier->notifyBatch('Instagram DM', [$ticket]);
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
            eventType: 'social_import.instagram_dm_ticket_created',
            category: 'ticket',
            actor: null,
            ticket: $ticket,
            meta: [
                'platform' => 'instagram_dm',
                'mid' => $parsed['mid'],
                'sender_igsid' => $parsed['sender_id'],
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
        $recipientIds = [];

        if ($ticket->assigned_to !== null) {
            $pic = User::query()
                ->whereKey($ticket->assigned_to)
                ->where('is_active', true)
                ->first();
            if ($pic !== null) {
                $recipientIds[] = (int) $pic->id;
            }
        }

        if ($recipientIds === []) {
            $recipientIds = User::query()
                ->where('role', UserRole::Admin->value)
                ->where('is_active', true)
                ->pluck('id')
                ->map(fn ($id): int => (int) $id)
                ->all();
        }

        if ($recipientIds === []) {
            return;
        }

        $excerpt = Str::limit(trim($message), 120);
        $now = now();
        $rows = [];

        foreach ($recipientIds as $userId) {
            $user = User::find($userId);
            $prefix = $user?->isAdmin() ? 'admin' : 'operator';
            $rows[] = [
                'id' => Str::uuid()->toString(),
                'type' => 'dm_masuk_tiket',
                'notifiable_type' => User::class,
                'notifiable_id' => $userId,
                'data' => json_encode([
                    'id' => $ticket->id,
                    'ticket_number' => $ticket->ticket_number,
                    'type' => $ticket->classification,
                    'title' => "DM baru pada {$ticket->ticket_number}",
                    'message' => "{$senderLabel}: {$excerpt}",
                    'url' => "/dashboard/{$prefix}/incoming-reports/{$ticket->ticket_number}",
                    'actor_name' => $senderLabel,
                ]),
                'read_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        DB::table('notifications')->insert($rows);
    }

    private function isUniqueViolation(QueryException $e): bool
    {
        return (string) ($e->errorInfo[0] ?? '') === '23000'
            || (int) ($e->errorInfo[1] ?? 0) === 1062;
    }
}
