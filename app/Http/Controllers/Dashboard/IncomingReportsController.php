<?php

namespace App\Http\Controllers\Dashboard;

use App\Enums\AssignmentMode;
use App\Http\Controllers\Concerns\BuildsLaporanListPayload;
use App\Http\Controllers\Concerns\RendersRolePage;
use App\Http\Controllers\Controller;
use App\Http\Requests\UpdateTicketRequest;
use App\Models\Ticket;
use App\Models\User;
use App\Services\AssignmentModeService;
use App\Services\ReplyDeliveryPolicy;
use App\Services\Social\DeliveryStatus;
use App\Services\Social\InstagramDmSyncService;
use App\Services\Social\InstagramThreadService;
use App\Services\Social\InstagramThreadSyncService;
use App\Services\Social\PrivateReplyEligibility;
use App\Services\Social\ReplyChannelResolver;
use App\Services\Social\YouTubeOAuthService;
use App\Services\TicketCacheInvalidator;
use App\Support\ChannelFilter;
use App\Support\LaporanCache;
use App\Support\LaporanFilter;
use App\Support\LaporanTicketQuery;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Response;

class IncomingReportsController extends Controller
{
    use BuildsLaporanListPayload, RendersRolePage;

    /**
     * Daftar laporan masuk dengan paginasi dan pencarian.
     */
    public function index(Request $request): Response
    {
        $filter = new LaporanFilter($request, 'semua', 10);

        // Whitelist filter
        $allowedFilters = ['semua', 'belum_dibaca', 'pengaduan', 'aspirasi', 'permintaan', 'permintaan_informasi', 'respon_awal', 'respon_substantif', 'berkadar_pengawasan', 'ditandai', 'internal_unsent', 'kedaluwarsa', 'tanpa_pic', 'tanpa_pic_kosong'];
        if (! in_array($filter->tab, $allowedFilters, true)) {
            $filter->tab = 'semua';
        }

        $frontendFilterKey = ($filter->tab === 'permintaan_informasi') ? 'permintaan' : $filter->tab;

        // Query utama daftar tiket laporan masuk (kecuali tiket yang diinput manual dari admin dan yang sudah selesai)
        $baseQueryBuilder = fn () => LaporanTicketQuery::activeList($filter)
            ->filterByChannels($filter->channels)
            ->when($filter->tab !== 'semua', function ($q) use ($filter) {
                $q->applyTabFilter($filter->tab);
            })
            // Tautan banner "Pengiriman balasan tertunda" di dashboard admin.
            ->when($request->query('delivery') === 'attention', function ($q): void {
                $cutoff = now()->subMinutes(DeliveryStatus::thresholdMinutes());

                $q->whereHas('responses.socialDelivery', function ($social) use ($cutoff): void {
                    $social->where(function ($status) use ($cutoff): void {
                        $status->where('status', 'failed')
                            ->orWhere(fn ($p) => $p->where('status', 'pending')
                                ->whereRaw('COALESCE(queued_at, created_at) < ?', [$cutoff]))
                            ->orWhere(fn ($p) => $p->where('status', 'sending')
                                ->whereRaw('COALESCE(last_attempt_at, updated_at) < ?', [$cutoff]));
                    });
                });
            });

        $fetchTickets = function () use ($baseQueryBuilder, $filter) {
            return $baseQueryBuilder()
                ->withExists(['responses as has_dm_responses' => fn ($q) => $q->where('channel_type', 'dm')->where('is_echo', false)])
                ->orderByRaw('COALESCE(last_reopened_at, updated_at, created_at) DESC')
                ->paginate($filter->perPage)
                ->withQueryString()
                ->through(fn (Ticket $ticket) => $this->laporanListTicket($ticket));
        };

        // Filter tanggapan bermasalah tidak di-cache agar daftar normal tidak
        // ikut terfilter pada permintaan berikutnya.
        $roleKey = $request->user()?->role?->value ?? 'guest';

        if ($filter->search === '' && $request->query('delivery') !== 'attention') {
            $isRecent = ($filter->isSemuaWaktu || (Carbon::parse($filter->to)->isToday() || Carbon::parse($filter->to)->isCurrentMonth()));
            $ttl = $isRecent ? 60 : 3600;
            $tickets = LaporanCache::remember(
                'incoming-reports',
                'list',
                [...$filter->toCacheParams(), 'role' => $roleKey],
                $ttl,
                $fetchTickets,
            );
        } else {
            $tickets = $fetchTickets();
        }

        // Pastikan path pagination selalu mengikuti route aktif (operator vs admin).
        $tickets->withPath($request->url());

        // Agregat counts per tab mengikuti rentang tanggal, TIDAK mengikuti search/tab
        $countParams = ['tab_counts', 'from' => $filter->from, 'to' => $filter->to, 'channels' => $filter->channels];
        $fetchCounts = function () use ($filter) {
            $countBaseQuery = Ticket::query()
                ->where('source_app', '!=', 'admin')
                ->where('status', '!=', 'selesai')
                ->filterByChannels($filter->channels)
                ->when(! $filter->isSemuaWaktu && $filter->from && $filter->to, function ($q) use ($filter) {
                    $q->where('created_at', '>=', $filter->from.' 00:00:00')
                        ->where('created_at', '<=', $filter->to.' 23:59:59');
                });

            $countsData = (clone $countBaseQuery)
                ->selectRaw("
                    COUNT(*) as semua,
                    SUM(CASE WHEN is_read = 0 THEN 1 ELSE 0 END) as belum_dibaca,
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

            $tanpaPicCount = (clone $countBaseQuery)->withoutActivePic()->count();
            $tanpaPicKosongCount = (clone $countBaseQuery)->withoutPic()->count();
            $internalUnsentCount = (clone $countBaseQuery)->withUnsentInternalResponse()->count();

            return [
                'semua' => (int) ($countsData->semua ?? 0),
                'tanpa_pic' => $tanpaPicCount,
                'tanpa_pic_kosong' => $tanpaPicKosongCount,
                'belum_dibaca' => (int) ($countsData->belum_dibaca ?? 0),
                'pengaduan' => (int) ($countsData->pengaduan ?? 0),
                'aspirasi' => (int) ($countsData->aspirasi ?? 0),
                'permintaan' => (int) ($countsData->permintaan ?? 0),
                'respon_awal' => (int) ($countsData->respon_awal ?? 0),
                'respon_substantif' => (int) ($countsData->respon_substantif ?? 0),
                'berkadar_pengawasan' => (int) ($countsData->berkadar_pengawasan ?? 0),
                'ditandai' => (int) ($countsData->ditandai ?? 0),
                'internal_unsent' => $internalUnsentCount,
                'kedaluwarsa' => (int) ($countsData->kedaluwarsa ?? 0),
            ];
        };

        $counts = LaporanCache::remember('incoming-reports', 'counts', $countParams, 60, $fetchCounts);

        return $this->renderPage($request, 'incoming-reports/index', [
            'tickets' => $tickets,
            'channels' => ChannelFilter::tree(),
            'filters' => $filter->toFilterProps($frontendFilterKey),
            'counts' => $counts,
            'activeAssignmentMode' => app(AssignmentModeService::class)->current()->value,
        ]);
    }

    /**
     * Detail satu laporan berdasarkan ticket_number.
     *
     * ticket_number mengandung slash (contoh: L-1400/092026/0001)
     * sehingga dikirim sebagai catch-all parameter dari route.
     */
    public function show(Request $request, string $ticketNumber): Response|RedirectResponse
    {
        $fromMyReports = $request->query('origin') === 'my-reports';

        // Redirect nomor tiket lama yang sudah digabung ke tiket akar (tidak 404).
        $maybeMerged = Ticket::withTrashed()
            ->where('ticket_number', $ticketNumber)
            ->first(['id', 'ticket_number', 'merged_into_id']);

        if ($maybeMerged !== null && $maybeMerged->merged_into_id !== null) {
            $rootTicket = Ticket::query()->find($maybeMerged->merged_into_id, ['id', 'ticket_number']);
            if ($rootTicket !== null) {
                $targetRoutePrefix = ($request->user()?->isAdmin() ?? false) ? 'dashboard.admin' : 'dashboard.operator';

                return redirect()->route("{$targetRoutePrefix}.incoming-reports.show", [
                    'ticketNumber' => $rootTicket->ticket_number,
                ]);
            }
        }

        $ticket = Ticket::with([
            'channel',
            'creator',
            'flaggedBy',
            'assignedTo',
            'attachments',
            'assignmentLogs.fromUser',
            'assignmentLogs.toUser',
            'assignmentLogs.performer',
            'responses' => fn ($query) => $query->orderBy('created_at')->orderBy('id')->with(['user', 'attachments', 'socialDelivery']),
        ])
            ->where('ticket_number', $ticketNumber)
            ->firstOrFail();

        // Detail yang dibuka dari Laporan Saya tidak boleh menampilkan tiket
        // milik operator lain meskipun URL dimanipulasi.
        if ($fromMyReports) {
            abort_unless((int) $ticket->assigned_to === (int) $request->user()?->id, 404);
        }

        // Tandai sudah dibaca
        if (! $ticket->is_read) {
            $ticket->update(['is_read' => true]);
        }

        $user = $request->user();
        $isAdmin = $user?->isAdmin() ?? false;

        $originParam = $request->query('origin');
        $resolvedFrom = match (true) {
            $originParam === 'my-reports' && ! $isAdmin => 'my-reports',
            $originParam === 'completed' => 'completed-reports',
            $originParam === 'incoming' || $originParam === 'incoming-reports' => 'incoming-reports',
            ! $isAdmin && $user !== null && (int) $ticket->assigned_to === (int) $user->id && $ticket->status !== 'selesai' => 'my-reports',
            default => 'incoming-reports',
        };

        $replyDelivery = $user
            ? app(ReplyDeliveryPolicy::class)->propsFor($user, $ticket)
            : ['mode' => 'disabled', 'on_duty_name' => null, 'reason' => null];

        // Tombol Balas dan komposer memakai keputusan server yang sama, supaya
        // operator bertugas hari ini tidak disembunyikan hanya karena bukan PIC.
        $canReply = $replyDelivery['mode'] !== 'disabled';
        $canClaim = $user?->can('claim', $ticket) ?? false;
        $canFilterDelivery = $user !== null
            && $user->isOperator()
            && app(ReplyDeliveryPolicy::class)->isOnDutyToday($user);

        $instagramThreadService = app(InstagramThreadService::class);
        $routePrefix = $isAdmin ? 'dashboard.admin' : 'dashboard.operator';
        $instagramThread = $instagramThreadService->forTicket($ticket, $routePrefix);
        if ($ticket->socialPlatform() === 'instagram') {
            $ticket->setRelation('responses', $instagramThreadService->threadResponses($ticket));
        }

        return $this->renderPage($request, 'incoming-reports/show/index', [
            'from' => $resolvedFrom,
            'can' => [
                'edit' => false,
                'delete' => false,
                'reply' => $canReply,
                'claim' => $canClaim,
                'reassign' => $isAdmin,
                'view_assignment_history' => $isAdmin,
                'filter_delivery' => $canFilterDelivery,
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
            'can_claim' => $canClaim,
            'claimedBy' => $ticket->assignedTo?->name,
            'claimed_by' => $ticket->assignedTo?->name,
            'claim_block_reason' => $canClaim ? null : $this->claimBlockReason($user, $ticket),
            'can_deliver' => $replyDelivery['mode'] === 'deliver',
            'replyDisabledReason' => $replyDelivery['reason'] ?? null,
            'reply_disabled_reason' => $replyDelivery['reason'] ?? null,
            'replyDelivery' => $replyDelivery,
            'privateReply' => app(PrivateReplyEligibility::class)->forTicket($ticket),
            'replyChannels' => app(ReplyChannelResolver::class)->resolve($ticket),
            'youtubeConnected' => $ticket->socialPlatform() === 'youtube' ? app(YouTubeOAuthService::class)->isConnected() : null,
            'instagramThread' => $instagramThread,
            'ticket' => $this->ticketPayload($ticket),
        ]);
    }

    private function claimBlockReason(?User $user, Ticket $ticket): ?string
    {
        if ($user === null) {
            return null;
        }

        if ($ticket->assigned_to !== null) {
            return 'Tiket sudah diambil oleh '.($ticket->assignedTo?->name ?? 'operator lain').'.';
        }

        if (app(AssignmentModeService::class)->current() !== AssignmentMode::Claim) {
            return 'Mode penanganan saat ini bukan Ambil Tiket.';
        }

        return null;
    }

    /**
     * Perbarui data tiket (hanya admin).
     */
    public function update(UpdateTicketRequest $request, string $ticketNumber): RedirectResponse
    {
        $ticket = Ticket::where('ticket_number', $ticketNumber)
            ->visibleTo($request->user())
            ->firstOrFail();

        $ticket->update([
            'reporter_name' => $request->validated('reporter_name'),
            'reporter_email' => $request->validated('reporter_email'),
            'reporter_wa' => $request->validated('reporter_wa'),
            'title' => $request->validated('title'),
            'content' => $request->validated('content'),
        ]);

        app(TicketCacheInvalidator::class)->invalidateDashboard();

        return back()->with('flash', [
            'success' => 'Laporan berhasil diperbarui.',
        ]);
    }

    /**
     * Hapus tiket beserta lampiran dan data terkait (hanya admin).
     */
    public function destroy(Request $request, string $ticketNumber): RedirectResponse
    {
        if (! $request->user()?->isAdmin()) {
            abort(403);
        }

        $ticket = Ticket::with(['attachments', 'responses.attachments'])
            ->where('ticket_number', $ticketNumber)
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

        app(TicketCacheInvalidator::class)->invalidateDashboard();

        $routePrefix = $request->user()->role->value === 'admin' ? 'dashboard.admin' : 'dashboard.operator';

        return redirect()->route("{$routePrefix}.incoming-reports.index")
            ->with('flash', [
                'success' => 'Laporan berhasil dihapus.',
            ]);
    }

    /**
     * Sinkronkan ulang seluruh thread komentar Instagram untuk satu tiket.
     */
    public function syncThread(
        Request $request,
        Ticket $ticket,
        InstagramThreadSyncService $syncService,
        InstagramDmSyncService $dmSyncService,
    ): RedirectResponse {
        $user = $request->user();
        abort_unless(
            $user !== null && Ticket::query()->visibleTo($user)->whereKey($ticket->id)->exists(),
            403
        );

        if ($ticket->socialPlatform() !== 'instagram') {
            return back()->with('flash', [
                'error' => 'Sinkronisasi thread hanya tersedia untuk laporan Instagram.',
            ]);
        }

        $result = $syncService->syncTicketThread($ticket, $user);

        if ($result['locked']) {
            return back()->with('flash', [
                'info' => 'Sinkronisasi thread sedang berjalan, silakan coba sesaat lagi.',
            ]);
        }

        $dmCreated = 0;
        $dmAppended = 0;
        $dmOk = false;
        try {
            $dmResult = $dmSyncService->sync(since: null, dryRun: false, actor: $user);
            if ($dmResult['ok']) {
                $dmOk = true;
                $dmCreated = (int) ($dmResult['created'] ?? 0);
                $dmAppended = (int) ($dmResult['appended'] ?? 0);
            }
        } catch (\Throwable) {
            // Jangan gagalkan sinkronisasi komentar jika sinkronisasi DM tidak tersedia.
        }

        if (! $result['ok'] && ! $dmOk) {
            return back()->with('flash', [
                'error' => 'Gagal menyinkronkan thread Instagram. Periksa koneksi atau token Instagram.',
            ]);
        }

        $added = $result['own_synced'] + $result['other_synced'];
        $deleted = $result['deleted'];
        $parts = [];
        if ($added > 0) {
            $parts[] = "{$added} komentar baru";
        }
        if ($deleted > 0) {
            $parts[] = "{$deleted} komentar ditandai dihapus";
        }
        if ($dmCreated > 0) {
            $parts[] = "{$dmCreated} tiket DM baru";
        }
        if ($dmAppended > 0) {
            $parts[] = "{$dmAppended} pesan DM baru";
        }

        $message = $parts !== []
            ? 'Thread Instagram berhasil disinkronkan ('.implode(', ', $parts).').'
            : 'Thread Instagram sudah mutakhir.';

        return back()->with('flash', [
            'success' => $message,
        ]);
    }
}
