<?php

namespace App\Http\Controllers\Admin;

use App\Actions\ReplyToTicket;
use App\Enums\EmailStatus;
use App\Enums\SocialReplyStatus;
use App\Exceptions\TicketAlreadyCompletedException;
use App\Exceptions\TicketAlreadyRespondedException;
use App\Http\Controllers\Controller;
use App\Http\Requests\DeliverInternalResponseRequest;
use App\Http\Requests\StoreTicketRequest;
use App\Http\Requests\StoreTicketResponseRequest;
use App\Jobs\SendSocialPrivateReplyJob;
use App\Jobs\SendSocialReplyJob;
use App\Jobs\SendTicketResponseNotification;
use App\Models\SocialReplyDelivery;
use App\Models\Ticket;
use App\Models\TicketResponse;
use App\Models\User;
use App\Rules\MeaningfulPublicReplyText;
use App\Services\AuditLogger;
use App\Services\ReplyDeliveryPolicy;
use App\Services\Social\DeliveryStatus;
use App\Services\Social\InstagramDuplicateReplyGuard;
use App\Services\Social\ReplyTextGuard;
use App\Support\SystemUiTextDetector;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class TicketResponseController extends Controller
{
    /**
     * Simpan respon (respon awal / respon substantif) untuk tiket.
     *
     * Seluruh logika tabrakan & idempotensi berada di App\Actions\ReplyToTicket.
     * Controller hanya menerjemahkan exception domain menjadi respons HTTP/Inertia.
     */
    public function store(StoreTicketResponseRequest $request, Ticket $ticket, ReplyToTicket $replyToTicket): RedirectResponse|JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);

        $igLock = null;
        if ($ticket->socialPlatform() === 'instagram' && ! $request->boolean('force_internal')) {
            $threadKey = (string) ($ticket->instagramRootId() ?? $ticket->id);
            $igLock = Cache::lock("ig_thread_send:{$threadKey}", 15);
            if (! $igLock->get()) {
                $lockMessage = 'Sedang ada balasan lain yang dikirim ke thread ini. Silakan coba sesaat lagi.';
                if ($request->expectsJson()) {
                    return response()->json([
                        'success' => false,
                        'message' => $lockMessage,
                        'data' => ['code' => 'thread_locked'],
                    ], Response::HTTP_CONFLICT);
                }

                return back()->withErrors(['response_message' => $lockMessage]);
            }
        }

        try {
            if ($igLock !== null && ! $request->boolean('confirm_duplicate')) {
                $replyChannel = (string) ($request->validated('reply_channel') ?? 'comment');
                $guard = app(InstagramDuplicateReplyGuard::class)->check(
                    $ticket,
                    (string) $request->validated('response_message'),
                    $request->validated('reply_to_comment_id') ? (int) $request->validated('reply_to_comment_id') : null,
                    $request->validated('reply_to_id') ? (int) $request->validated('reply_to_id') : null,
                    $replyChannel,
                );

                if ($guard['duplicate']) {
                    if ($request->expectsJson()) {
                        return response()->json([
                            'success' => false,
                            'message' => $guard['message'],
                            'data' => [
                                'code' => 'duplicate_social_reply',
                                'responded_by' => $guard['official_author'] ?? null,
                                'responded_at' => $guard['sent_at'] ?? null,
                                'existing_reply' => [
                                    'official_author' => $guard['official_author'] ?? null,
                                    'target_username' => $guard['target_username'] ?? null,
                                    'sent_at' => $guard['sent_at'] ?? null,
                                    'excerpt' => $guard['excerpt'] ?? null,
                                ],
                            ],
                        ], Response::HTTP_CONFLICT);
                    }

                    return back()->withErrors(['conflict' => $guard['message']])->with('flash', [
                        'conflict' => [
                            'code' => 'duplicate_social_reply',
                            'message' => $guard['message'],
                            'responded_by' => $guard['official_author'] ?? null,
                            'responded_at' => $guard['sent_at'] ?? null,
                        ],
                    ]);
                }
            }

            $result = $replyToTicket->handle(
                $ticket,
                $actor,
                [
                    'type' => $request->validated('response_type'),
                    'message' => $request->validated('response_message'),
                    'idempotency_key' => $request->validated('idempotency_key'),
                    'expected_version' => $request->validated('expected_version'),
                    'reply_to_id' => $request->validated('reply_to_id'),
                    'reply_to_ticket_id' => $request->validated('reply_to_comment_id'),
                    'force_internal' => $request->boolean('force_internal'),
                    'send_to_social' => $request->has('send_to_social') ? $request->boolean('send_to_social') : true,
                    'reply_channel' => $request->resolvedReplyChannel(),
                    'extra_tags' => (array) $request->validated('extra_tags', []),
                ],
                $request->file('response_attachments', []),
            );

            $response = $result->response;
        } catch (TicketAlreadyRespondedException $e) {
            Log::warning('Balasan ditolak (409): Respon Awal sudah ada.', [
                'ticket_id' => $ticket->id,
                'actor_id' => $actor->id,
                'existing_response_id' => $e->existingResponse->id,
            ]);

            $message = $this->conflictMessage($e);

            if ($request->expectsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => $message,
                    'data' => [
                        'code' => 'already_responded',
                        'responded_by' => $e->respondedBy,
                        'responded_at' => $e->respondedAt,
                    ],
                ], Response::HTTP_CONFLICT);
            }

            // Draft di frontend tidak dihapus: useForm mempertahankan isinya saat
            // onError, jadi pengguna bisa langsung kirim ulang sebagai Respon Substantif.
            return back()->withErrors(['response_message' => $message])->with('flash', [
                'conflict' => [
                    'code' => 'already_responded',
                    'message' => $message,
                    'responded_by' => $e->respondedBy,
                    'responded_at' => $e->respondedAt,
                ],
            ]);
        } catch (TicketAlreadyCompletedException $e) {
            if ($request->expectsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => $e->getMessage(),
                    'data' => ['code' => 'already_completed'],
                ], Response::HTTP_CONFLICT);
            }

            return back()->withErrors(['response_message' => $e->getMessage()]);
        } catch (AuthorizationException $e) {
            if ($request->expectsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => $e->getMessage(),
                    'data' => ['code' => 'forbidden'],
                ], Response::HTTP_FORBIDDEN);
            }

            return back()->withErrors(['response_message' => $e->getMessage()]);
        } catch (Throwable $e) {
            $errorRef = strtoupper(Str::random(8));

            Log::error('Gagal menyimpan tanggapan tiket: '.$e->getMessage(), [
                'error_ref' => $errorRef,
                'exception' => $e::class,
                'ticket_id' => $ticket->id,
                'actor_id' => $actor->id,
            ]);

            $clientMessage = "Gagal menyimpan tanggapan (Kode: {$errorRef}). Silakan coba lagi.";

            if ($request->expectsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => $clientMessage,
                    'error_ref' => $errorRef,
                ], Response::HTTP_INTERNAL_SERVER_ERROR);
            }

            return back()->withErrors([
                'response_message' => $clientMessage,
            ]);
        } finally {
            $igLock?->release();
        }

        // Permintaan kembar: balasan sudah tersimpan, jangan ulangi broadcast/notifikasi.
        if (! $result->replayed) {
            $sendToSocial = $request->has('send_to_social') ? $request->boolean('send_to_social') : true;
            $replyToTicket->afterCommit(
                $ticket,
                $response,
                $actor,
                $sendToSocial,
                $request->validated('reply_to_comment_id') !== null ? (int) $request->validated('reply_to_comment_id') : null,
                (array) $request->validated('extra_tags', []),
                $request->resolvedReplyChannel(),
                $request->resolvedTagReporter($ticket),
            );
        }

        $dmWarning = null;
        if (! $result->replayed) {
            $delivery = SocialReplyDelivery::query()
                ->where('ticket_response_id', $response->id)
                ->first();
            if ($delivery !== null && $delivery->dm_status === SocialReplyStatus::Failed) {
                $platformLabel = $delivery->platform === 'facebook' ? 'Facebook' : 'Instagram';
                $dmWarning = "Balasan tersimpan, tapi pengiriman DM ke {$platformLabel} ditolak: "
                    .($delivery->dm_error_message ?: 'Terjadi kesalahan saat mengirim DM.');
            }
        }

        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'message' => $dmWarning ?? ($result->replayed ? 'Respon sudah terkirim sebelumnya.' : 'Respon berhasil dikirim!'),
                'data' => [
                    'ticket_id' => $ticket->id,
                    'ticket_number' => $ticket->fresh()?->ticket_number,
                    'status' => $ticket->fresh()?->status,
                    'version' => $ticket->fresh()?->version,
                    'response_id' => $response->id,
                    'replayed' => $result->replayed,
                    'dm_warning' => $dmWarning,
                ],
            ], Response::HTTP_CREATED);
        }

        $flash = [
            'success' => $result->replayed
                ? 'Respon ini sudah pernah terkirim sebelumnya.'
                : 'Respon berhasil dikirim!',
        ];
        if ($dmWarning !== null) {
            $flash['warning'] = $dmWarning;
        }

        return back()->with('flash', $flash);
    }

    private function deliveryStatusLabel(?string $status): string
    {
        return match ($status) {
            'sent' => 'terkirim',
            'failed' => 'gagal',
            'stuck' => 'macet',
            'sending' => 'sedang dikirim',
            'skipped' => 'dilewati',
            'pending' => 'menunggu',
            default => 'tercatat',
        };
    }

    private function conflictMessage(TicketAlreadyRespondedException $e): string
    {
        $message = 'Tiket ini sudah mendapat Respon Awal';

        if ($e->respondedBy !== null) {
            $message .= ' dari '.$e->respondedBy;
        }

        if ($e->respondedAt !== null) {
            $message .= ' pada '.now()->parse($e->respondedAt)->locale('id')->translatedFormat('d F Y H:i');
        }

        return $message.'. Silakan kirim sebagai Respon Substantif.';
    }

    /**
     * Perbarui email pelapor dan kirim ulang notifikasi untuk respon yang gagal/bounce.
     * Hanya admin yang boleh mengakses (authorize di sini, bukan di FormRequest).
     */
    public function resend(Ticket $ticket, TicketResponse $response): RedirectResponse
    {
        $user = request()->user();
        abort_unless($user instanceof User && $user->isAdmin(), 403);
        abort_unless($response->ticket_id === $ticket->id, 404);
        abort_if((bool) $response->is_internal, 403, 'Catatan internal tidak dapat dikirimkan ke pelapor.');

        $statusValue = $response->email_status instanceof EmailStatus
            ? $response->email_status->value
            : $response->email_status;

        if (! in_array($statusValue, ['failed', 'bounced'], true)) {
            return back()->withErrors(['reporter_email' => 'Respon ini tidak berada dalam status gagal atau bounce.']);
        }

        $validated = request()->validate([
            'reporter_email' => ['required', ...StoreTicketRequest::emailRules(), 'max:255'],
        ], [
            'reporter_email.required' => 'Email pelapor wajib diisi.',
            'reporter_email.email' => 'Alamat email tampaknya tidak valid. Periksa kembali penulisannya.',
            'reporter_email.max' => 'Email maksimal 255 karakter.',
        ]);

        $newEmail = strtolower(trim($validated['reporter_email']));

        // Perbarui email pelapor di tiket
        $ticket->update(['reporter_email' => $newEmail]);

        // Reset flag idempotensi agar job mengirim ulang
        $response->forceFill([
            'email_sent_at' => null,
            'email_status' => 'pending',
            'email_failed_at' => null,
            'email_error' => null,
            'email_bounced_at' => null,
        ])->save();

        // Dispatch ulang job
        SendTicketResponseNotification::dispatch($response)->afterCommit();

        return back()->with('flash', [
            'success' => 'Email pelapor diperbarui dan notifikasi sedang dikirim ulang.',
        ]);
    }

    /**
     * Kirim ulang balasan media sosial yang gagal.
     * Otorisasi sama dengan tombol Balas (`reply` policy).
     */
    public function resendSocial(Ticket $ticket, TicketResponse $response): RedirectResponse
    {
        $user = request()->user();
        abort_unless($user instanceof User, 403);
        abort_unless($response->ticket_id === $ticket->id, 404);
        abort_if((bool) $response->is_internal, 403, 'Catatan internal tidak dapat dikirimkan ke media sosial.');
        abort_unless(
            app(ReplyDeliveryPolicy::class)->decide($user, $ticket) === ReplyDeliveryPolicy::DELIVER,
            403,
            'Hanya admin atau operator yang bertugas hari ini yang boleh mengirim ulang balasan ke pelapor.'
        );

        $delivery = $response->socialDelivery;
        abort_if($delivery === null, 404);

        $requestedChannel = (string) request()->input('channel', '');
        $dmStatus = $delivery->dm_status instanceof SocialReplyStatus ? $delivery->dm_status->value : $delivery->dm_status;
        $commentStatus = DeliveryStatus::value($delivery);

        $isDmResend = $requestedChannel === 'dm'
            || ($requestedChannel === '' && $dmStatus === 'failed' && $commentStatus !== 'failed');

        if ($isDmResend) {
            if ($dmStatus === 'sent' || filled($delivery->dm_message_id)) {
                return back()->withErrors(['social_delivery' => 'DM balasan ini sudah terkirim.']);
            }
            if (! in_array($dmStatus, ['failed', 'stuck'], true)) {
                return back()->withErrors(['social_delivery' => 'Pengiriman DM ini masih diproses. Tunggu sebentar sebelum mengirim ulang.']);
            }
            if (MeaningfulPublicReplyText::isInvalid((string) $response->message)) {
                return back()->with('flash', [
                    'error' => MeaningfulPublicReplyText::ERROR_MESSAGE.' Edit atau batalkan tanggapan ini sebelum mengirim ulang.',
                ])->withErrors([
                    'social_delivery' => MeaningfulPublicReplyText::ERROR_MESSAGE,
                ]);
            }

            $delivery->update([
                'dm_status' => SocialReplyStatus::Pending,
                'dm_error_code' => null,
                'dm_error_subcode' => null,
                'dm_error_message' => null,
            ]);

            AuditLogger::log(
                eventType: 'social_dm.retried',
                category: 'ticket',
                actor: $user,
                ticket: $ticket,
                meta: [
                    'platform' => $delivery->platform,
                    'response_id' => $response->id,
                    'delivery_id' => $delivery->id,
                ],
            );

            SendSocialPrivateReplyJob::dispatch($delivery->id);

            return back()->with('flash', [
                'success' => 'DM balasan sedang dikirim ulang.',
            ]);
        }

        $currentStatus = $commentStatus;
        $isCommentFallbackFromDm = $requestedChannel === 'comment'
            && $currentStatus === 'skipped'
            && ($delivery->reply_channel === 'dm')
            && ($ticket->channel_type !== 'dm' || filled($ticket->ig_comment_id));

        if (($currentStatus === 'sent' || $delivery->effectiveReplyId() !== null) || ($currentStatus === 'skipped' && ! $isCommentFallbackFromDm)) {
            return back()->withErrors(['social_delivery' => 'Balasan media sosial ini sudah terkirim.']);
        }

        if (! $isCommentFallbackFromDm && ! in_array($currentStatus, ['failed', 'stuck'], true)) {
            return back()->withErrors(['social_delivery' => 'Balasan media sosial ini masih diproses. Tunggu sebentar sebelum mengirim ulang.']);
        }

        if (MeaningfulPublicReplyText::isInvalid((string) $response->message)) {
            return back()->with('flash', [
                'error' => MeaningfulPublicReplyText::ERROR_MESSAGE.' Edit atau batalkan tanggapan ini sebelum mengirim ulang.',
            ])->withErrors([
                'social_delivery' => MeaningfulPublicReplyText::ERROR_MESSAGE,
            ]);
        }

        // Validasi yang sama dengan pengiriman awal: bubble lama yang berisi
        // path tiket/markup tidak boleh dikirim ulang ke publik.
        $guardError = app(ReplyTextGuard::class)->error(
            (string) $response->message,
            $delivery->platform,
            true,
            $delivery->tag_username,
            (array) ($delivery->extra_tags ?? []),
        );

        if ($guardError !== null) {
            return back()->withErrors(['social_delivery' => $guardError]);
        }

        if ($isCommentFallbackFromDm) {
            $existingFallback = TicketResponse::query()
                ->where('source_response_id', $response->id)
                ->first();

            if ($existingFallback !== null) {
                return back()->with('flash', [
                    'success' => 'Balasan sudah pernah dikirim ulang lewat komentar.',
                ]);
            }

            $hasStaffResponse = $ticket->responses()
                ->where('is_internal', false)
                ->where('is_system', false)
                ->whereNotNull('user_id')
                ->exists();

            $newResponse = TicketResponse::create([
                'ticket_id' => $ticket->id,
                'user_id' => $user->id,
                'source_response_id' => $response->id,
                'type' => $hasStaffResponse ? 'respon_substantif' : $response->type,
                'is_internal' => false,
                'is_system' => false,
                'message' => (string) $response->message,
                'reply_to_id' => $response->reply_to_id,
                'reply_to_ticket_id' => $response->reply_to_ticket_id,
                'target_username' => $response->target_username,
                'sent_at' => now(),
            ]);

            $targetExternalId = $delivery->target_external_id;
            if ($targetExternalId === '' || $targetExternalId === (string) $ticket->sender_igsid) {
                $targetExternalId = (string) ($ticket->instagramTargetCommentId() ?? $ticket->external_id);
            }

            $newDelivery = SocialReplyDelivery::create([
                'ticket_response_id' => $newResponse->id,
                'platform' => $delivery->platform,
                'reply_channel' => 'comment',
                'status' => SocialReplyStatus::Pending,
                'dm_status' => null,
                'idempotency_key' => 'social:'.$newResponse->id.':'.$delivery->platform,
                'reply_to_ticket_id' => $delivery->reply_to_ticket_id,
                'tag_username' => $delivery->tag_username,
                'extra_tags' => $delivery->extra_tags,
                'tag_requested' => $delivery->tag_requested,
                'target_external_id' => $targetExternalId,
                'attempts' => 0,
                'dm_attempts' => 0,
                'queued_at' => now(),
            ]);

            AuditLogger::log(
                eventType: 'social_reply.retried_as_comment',
                category: 'ticket',
                actor: $user,
                ticket: $ticket,
                meta: [
                    'platform' => $delivery->platform,
                    'source_response_id' => $response->id,
                    'response_id' => $newResponse->id,
                    'delivery_id' => $newDelivery->id,
                ],
            );

            SendSocialReplyJob::dispatch($newDelivery->id)->afterCommit();

            return back()->with('flash', [
                'success' => 'Balasan dikirim ulang lewat komentar publik.',
            ]);
        }

        $delivery->update([
            'status' => SocialReplyStatus::Pending,
            'queued_at' => now(),
            'last_attempt_at' => null,
            'last_error_code' => null,
            'last_error_message' => null,
            'error_code' => null,
            'error_message' => null,
            'tag_mode' => null,
            'tag_error_code' => null,
            'tag_error_message' => null,
            'ig_reply_id' => null,
            'stuck_notified_at' => null,
        ]);

        AuditLogger::log(
            eventType: 'social_reply.retried',
            category: 'ticket',
            actor: $user,
            ticket: $ticket,
            meta: [
                'platform' => $delivery->platform,
                'response_id' => $response->id,
                'delivery_id' => $delivery->id,
            ],
        );

        SendSocialReplyJob::dispatch($delivery->id)->afterCommit();

        return back()->with('flash', [
            'success' => 'Balasan media sosial sedang dikirim ulang.',
        ]);
    }

    /**
     * Kirim isi catatan internal sebagai tanggapan baru yang dikirim ke pelapor.
     * Catatan internal asli tetap utuh dan tidak dapat dikirim lebih dari sekali.
     */
    public function deliverInternal(
        DeliverInternalResponseRequest $request,
        Ticket $ticket,
        TicketResponse $response,
        ReplyToTicket $replyToTicket,
    ): RedirectResponse|JsonResponse {
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);
        abort_unless($response->ticket_id === $ticket->id, 404);
        abort_unless((bool) $response->is_internal, 422, 'Hanya catatan internal yang dapat dikirim ke pelapor.');
        abort_unless(
            app(ReplyDeliveryPolicy::class)->decide($actor, $ticket) === ReplyDeliveryPolicy::DELIVER,
            403,
            'Hanya admin atau operator yang bertugas hari ini yang boleh mengirim balasan ke pelapor.'
        );

        return Cache::lock("ticket-response:{$response->id}:deliver", 10)->block(5, function () use ($request, $ticket, $response, $actor, $replyToTicket): RedirectResponse|JsonResponse {
            $existing = TicketResponse::with(['user', 'socialDelivery'])
                ->where('source_response_id', $response->id)
                ->first();

            if ($existing !== null) {
                $existingStatus = DeliveryStatus::value($existing->socialDelivery)
                    ?? ($existing->email_status instanceof EmailStatus
                        ? $existing->email_status->value
                        : $existing->email_status);

                $deliveredAt = $existing->sent_at ?? $existing->created_at;
                $message = 'Catatan internal ini sudah pernah dikirim ke pelapor';

                if ($existing->user?->name) {
                    $message .= ' oleh '.$existing->user->name;
                }

                if ($deliveredAt !== null) {
                    $message .= ' pada '.$deliveredAt->locale('id')->translatedFormat('d F Y H:i');
                }

                $message .= ' (status: '.$this->deliveryStatusLabel($existingStatus).').';

                if (in_array($existingStatus, ['failed', 'stuck'], true)) {
                    $message .= ' Gunakan tombol "Kirim ulang" pada tanggapan hasil kirim.';
                }

                if ($request->expectsJson()) {
                    return response()->json([
                        'success' => false,
                        'message' => $message,
                        'data' => [
                            'code' => 'already_delivered',
                            'response_id' => $existing->id,
                            'status' => $existingStatus,
                            'delivered_at' => $deliveredAt?->toIso8601String(),
                            'delivered_by' => $existing->user?->name,
                        ],
                    ], Response::HTTP_CONFLICT);
                }

                return back()->withErrors(['body' => $message]);
            }

            $type = TicketResponse::where('ticket_id', $ticket->id)->where('type', 'respon_awal')->exists()
                ? 'respon_substantif'
                : 'respon_awal';

            try {
                $result = $replyToTicket->handle(
                    $ticket,
                    $actor,
                    [
                        'type' => $type,
                        'message' => (string) $request->validated('body'),
                        'source_response_id' => $response->id,
                    ],
                );
            } catch (TicketAlreadyCompletedException $e) {
                if ($request->expectsJson()) {
                    return response()->json(['success' => false, 'message' => $e->getMessage()], Response::HTTP_CONFLICT);
                }

                return back()->withErrors(['body' => $e->getMessage()]);
            } catch (AuthorizationException $e) {
                abort(403, $e->getMessage());
            } catch (Throwable $e) {
                if (Str::contains($e->getMessage(), ['Duplicate entry', 'duplicate key value', '1062'])) {
                    if ($request->expectsJson()) {
                        return response()->json([
                            'success' => false,
                            'message' => 'Catatan internal ini sudah pernah dikirim ke pelapor.',
                        ], Response::HTTP_CONFLICT);
                    }

                    return back()->withErrors(['body' => 'Catatan internal ini sudah pernah dikirim ke pelapor.']);
                }

                throw $e;
            }

            $replyToTicket->afterCommit($ticket, $result->response, $actor, sendToSocial: true);

            AuditLogger::log(
                eventType: 'ticket.internal_response_delivered',
                category: 'ticket',
                actor: $actor,
                ticket: $ticket,
                meta: [
                    'source_response_id' => $response->id,
                    'delivered_response_id' => $result->response->id,
                    'platform' => $ticket->socialPlatform() ?? 'email',
                ],
            );

            if ($request->expectsJson()) {
                $delivered = $result->response->fresh()?->load('socialDelivery');
                $deliveredStatus = DeliveryStatus::value($delivered?->socialDelivery)
                    ?? ($delivered?->email_status instanceof EmailStatus
                        ? $delivered->email_status->value
                        : $delivered?->email_status);

                return response()->json([
                    'success' => true,
                    'message' => 'Tanggapan dijadwalkan dikirim ke pelapor.',
                    'data' => [
                        'response_id' => $delivered?->id ?? $result->response->id,
                        'status' => $deliveredStatus,
                        'source_flagged' => SystemUiTextDetector::isFlaggedForDelivery($response->message, $ticket),
                    ],
                ], Response::HTTP_CREATED);
            }

            return back()->with('flash', [
                'success' => 'Catatan internal berhasil dikirimkan ke pelapor.',
            ]);
        });
    }
}
