<?php

use App\Enums\EmailStatus;
use App\Models\Channel;
use App\Models\Ticket;
use App\Models\TicketResponse;
use App\Models\User;
use App\Support\LaporanCache;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

it('filters incoming reports by internal_unsent with accurate count and excludes delivered internal or public-only responses', function () {
    $operator = User::factory()->create(['role' => 'operator', 'is_active' => true]);

    $webChannel = Channel::query()->firstOrCreate(['slug' => 'website'], ['name' => 'Website', 'is_active' => true]);
    $igChannel = Channel::query()->firstOrCreate(['slug' => 'sosial-media-instagram'], ['name' => 'Instagram', 'is_active' => true]);

    // 1. Tiket A: punya catatan internal belum terkirim -> HARUS muncul.
    $ticketA = Ticket::create([
        'ticket_number' => 'P-1400/122026/A001',
        'period' => '2026-12',
        'sequence' => 1,
        'classification' => 'pengaduan',
        'title' => 'Laporan Internal Pending',
        'channel_id' => $webChannel->id,
        'content' => 'Isi laporan A.',
        'access_code' => 'CODEA001',
        'status' => 'baru',
        'source_app' => 'web',
    ]);
    $internalPending = TicketResponse::create([
        'ticket_id' => $ticketA->id,
        'user_id' => $operator->id,
        'type' => 'respon_substantif',
        'is_internal' => true,
        'message' => 'Ringkasan AI internal belum dikirim.',
        'email_status' => EmailStatus::Skipped,
    ]);

    // 2. Tiket B: punya catatan internal yang SUDAH dikirim ke pelapor -> TIDAK muncul.
    $ticketB = Ticket::create([
        'ticket_number' => 'P-1400/122026/B002',
        'period' => '2026-12',
        'sequence' => 2,
        'classification' => 'pengaduan',
        'title' => 'Laporan Internal Sudah Dikirim',
        'channel_id' => $igChannel->id,
        'content' => 'Isi laporan B.',
        'access_code' => 'CODEB002',
        'status' => 'respon_awal',
        'source_app' => 'social_instagram',
    ]);
    $internalSentSource = TicketResponse::create([
        'ticket_id' => $ticketB->id,
        'user_id' => $operator->id,
        'type' => 'respon_substantif',
        'is_internal' => true,
        'message' => 'Draft internal B.',
        'email_status' => EmailStatus::Skipped,
    ]);
    TicketResponse::create([
        'ticket_id' => $ticketB->id,
        'source_response_id' => $internalSentSource->id,
        'user_id' => $operator->id,
        'type' => 'respon_substantif',
        'is_internal' => false,
        'message' => 'Sudah dikirim ke pelapor B.',
        'email_status' => EmailStatus::Sent,
        'sent_at' => now(),
    ]);

    // 3. Tiket C: hanya punya tanggapan non-internal -> TIDAK muncul.
    $ticketC = Ticket::create([
        'ticket_number' => 'P-1400/122026/C003',
        'period' => '2026-12',
        'sequence' => 3,
        'classification' => 'aspirasi',
        'title' => 'Laporan Publik Saja',
        'channel_id' => $webChannel->id,
        'content' => 'Isi laporan C.',
        'access_code' => 'CODEC003',
        'status' => 'respon_awal',
        'source_app' => 'web',
    ]);
    TicketResponse::create([
        'ticket_id' => $ticketC->id,
        'user_id' => $operator->id,
        'type' => 'respon_awal',
        'is_internal' => false,
        'message' => 'Balasan publik langsung.',
        'email_status' => EmailStatus::Sent,
        'sent_at' => now(),
    ]);

    LaporanCache::invalidate();

    DB::enableQueryLog();
    $this->actingAs($operator)
        ->get(route('dashboard.operator.incoming-reports.index', ['filter' => 'internal_unsent']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('filters.filter', 'internal_unsent')
            ->where('counts.internal_unsent', 1)
            ->has('tickets.data', 1)
            ->where('tickets.data.0.ticket_number', 'P-1400/122026/A001')
        );
    $queriesCount = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($queriesCount)->toBeLessThan(20);

    // Simulasikan pengiriman catatan internal Tiket A -> hilang dari tab dan counter turun menjadi 0.
    TicketResponse::create([
        'ticket_id' => $ticketA->id,
        'source_response_id' => $internalPending->id,
        'user_id' => $operator->id,
        'type' => 'respon_substantif',
        'is_internal' => false,
        'message' => 'Ringkasan dikirim ke pelapor.',
        'email_status' => EmailStatus::Sent,
        'sent_at' => now(),
    ]);
    LaporanCache::invalidate();

    $this->actingAs($operator)
        ->get(route('dashboard.operator.incoming-reports.index', ['filter' => 'internal_unsent']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('counts.internal_unsent', 0)
            ->has('tickets.data', 0)
        );
});
