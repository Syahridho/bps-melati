<?php

namespace App\Http\Controllers\Api;

use App\Actions\AutoCloseTickets;
use App\Actions\CompleteTicketByReporter;
use App\Actions\RecordReporterCompletionAudit;
use App\Actions\ReplyFromReporter;
use App\Events\TicketCreated;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreTicketRequest;
use App\Mail\TicketCreatedMail;
use App\Models\Channel;
use App\Models\Ticket;
use App\Services\TicketAssignmentService;
use App\Support\AppSettings;
use App\Support\CacheKeys;
use App\Support\ProfanityFilter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class TicketApiController extends Controller
{
    /**
     * POST /api/tickets
     * Buat tiket baru dari aplikasi (Flutter/API).
     */
    public function store(Request $request, TicketAssignmentService $assignmentService): JsonResponse
    {
        // Temukan ID channel default website bila tidak dikirim
        $websiteChannelId = Channel::where('slug', 'website')->value('id');
        $channelId = $request->input('channel_id') ?? $websiteChannelId;

        // Validasi input ketat (Anti-Spam & Anti-SQL Injection)
        $validator = Validator::make(array_merge($request->all(), ['channel_id' => $channelId]), [
            'classification' => ['required', 'string', 'in:pengaduan,aspirasi,permintaan_informasi'],
            'title' => ['required', 'string', 'min:3', 'max:255'],
            'channel_id' => ['required', 'integer', Rule::exists('channels', 'id')->where(fn ($q) => $q->where('is_active', true))],
            'reporter_name' => ['nullable', 'string', 'max:255'],
            'reporter_email' => ['nullable', ...StoreTicketRequest::emailRules(), 'max:255'],
            'reporter_wa' => ['nullable', 'string', 'regex:/^[0-9]+$/', 'max:30'],
            'content' => ['required', 'string', 'min:10'],
            'service_type' => ['nullable', 'string', 'in:pst,lainnya'],
            'satuan_tugas' => ['nullable', 'string', 'max:255'],
            'source_app' => ['nullable', 'string', 'max:20'],
            'attachments' => ['nullable', 'array', 'max:3'],
            'attachments.*' => ['file', 'mimes:jpg,jpeg,png,pdf', 'max:2048'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validasi gagal.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $validated = $validator->validated();
        $period = now()->format('Y-m');

        // Buat nomor tiket secara aman dan sekuensial
        $generated = Ticket::generateTicketNumber(
            $validated['classification'],
            $period
        );

        $sourceApp = ! empty($validated['source_app']) ? trim($validated['source_app']) : 'flutter';

        // Buat tiket (Eloquent PDO Parameter Binding mencegah SQL Injection)
        $ticket = $assignmentService->createTicket([
            'ticket_number' => $generated['ticket_number'],
            'period' => $period,
            'sequence' => $generated['sequence'],
            'classification' => $validated['classification'],
            'title' => trim($validated['title']),
            'service_type' => $validated['service_type'] ?? null,
            'satuan_tugas' => $validated['satuan_tugas'] ?? null,
            'channel_id' => $validated['channel_id'],
            'reporter_name' => ! empty($validated['reporter_name']) ? trim($validated['reporter_name']) : null,
            'reporter_email' => ! empty($validated['reporter_email']) ? strtolower(trim($validated['reporter_email'])) : null,
            'reporter_wa' => ! empty($validated['reporter_wa']) ? trim($validated['reporter_wa']) : null,
            'content' => trim($validated['content']),
            'access_code' => Str::random(32),
            'status' => 'baru',
            'is_read' => false,
            'source_app' => $sourceApp,
        ]);

        // Simpan lampiran jika ada
        $attachmentsData = [];
        if ($request->hasFile('attachments')) {
            foreach ($request->file('attachments') as $file) {
                $path = $file->store("attachments/{$ticket->id}", 'public');

                $attachment = $ticket->attachments()->create([
                    'path' => $path,
                    'original_name' => $file->getClientOriginalName(),
                    'mime_type' => $file->getClientMimeType(),
                    'size' => $file->getSize(),
                ]);

                $attachmentsData[] = [
                    'id' => $attachment->id,
                    'original_name' => $attachment->original_name,
                    'mime_type' => $attachment->mime_type,
                    'size' => $attachment->size,
                    'url' => Storage::url($attachment->path),
                ];
            }
        }

        // Simpan cache sementara
        $cacheKey = "ticket:{$ticket->ticket_number}";
        Cache::put($cacheKey, [
            'id' => $ticket->id,
            'ticket_number' => $ticket->ticket_number,
            'classification' => $ticket->classification,
            'service_type' => $ticket->service_type,
            'satuan_tugas' => $ticket->satuan_tugas,
            'reporter_name' => $ticket->reporter_name,
            'status' => $ticket->status,
            'closed_reason' => $ticket->closed_reason,
            ...AutoCloseTickets::slaPayload($ticket),
            'created_at' => $ticket->created_at->toIso8601String(),
        ], now()->addHours(24));

        Cache::forget(CacheKeys::DASHBOARD_ADMIN_VERSION);
        TicketCreated::dispatch($ticket);

        $filter = app(ProfanityFilter::class);

        if (! blank($ticket->reporter_email)) {
            Mail::to($ticket->reporter_email)->queue(new TicketCreatedMail($ticket));
        }

        return response()->json([
            'success' => true,
            'message' => 'Tiket berhasil dibuat.',
            'data' => [
                'id' => $ticket->id,
                'ticket_number' => $ticket->ticket_number,
                'access_code' => $ticket->access_code,
                'classification' => $ticket->classification,
                'title' => $filter->censor($ticket->title),
                'status' => $ticket->status,
                'closed_reason' => $ticket->closed_reason,
                'is_expired' => $ticket->isExpiredTicket(),
                'expired_at' => $ticket->isExpiredTicket()
                    ? ($ticket->expired_at ?? $ticket->completed_at)?->copy()->timezone('Asia/Jakarta')->toIso8601String()
                    : null,
                'sla_deadline_at' => AutoCloseTickets::deadlineFor($ticket)?->copy()->timezone('Asia/Jakarta')->toIso8601String(),
                'sla_remaining_seconds' => AutoCloseTickets::slaPayload($ticket)['sla_remaining_seconds'],
                'sla_remaining_label' => AutoCloseTickets::slaPayload($ticket)['sla_remaining_label'],
                'created_at' => $ticket->created_at->toIso8601String(),
                'attachments' => $attachmentsData,
            ],
        ], 201);
    }

    /**
     * GET /api/check or GET /api/check/{ticketNumber}
     * Cek status tiket berdasarkan nomor tiket.
     */
    public function check(Request $request, ?string $ticketNumber = null): JsonResponse
    {
        $targetTicketNumber = trim((string) ($ticketNumber ?? $request->query('ticket_number', '')));

        if ($targetTicketNumber === '') {
            return response()->json([
                'success' => false,
                'message' => 'Parameter ticket_number wajib diisi.',
            ], 400);
        }

        // Validasi format parameter untuk mencegah input aneh/malformed
        if (strlen($targetTicketNumber) > 100) {
            return response()->json([
                'success' => false,
                'message' => 'Format nomor tiket tidak valid.',
            ], 400);
        }

        $ticket = Ticket::with(['channel', 'attachments', 'responses.user', 'responses.attachments'])
            ->where('ticket_number', $targetTicketNumber)
            ->first();

        if (! $ticket) {
            return response()->json([
                'success' => false,
                'message' => 'Nomor tiket tidak ditemukan.',
            ], 404);
        }

        if ($ticket->checkAndAutoClose()) {
            $ticket->refresh();
        }

        $filter = app(ProfanityFilter::class);

        $data = [
            'id' => $ticket->id,
            'ticket_number' => $ticket->ticket_number,
            'classification' => $ticket->classification,
            'title' => $filter->censor($ticket->title),
            'service_type' => $ticket->service_type,
            'satuan_tugas' => $ticket->satuan_tugas,
            'reporter_name' => $ticket->reporter_name,
            'content' => $filter->censor($ticket->content),
            'status' => $ticket->status,
            'closed_reason' => $ticket->closed_reason,
            ...AutoCloseTickets::slaPayload($ticket),
            'channel' => $ticket->channel?->name ?? '-',
            'created_at' => $ticket->created_at->toIso8601String(),
            'completed_at' => $ticket->completed_at?->toIso8601String(),
            'rating' => $ticket->rating,
            'rating_comment' => app(ProfanityFilter::class)->censor($ticket->rating_comment ?? ''),
            'rated_at' => $ticket->rated_at?->toIso8601String(),
            'rating_enabled' => AppSettings::ratingEnabled(),
            'attachments' => $ticket->attachments->map(fn ($attachment) => [
                'id' => $attachment->id,
                'original_name' => $attachment->original_name,
                'mime_type' => $attachment->mime_type,
                'size' => $attachment->size,
                'url' => Storage::url($attachment->path),
            ])->values()->all(),
            'responses' => $ticket->responses->filter(fn ($response) => ! (bool) $response->is_system)->sortByDesc('created_at')->values()->map(function ($response) use ($ticket, $filter) {
                $isReporter = $response->user_id === null || $response->type === 'balasan_pelapor';
                $userName = $isReporter
                    ? ($ticket->reporter_name ? $ticket->reporter_name.' (Pelapor)' : 'Pelapor')
                    : 'Petugas';

                return [
                    'id' => $response->id,
                    'type' => $response->type,
                    'message' => $filter->censor($response->message),
                    'user_name' => $userName,
                    'is_reporter' => $isReporter,
                    'sent_at' => $response->sent_at?->toIso8601String(),
                    'created_at' => $response->created_at->toIso8601String(),
                    'attachments' => $response->attachments->map(fn ($att) => [
                        'id' => $att->id,
                        'original_name' => $att->original_name,
                        'mime_type' => $att->mime_type,
                        'size' => $att->size,
                        'url' => Storage::url($att->path),
                    ])->values()->all(),
                ];
            })->values()->all(),
        ];

        return response()->json([
            'success' => true,
            'message' => 'Detail tiket ditemukan.',
            'data' => $data,
        ], 200);
    }

    /**
     * POST /api/check/{ticketNumber}/reply
     * Pelapor membalas tanggapan tiket.
     */
    public function reply(Request $request, string $ticketNumber, ReplyFromReporter $replyFromReporter): JsonResponse
    {
        $ticketNumber = trim($ticketNumber);
        $ticket = Ticket::where('ticket_number', $ticketNumber)->first();

        if (! $ticket) {
            return response()->json([
                'success' => false,
                'message' => 'Nomor tiket tidak ditemukan.',
            ], 404);
        }

        if ($ticket->status === 'selesai') {
            return response()->json([
                'success' => false,
                'message' => 'Tiket telah selesai dan tidak dapat dibalas.',
            ], 400);
        }

        $validator = Validator::make($request->all(), [
            'access_code' => ['nullable', 'string'],
            'message' => ['required', 'string', 'min:5'],
            'attachments' => ['nullable', 'array', 'max:3'],
            'attachments.*' => ['file', 'mimes:jpg,jpeg,png,pdf', 'max:2048'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validasi gagal.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $validated = $validator->validated();

        if (blank($ticket->access_code)) {
            $ticket->forceFill(['access_code' => Str::random(32)])->saveQuietly();
        }

        if (! $ticket->accessCodeMatches($validated['access_code'] ?? null)) {
            return response()->json([
                'success' => false,
                'message' => 'Kode akses tiket tidak valid.',
            ], 403);
        }

        // Satu action untuk web & API: simpan balasan + lampiran, bersihkan cache,
        // lalu siarkan setelah commit (aman bila Reverb sedang mati).
        $response = $replyFromReporter->handle($ticket, trim($validated['message']), (array) $request->file('attachments', []));

        $attachmentsData = $response->attachments
            ->map(fn ($att) => [
                'id' => $att->id,
                'original_name' => $att->original_name,
                'mime_type' => $att->mime_type,
                'size' => $att->size,
                'url' => Storage::url($att->path),
            ])
            ->values()
            ->all();

        $filter = app(ProfanityFilter::class);

        return response()->json([
            'success' => true,
            'message' => 'Balasan berhasil terkirim.',
            'data' => [
                'id' => $response->id,
                'type' => $response->type,
                'message' => $filter->censor($response->message),
                'sent_at' => $response->sent_at?->toIso8601String(),
                'attachments' => $attachmentsData,
            ],
        ], 201);
    }

    /**
     * POST /api/check/{ticketNumber}/complete
     * Pelapor menandai tiket selesai.
     */
    public function complete(Request $request, string $ticketNumber, CompleteTicketByReporter $completeTicket): JsonResponse
    {
        $ticketNumber = trim($ticketNumber);
        $ticket = Ticket::where('ticket_number', $ticketNumber)->first();

        if (! $ticket) {
            return response()->json([
                'success' => false,
                'message' => 'Nomor tiket tidak ditemukan.',
            ], 404);
        }

        $validated = $request->validate([
            'access_code' => ['nullable', 'string'],
            ...$completeTicket->ratingRules(),
        ]);

        if (blank($ticket->access_code)) {
            $ticket->forceFill(['access_code' => Str::random(32)])->saveQuietly();
        }

        if (! $ticket->accessCodeMatches($validated['access_code'] ?? null)) {
            return response()->json([
                'success' => false,
                'message' => 'Kode akses tiket tidak valid.',
            ], 403);
        }

        $payload = $completeTicket->ratingPayload(
            $validated['rating'] ?? null,
            $validated['comment'] ?? null,
        );

        $didComplete = $completeTicket->handle($ticket, $payload['rating'], $payload['comment']);

        if ($didComplete) {
            $hasRating = $ticket->rating !== null || filled($ticket->rating_comment);

            app(RecordReporterCompletionAudit::class)->handle($ticket, $request, $hasRating);
        }

        return response()->json([
            'success' => true,
            'message' => 'Laporan telah ditandai selesai.',
            'data' => [
                'rating' => $ticket->rating,
                'rating_comment' => $ticket->rating_comment,
                'rated_at' => $ticket->rated_at?->toIso8601String(),
                'completed_at' => $ticket->completed_at?->toIso8601String(),
            ],
        ], 200);
    }
}
