<?php

namespace App\Http\Controllers\Dashboard;

use App\Actions\AutoCloseTickets;
use App\Enums\UserRole;
use App\Http\Controllers\Concerns\RendersRolePage;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreTicketRequest;
use App\Http\Requests\UpdateTicketRequest;
use App\Jobs\SyncSocialToInputData;
use App\Mail\TicketCreatedMail;
use App\Mail\TicketResponseSubmitted;
use App\Models\Setting;
use App\Models\Ticket;
use App\Models\User;
use App\Services\AssignmentModeService;
use App\Services\ReplyDeliveryPolicy;
use App\Services\Social\YouTubeOAuthService;
use App\Services\TicketAssignmentService;
use App\Services\TicketCacheInvalidator;
use App\Support\ChannelFilter;
use App\Support\LaporanCache;
use App\Support\LaporanFilter;
use App\Support\LaporanFilterQuery;
use App\Support\ProfanityFilter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Response;

class InputDataController extends Controller
{
    use RendersRolePage;

    /**
     * Tampilkan halaman daftar & form input data dengan paginasi.
     */
    public function index(Request $request): Response
    {
        $user = $request->user();
        $filter = new LaporanFilter($request, 'semua', 10);

        // Whitelist filter
        $allowedFilters = ['semua', 'pengaduan', 'aspirasi', 'permintaan', 'permintaan_informasi', 'respon_awal', 'respon_substantif', 'berkadar_pengawasan', 'ditandai', 'kedaluwarsa', 'selesai'];
        if (! in_array($filter->tab, $allowedFilters, true)) {
            $filter->tab = 'semua';
        }

        // Tab 'selesai' hanya boleh diakses operator_tim; role lain dikembalikan ke 'semua'.
        if ($filter->tab === 'selesai' && ! $user->isOperatorTim()) {
            $filter->tab = 'semua';
        }

        $frontendFilterKey = ($filter->tab === 'permintaan_informasi') ? 'permintaan' : $filter->tab;

        $searchClosure = LaporanFilterQuery::searchClosure($filter->search);

        $isSelesaiTab = $filter->tab === 'selesai';

        // Query utama daftar tiket (hanya tiket yang diinput manual oleh admin/operator).
        // Tab 'selesai': tampilkan hanya tiket selesai. Tab lain: sembunyikan tiket selesai.
        $ticketsQuery = Ticket::with(['channel', 'flaggedBy'])
            ->select([
                'id',
                'ticket_number',
                'classification',
                'title',
                'service_type',
                'satuan_tugas',
                'channel_id',
                'reporter_name',
                'reporter_email',
                'reporter_wa',
                'content',
                'status',
                'is_read',
                'source_app',
                'created_by',
                'is_pengawasan',
                'is_flagged',
                'flagged_at',
                'flagged_by',
                'flag_note',
                'closed_reason',
                'is_expired',
                'expired_at',
                'sla_waiting_for',
                'sla_deadline_at',
                'created_at',
            ])
            ->where('source_app', 'admin')
            ->when($isSelesaiTab, fn ($q) => $q->where('status', 'selesai'), fn ($q) => $q->where('status', '!=', 'selesai'))
            ->visibleTo($user)
            ->when(! $filter->isSemuaWaktu && $filter->from && $filter->to, function ($q) use ($filter) {
                $q->where('created_at', '>=', $filter->from.' 00:00:00')
                    ->where('created_at', '<=', $filter->to.' 23:59:59');
            })
            ->tap($searchClosure)
            ->filterByChannels($filter->channels)
            ->when(! $isSelesaiTab && $filter->tab !== 'semua', function ($query) use ($filter) {
                $query->applyTabFilter($filter->tab);
            });

        $tickets = $ticketsQuery
            ->orderByDesc('created_at')
            ->paginate($filter->perPage)
            ->withQueryString()
            ->withPath($request->url())
            ->through(fn (Ticket $ticket) => array_merge([
                'id' => $ticket->id,
                'ticket_number' => $ticket->ticket_number,
                'classification' => $ticket->classification,
                'service_type' => $ticket->service_type,
                'satuan_tugas' => $ticket->satuan_tugas,
                'reporter_name' => $ticket->reporter_name,
                'reporter_email' => $ticket->reporter_email,
                'reporter_wa' => $ticket->reporter_wa,
                'status' => $ticket->status,
                'is_pengawasan' => (bool) $ticket->is_pengawasan,
                'is_flagged' => (bool) $ticket->is_flagged,
                'flagged_at' => $ticket->flagged_at?->toIso8601String(),
                'flagged_by_name' => $ticket->flaggedBy?->name,
                'flag_note' => $ticket->flag_note,
                'is_read' => $ticket->is_read,
                'source_app' => $ticket->source_app,
                'channel' => $ticket->channel?->name ?? '-',
                'created_at' => $ticket->created_at->toIso8601String(),
            ], AutoCloseTickets::slaPayload($ticket), $this->profanityTicketProps($ticket)));

        // Cache counts 20 detik untuk user/role yang relevan. Memakai LaporanCache
        // agar versinya ikut berputar saat TicketCacheInvalidator dijalankan
        // (setiap tiket disimpan/dihapus), sehingga badge tab tidak basi.
        $userKey = $user->isOperatorTim() ? "user_{$user->id}" : 'shared';

        $counts = LaporanCache::remember('input-data', 'counts', [
            'user' => $userKey,
            'from' => $filter->from,
            'to' => $filter->to,
            'search' => $filter->search,
            'channels' => $filter->channels,
        ], 20, function () use ($user, $filter, $searchClosure) {
            // Base query untuk tab selain selesai (status != 'selesai')
            $countBaseQuery = Ticket::query()
                ->where('source_app', 'admin')
                ->where('status', '!=', 'selesai')
                ->visibleTo($user)
                ->tap($searchClosure)
                ->filterByChannels($filter->channels)
                ->when(! $filter->isSemuaWaktu && $filter->from && $filter->to, function ($q) use ($filter) {
                    $q->where('created_at', '>=', $filter->from.' 00:00:00')
                        ->where('created_at', '<=', $filter->to.' 23:59:59');
                });

            $countsData = $countBaseQuery
                ->selectRaw("
                    COUNT(*) as semua,
                    SUM(CASE WHEN classification = 'pengaduan' THEN 1 ELSE 0 END) as pengaduan,
                    SUM(CASE WHEN classification = 'aspirasi' THEN 1 ELSE 0 END) as aspirasi,
                    SUM(CASE WHEN classification = 'permintaan_informasi' THEN 1 ELSE 0 END) as permintaan,
                    SUM(CASE WHEN status = 'respon_awal' THEN 1 ELSE 0 END) as respon_awal,
                    SUM(CASE WHEN status = 'respon_substantif' THEN 1 ELSE 0 END) as respon_substantif,
                    SUM(CASE WHEN is_pengawasan = 1 THEN 1 ELSE 0 END) as berkadar_pengawasan,
                    SUM(CASE WHEN is_flagged = 1 THEN 1 ELSE 0 END) as ditandai,
                    SUM(CASE WHEN is_expired = 1 THEN 1 ELSE 0 END) as kedaluwarsa
                ")
                ->first();

            // Hitungan 'selesai' hanya dihitung untuk operator_tim (hanya mereka yang melihat tab ini).
            // visibleTo scope yang sama diterapkan untuk menjamin isolasi data per-user.
            $selesaiCount = 0;
            if ($user->isOperatorTim()) {
                $selesaiCount = Ticket::query()
                    ->where('source_app', 'admin')
                    ->where('status', 'selesai')
                    ->visibleTo($user)
                    ->tap($searchClosure)
                    ->filterByChannels($filter->channels)
                    ->when(! $filter->isSemuaWaktu && $filter->from && $filter->to, function ($q) use ($filter) {
                        $q->where('created_at', '>=', $filter->from.' 00:00:00')
                            ->where('created_at', '<=', $filter->to.' 23:59:59');
                    })
                    ->count();
            }

            return [
                'semua' => (int) ($countsData->semua ?? 0),
                'pengaduan' => (int) ($countsData->pengaduan ?? 0),
                'aspirasi' => (int) ($countsData->aspirasi ?? 0),
                'permintaan' => (int) ($countsData->permintaan ?? 0),
                'respon_awal' => (int) ($countsData->respon_awal ?? 0),
                'respon_substantif' => (int) ($countsData->respon_substantif ?? 0),
                'berkadar_pengawasan' => (int) ($countsData->berkadar_pengawasan ?? 0),
                'ditandai' => (int) ($countsData->ditandai ?? 0),
                'kedaluwarsa' => (int) ($countsData->kedaluwarsa ?? 0),
                'selesai' => $selesaiCount,
            ];
        });

        $channels = ChannelFilter::tree();

        return $this->renderPage($request, 'input-data/index', [
            'tickets' => $tickets,
            'channels' => $channels,
            'filters' => $filter->toFilterProps($frontendFilterKey),
            'counts' => $counts,
        ]);
    }

    /**
     * Detail tiket input-data — edit & delete selalu diperbolehkan.
     */
    public function show(Request $request, string $ticketNumber): Response
    {
        $ticket = Ticket::with([
            'channel',
            'creator',
            'assignedTo',
            'attachments',
            'assignmentLogs.fromUser',
            'assignmentLogs.toUser',
            'assignmentLogs.performer',
            'responses' => fn ($query) => $query->orderBy('created_at')->orderBy('id')->with(['user', 'attachments', 'socialDelivery']),
        ])
            ->where('ticket_number', $ticketNumber)
            ->where('source_app', 'admin')
            ->visibleTo($request->user())
            ->firstOrFail();

        if (! $ticket->is_read) {
            $ticket->update(['is_read' => true]);
        }

        $user = $request->user();
        $isAdmin = $user?->isAdmin() ?? false;
        $isSelesai = $ticket->status === 'selesai';

        $replyDelivery = $user
            ? app(ReplyDeliveryPolicy::class)->propsFor($user, $ticket)
            : ['mode' => 'disabled', 'on_duty_name' => null, 'reason' => null];

        // Tombol Balas mengikuti keputusan server yang sama dengan komposer.
        $canReply = $replyDelivery['mode'] !== 'disabled';

        return $this->renderPage($request, 'input-data/show/index', [
            'from' => 'input-data',
            'can' => [
                'edit' => ! $isSelesai,
                'delete' => true,
                'reply' => $canReply,
                'reassign' => $isAdmin,
                'view_assignment_history' => $isAdmin,
            ],
            'assignableOperators' => $isAdmin
                ? User::query()->assignable()->get(['id', 'name'])->map(fn (User $operator): array => [
                    'id' => $operator->id,
                    'name' => $operator->name,
                ])->all()
                : [],
            'assignmentLogs' => $isAdmin
                ? $ticket->assignmentLogs->map(fn ($log): array => [
                    'id' => $log->id,
                    'action' => $log->action,
                    'action_label' => $log->actionLabel(),
                    'from_user_name' => $log->fromUser?->name,
                    'to_user_name' => $log->toUser?->name,
                    'performed_by_name' => $log->performer?->name,
                    'note' => $log->note,
                    'created_at' => $log->created_at?->toIso8601String(),
                ])->values()->all()
                : [],
            'activeAssignmentMode' => app(AssignmentModeService::class)->current()->value,
            'can_deliver' => $replyDelivery['mode'] === 'deliver',
            'replyDelivery' => $replyDelivery,
            'youtubeConnected' => $ticket->socialPlatform() === 'youtube' ? app(YouTubeOAuthService::class)->isConnected() : null,
            'ticket' => $this->ticketPayload($ticket),
        ]);
    }

    /**
     * Simpan data tiket baru yang diinput oleh admin.
     */
    public function store(StoreTicketRequest $request, TicketAssignmentService $assignmentService): RedirectResponse
    {
        // $validated = $request->validated();
        // $period = now()->format('Y-m');

        $validated = $request->validated();

        $period = now()->format('Y-m');

        // Jalur Input Data sekarang menggunakan generator nomor tiket yang sama
        // dengan Laporan Masuk (format L-/A-/I-1400/mmyyyy/XX####). Identitas
        // pembuat tetap tersimpan di kolom source_app dan created_by sendiri.
        $generated = Ticket::generateTicketNumber($validated['classification'], $period);

        $ticket = $assignmentService->createInputDataTicket([
            'ticket_number' => $generated['ticket_number'],
            'period' => $period,
            'sequence' => $generated['sequence'],
            'classification' => $validated['classification'],
            'title' => $validated['title'],
            'service_type' => $validated['service_type'] ?? null,
            'satuan_tugas' => $validated['satuan_tugas'] ?? null,
            'channel_id' => $validated['channel_id'],
            'reporter_name' => $validated['reporter_name'] ?? null,
            'reporter_email' => $validated['reporter_email'] ?? null,
            'reporter_wa' => $validated['reporter_wa'] ?? null,
            'content' => $validated['content'],
            'access_code' => Str::random(32),
            'status' => 'baru',
            'is_read' => false,
            'source_app' => 'admin',
            'created_by' => $request->user()->id,
        ], $request->user());

        // Notifikasi input_data ke admin dan semua operator aktif.
        $recipients = User::query()
            ->where('is_active', true)
            ->whereIn('role', [UserRole::Admin, UserRole::Operator, UserRole::OperatorTim])
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        foreach ($recipients as $recipientId) {
            DB::table('notifications')->insert([
                'id' => Str::uuid()->toString(),
                'type' => 'input_data',
                'notifiable_type' => User::class,
                'notifiable_id' => $recipientId,
                'data' => json_encode([
                    'id' => $ticket->id,
                    'ticket_number' => $ticket->ticket_number,
                    'type' => $ticket->classification,
                    'title' => 'Data tiket baru ditambahkan',
                    'message' => app(ProfanityFilter::class)->censor(Str::limit((string) $ticket->title ?? (string) $ticket->content, 100)),
                    'url' => '/dashboard/admin/input-data/'.$ticket->ticket_number,
                    'actor_name' => null,
                ]),
                'read_at' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        if ($request->hasFile('attachments')) {
            foreach ($request->file('attachments') as $file) {
                $path = $file->store("attachments/{$ticket->id}", 'public');

                $ticket->attachments()->create([
                    'path' => $path,
                    'original_name' => $file->getClientOriginalName(),
                    'mime_type' => $file->getClientMimeType(),
                    'size' => $file->getSize(),
                ]);
            }
        }

        // Jika admin/operator mengisi balasan langsung dari modal
        if (! empty($validated['response_message'])) {
            $responseType = $validated['response_type'] ?? 'respon_awal';

            $response = $ticket->responses()->create([
                'user_id' => $request->user()->id,
                'type' => $responseType,
                'message' => $validated['response_message'],
                'sent_at' => now(),
            ]);

            if ($request->hasFile('response_attachments')) {
                foreach ($request->file('response_attachments') as $file) {
                    $path = $file->store("response_attachments/{$response->id}", 'public');

                    $response->attachments()->create([
                        'path' => $path,
                        'original_name' => $file->getClientOriginalName(),
                        'mime_type' => $file->getClientMimeType(),
                        'size' => $file->getSize(),
                    ]);
                }
            }

            $ticket->update([
                'status' => 'selesai',
                'completed_at' => now(),
                'closed_reason' => 'staff',
            ]);

            $cacheKey = "response:{$response->id}";
            Cache::put($cacheKey, [
                'id' => $response->id,
                'ticket_id' => $ticket->id,
                'type' => $response->type,
                'message' => $response->message,
                'user' => $request->user()?->name ?? 'Petugas',
                'sent_at' => $response->sent_at->toIso8601String(),
            ], now()->addHours(24));

            if (! empty($ticket->reporter_email)) {
                try {
                    Mail::to($ticket->reporter_email)
                        ->send(new TicketResponseSubmitted($ticket, $response->load('attachments')));
                    $response->update([
                        'email_sent_at' => now(),
                        'email_status' => 'sent',
                    ]);
                } catch (\Throwable $e) {
                    Log::error("Gagal mengirim email tanggapan: {$e->getMessage()}");
                    $response->update([
                        'email_status' => 'failed',
                        'email_failed_at' => now(),
                        'email_error' => Str::limit($e->getMessage(), 500),
                    ]);
                }
            } else {
                $response->update(['email_status' => 'skipped']);
            }
        }

        // Simpan sementara di Redis (cache) selama 24 jam
        $cacheKey = "ticket:{$ticket->ticket_number}";
        Cache::put($cacheKey, [
            'id' => $ticket->id,
            'ticket_number' => $ticket->ticket_number,
            'classification' => $ticket->classification,
            'service_type' => $ticket->service_type,
            'satuan_tugas' => $ticket->satuan_tugas,
            'reporter_name' => $ticket->reporter_name,
            'status' => $ticket->status,
            'created_at' => $ticket->created_at->toIso8601String(),
        ], now()->addHours(24));

        if (! empty($ticket->reporter_email) && empty($validated['response_message'])) {
            try {
                Mail::to($ticket->reporter_email)->queue(new TicketCreatedMail($ticket));
            } catch (\Throwable $e) {
                Log::error("Gagal mengirim email konfirmasi pembuatan tiket: {$e->getMessage()}");
            }
        }

        return redirect()->back()->with('flash', [
            'ticket_number' => $ticket->ticket_number,
            'success' => 'Data tiket berhasil ditambahkan!',
        ]);
    }

    /**
     * Tandai atau lepas tandai pada tiket input data.
     */
    public function tandai(Request $request, string $ticketNumber): JsonResponse
    {
        $request->validate([
            'aktif' => ['required', 'boolean'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        $ticket = Ticket::where('ticket_number', $ticketNumber)
            ->where('source_app', 'admin')
            ->visibleTo($request->user())
            ->firstOrFail();

        if ($ticket->status === 'selesai') {
            return response()->json([
                'success' => false,
                'message' => 'Tiket telah selesai dan tidak dapat ditandai.',
            ], 400);
        }

        $aktif = $request->boolean('aktif');
        $user = $request->user();
        $userName = $user?->name ?? 'Petugas';

        if ($aktif) {
            $ticket->update([
                'is_flagged' => true,
                'flagged_at' => now(),
                'flagged_by' => $user?->id,
                'flag_note' => $request->input('note'),
            ]);

            $ticket->responses()->create([
                'user_id' => $user?->id,
                'type' => 'respon_substantif',
                'is_system' => true,
                'message' => "Laporan ditandai oleh {$userName}.".($request->input('note') ? " Catatan: {$request->input('note')}" : ''),
                'sent_at' => now(),
            ]);
        } else {
            $ticket->update([
                'is_flagged' => false,
                'flagged_at' => null,
                'flagged_by' => null,
                'flag_note' => null,
            ]);

            $ticket->responses()->create([
                'user_id' => $user?->id,
                'type' => 'respon_substantif',
                'is_system' => true,
                'message' => "Tandai laporan dilepas oleh {$userName}.",
                'sent_at' => now(),
            ]);
        }

        app(TicketCacheInvalidator::class)->invalidateTicket($ticket);

        return response()->json([
            'success' => true,
            'is_flagged' => (bool) $ticket->is_flagged,
            'flagged_at' => $ticket->flagged_at?->toIso8601String(),
            'flagged_by_name' => $aktif ? $userName : null,
            'flag_note' => $ticket->flag_note,
        ]);
    }

    /**
     * Perbarui data tiket input data.
     */
    public function update(UpdateTicketRequest $request, string $ticketNumber): RedirectResponse
    {
        $ticket = Ticket::where('ticket_number', $ticketNumber)
            ->where('source_app', 'admin')
            ->visibleTo($request->user())
            ->firstOrFail();

        if ($ticket->status === 'selesai') {
            return back()->withErrors(['message' => 'Tiket telah selesai dan tidak dapat diubah.']);
        }

        $ticket->update([
            'reporter_name' => $request->validated('reporter_name'),
            'reporter_email' => $request->validated('reporter_email'),
            'reporter_wa' => $request->validated('reporter_wa'),
            'title' => $request->validated('title'),
            'content' => $request->validated('content'),
        ]);

        app(TicketCacheInvalidator::class)->invalidateTicket($ticket);

        return back()->with('flash', [
            'success' => 'Data tiket berhasil diperbarui.',
        ]);
    }

    /**
     * Hapus tiket input data beserta lampiran.
     */
    public function destroy(Request $request, string $ticketNumber): RedirectResponse
    {
        $ticket = Ticket::with(['attachments', 'responses.attachments'])
            ->where('ticket_number', $ticketNumber)
            ->where('source_app', 'admin')
            ->visibleTo($request->user())
            ->firstOrFail();

        DB::transaction(function () use ($ticket) {
            foreach ($ticket->attachments as $attachment) {
                if ($attachment->path && Storage::disk('public')->exists($attachment->path)) {
                    Storage::disk('public')->delete($attachment->path);
                }
            }

            foreach ($ticket->responses as $response) {
                foreach ($response->attachments as $respAttachment) {
                    if ($respAttachment->path && Storage::disk('public')->exists($respAttachment->path)) {
                        Storage::disk('public')->delete($respAttachment->path);
                    }
                }
            }

            $ticket->delete();
        });

        app(TicketCacheInvalidator::class)->invalidateTicket($ticket);

        $routePrefix = $request->user()->isAdmin() ? 'dashboard.admin' : 'dashboard.operator';

        return redirect()->route("{$routePrefix}.input-data.index")
            ->with('flash', [
                'success' => 'Data tiket berhasil dihapus.',
            ]);
    }

    /**
     * Trigger sinkronisasi sosial (dispatch job).
     */
    public function sync(Request $request, string $platform): RedirectResponse|JsonResponse
    {
        if (! in_array($platform, ['youtube', 'facebook', 'instagram'], true)) {
            abort(404);
        }

        SyncSocialToInputData::dispatch($platform);

        if ($request->wantsJson()) {
            return response()->json([
                'status' => 'queued',
                'platform' => $platform,
            ]);
        }

        return back()->with('flash', [
            'success' => "Sinkronisasi {$platform} dijadwalkan.",
        ]);
    }

    /**
     * Status sinkronisasi terakhir (JSON).
     */
    public function syncStatus(Request $request): JsonResponse
    {
        $status = [];
        foreach (['youtube', 'facebook', 'instagram'] as $platform) {
            $status[$platform] = Setting::get("social_import_{$platform}_last_synced_at");
        }

        return response()->json($status);
    }
}
