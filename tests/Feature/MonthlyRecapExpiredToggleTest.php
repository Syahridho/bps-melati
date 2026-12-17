<?php

use App\Enums\UserRole;
use App\Models\Channel;
use App\Models\Ticket;
use App\Models\TicketSlaBreach;
use App\Models\User;
use App\Support\RekapCache;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-12-17 10:00:00', 'Asia/Jakarta'));
    RekapCache::invalidate();

    $this->admin = User::factory()->create(['role' => UserRole::Admin, 'is_active' => true]);
    $this->operator = User::factory()->create(['role' => UserRole::Operator, 'is_active' => true]);
    $this->channel = Channel::firstOrCreate(['slug' => 'website'], ['name' => 'Website', 'is_active' => true, 'sort_order' => 1]);
});

afterEach(function () {
    Carbon::setTestNow();
});

test('rekap bulanan menghitung tiket yang pernah kedaluwarsa (sekali per tiket walau sudah dibalas) tanpa menambah kolom Jumlah', function () {
    // Tiket 1: pernah kedaluwarsa 2x di ticket_sla_breaches, lalu sudah dibalas (is_expired = false), status proses.
    $ticketReplied = Ticket::create([
        'ticket_number' => 'A-1400/122026/RK01',
        'period' => '2026-12',
        'sequence' => 701,
        'classification' => 'aspirasi',
        'title' => 'Aspirasi pernah kedaluwarsa',
        'channel_id' => $this->channel->id,
        'content' => 'Isi aspirasi.',
        'status' => 'respon_substantif',
        'is_expired' => false,
        'assigned_to' => $this->operator->id,
        'source_app' => 'web',
    ]);

    TicketSlaBreach::create([
        'ticket_id' => $ticketReplied->id,
        'pic_user_id' => $this->operator->id,
        'deadline_at' => now()->subDays(4),
        'expired_at' => now()->subDays(4),
        'responded_at' => now()->subDays(3),
    ]);
    TicketSlaBreach::create([
        'ticket_id' => $ticketReplied->id,
        'pic_user_id' => $this->operator->id,
        'deadline_at' => now()->subDays(2),
        'expired_at' => now()->subDays(2),
        'responded_at' => now()->subDay(),
    ]);

    // Tiket 2: belum pernah kedaluwarsa, status selesai.
    Ticket::create([
        'ticket_number' => 'I-1400/122026/RK02',
        'period' => '2026-12',
        'sequence' => 702,
        'classification' => 'permintaan_informasi',
        'title' => 'Permintaan normal',
        'channel_id' => $this->channel->id,
        'content' => 'Isi permintaan.',
        'status' => 'selesai',
        'is_expired' => false,
        'assigned_to' => $this->operator->id,
        'source_app' => 'web',
    ]);

    RekapCache::invalidate();

    // Default (kedaluwarsa=1): total Jumlah = 2 (TIDAK ditambah kedaluwarsa), total kedaluwarsa = 1.
    $this->actingAs($this->admin)
        ->get(route('dashboard.admin.monthly-recap.index', ['year' => 2026, 'month' => 12]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('kedaluwarsa', '1')
            ->where('showExpired', true)
            ->where('totals.jumlah', 2)
            ->where('totals.kedaluwarsa', 1)
        );

    // Filter status = selesai -> tiket 1 (proses) tidak masuk, sehingga kedaluwarsa = 0 & jumlah = 1.
    $this->actingAs($this->admin)
        ->get(route('dashboard.admin.monthly-recap.index', ['year' => 2026, 'month' => 12, 'status' => 'selesai']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('totals.jumlah', 1)
            ->where('totals.kedaluwarsa', 0)
        );
});

test('opsi Dengan/Tanpa Kedaluwarsa berlaku konsisten di halaman, PDF print, dan export Excel serta memperbaiki keterangan NonPST', function () {
    $ticket = Ticket::create([
        'ticket_number' => 'A-1400/122026/RK03',
        'period' => '2026-12',
        'sequence' => 703,
        'classification' => 'aspirasi',
        'title' => 'Aspirasi kedaluwarsa',
        'channel_id' => $this->channel->id,
        'content' => 'Isi aspirasi.',
        'status' => 'respon_awal',
        'is_expired' => false,
        'assigned_to' => $this->operator->id,
        'source_app' => 'web',
    ]);

    TicketSlaBreach::create([
        'ticket_id' => $ticket->id,
        'pic_user_id' => $this->operator->id,
        'deadline_at' => now()->subDays(2),
        'expired_at' => now()->subDays(2),
        'responded_at' => now()->subDay(),
    ]);

    RekapCache::invalidate();

    // 1. Halaman dengan kedaluwarsa=0
    $this->actingAs($this->admin)
        ->get(route('dashboard.admin.monthly-recap.index', ['year' => 2026, 'month' => 12, 'kedaluwarsa' => '0']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('kedaluwarsa', '0')
            ->where('showExpired', false)
            ->where('totals.jumlah', 1)
        );

    // 2. PDF print: kedaluwarsa=1 -> ada kolom & keterangan Kedaluwarsa, tanpa "= Aspirasi"
    $this->actingAs($this->admin)
        ->get(route('dashboard.admin.monthly-recap.print', ['year' => 2026, 'month' => 12, 'kedaluwarsa' => '1']))
        ->assertOk()
        ->assertSee('Kedaluwarsa')
        ->assertSee('NonPST = Tidak Pelayanan Statistik Terpadu.')
        ->assertDontSee('NonPST = Tidak Pelayanan Statistik Terpadu = Aspirasi');

    // 3. PDF print: kedaluwarsa=0 -> kolom & keterangan Kedaluwarsa hilang sepenuhnya
    $this->actingAs($this->admin)
        ->get(route('dashboard.admin.monthly-recap.print', ['year' => 2026, 'month' => 12, 'kedaluwarsa' => '0']))
        ->assertOk()
        ->assertDontSee('Kedaluwarsa')
        ->assertSee('NonPST = Tidak Pelayanan Statistik Terpadu.');

    // 4. Excel: kedaluwarsa=1 -> header Kedaluwarsa + merge colspan="7"
    $this->actingAs($this->admin)
        ->get(route('dashboard.admin.monthly-recap.excel', ['year' => 2026, 'month' => 12, 'kedaluwarsa' => '1']))
        ->assertOk()
        ->assertSee('Kedaluwarsa')
        ->assertSee('colspan="7"', false);

    // 5. Excel: kedaluwarsa=0 -> header Kedaluwarsa hilang + merge colspan="6"
    $this->actingAs($this->admin)
        ->get(route('dashboard.admin.monthly-recap.excel', ['year' => 2026, 'month' => 12, 'kedaluwarsa' => '0']))
        ->assertOk()
        ->assertDontSee('Kedaluwarsa')
        ->assertSee('colspan="6"', false);
});
