<?php

use App\Enums\UserRole;
use App\Models\Channel;
use App\Models\Ticket;
use App\Models\TicketSlaBreach;
use App\Models\User;
use App\Support\RekapCache;
use App\Support\RekapReport;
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

test('total kedaluwarsa rekap periodik untuk sebagian bulan cocok dengan penjumlahan rekap bulanan dan tidak menambah Jumlah', function () {
    // Bulan 10: 1 tiket pernah kedaluwarsa (2 breach, sudah dibalas).
    $tOct = Ticket::create([
        'ticket_number' => 'A-1400/102026/PR01',
        'period' => '2026-10',
        'sequence' => 801,
        'classification' => 'aspirasi',
        'title' => 'Oktober kedaluwarsa',
        'channel_id' => $this->channel->id,
        'content' => 'Isi oktober.',
        'status' => 'respon_substantif',
        'is_expired' => false,
        'assigned_to' => $this->operator->id,
        'source_app' => 'web',
    ]);
    TicketSlaBreach::create(['ticket_id' => $tOct->id, 'pic_user_id' => $this->operator->id, 'deadline_at' => now()->subMonths(2), 'expired_at' => now()->subMonths(2), 'responded_at' => now()->subMonths(2)->addHour()]);
    TicketSlaBreach::create(['ticket_id' => $tOct->id, 'pic_user_id' => $this->operator->id, 'deadline_at' => now()->subMonths(2)->addDay(), 'expired_at' => now()->subMonths(2)->addDay(), 'responded_at' => now()->subMonths(2)->addDays(2)]);

    // Bulan 11 (TIDAK dipilih): 1 tiket kedaluwarsa -> tidak boleh masuk ke periodik 10,12.
    $tNov = Ticket::create([
        'ticket_number' => 'A-1400/112026/PR02',
        'period' => '2026-11',
        'sequence' => 802,
        'classification' => 'aspirasi',
        'title' => 'November kedaluwarsa',
        'channel_id' => $this->channel->id,
        'content' => 'Isi november.',
        'status' => 'respon_awal',
        'is_expired' => true,
        'assigned_to' => $this->operator->id,
        'source_app' => 'web',
    ]);
    TicketSlaBreach::create(['ticket_id' => $tNov->id, 'pic_user_id' => $this->operator->id, 'deadline_at' => now()->subMonth(), 'expired_at' => now()->subMonth()]);

    // Bulan 12: 2 tiket (1 pernah kedaluwarsa, 1 normal).
    $tDec1 = Ticket::create([
        'ticket_number' => 'I-1400/122026/PR03',
        'period' => '2026-12',
        'sequence' => 803,
        'classification' => 'permintaan_informasi',
        'title' => 'Desember kedaluwarsa',
        'channel_id' => $this->channel->id,
        'content' => 'Isi desember 1.',
        'status' => 'respon_awal',
        'is_expired' => true,
        'assigned_to' => $this->operator->id,
        'source_app' => 'web',
    ]);
    TicketSlaBreach::create(['ticket_id' => $tDec1->id, 'pic_user_id' => $this->operator->id, 'deadline_at' => now()->subDay(), 'expired_at' => now()->subDay()]);

    Ticket::create([
        'ticket_number' => 'I-1400/122026/PR04',
        'period' => '2026-12',
        'sequence' => 804,
        'classification' => 'permintaan_informasi',
        'title' => 'Desember normal',
        'channel_id' => $this->channel->id,
        'content' => 'Isi desember 2.',
        'status' => 'selesai',
        'is_expired' => false,
        'assigned_to' => $this->operator->id,
        'source_app' => 'web',
    ]);

    RekapCache::invalidate();

    // Hitungan bulanan untuk bulan 10 + bulan 12
    $monthlySumExpired = RekapReport::expiredTotalForPeriods(['2026-10']) + RekapReport::expiredTotalForPeriods(['2026-12']);
    expect($monthlySumExpired)->toBe(2);

    // Rekap periodik untuk months=10,12 harus cocok: jumlah = 3 (1 Okt + 2 Des), kedaluwarsa = 2 (1 Okt + 1 Des).
    $this->actingAs($this->admin)
        ->get(route('dashboard.admin.periodic-recap.index', ['year' => 2026, 'months' => '10,12']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('kedaluwarsa', '1')
            ->where('showExpired', true)
            ->where('totals.jumlah', 3)
            ->where('totals.kedaluwarsa', $monthlySumExpired)
        );
});

test('opsi tampil dan sembunyi Kedaluwarsa berlaku di semua mode (detail & ringkas), PDF print, dan Excel periodik', function () {
    $ticket = Ticket::create([
        'ticket_number' => 'A-1400/122026/PR05',
        'period' => '2026-12',
        'sequence' => 805,
        'classification' => 'aspirasi',
        'title' => 'Uji toggle periodik',
        'channel_id' => $this->channel->id,
        'content' => 'Isi.',
        'status' => 'respon_awal',
        'is_expired' => true,
        'assigned_to' => $this->operator->id,
        'source_app' => 'web',
    ]);
    TicketSlaBreach::create(['ticket_id' => $ticket->id, 'pic_user_id' => $this->operator->id, 'deadline_at' => now()->subDay(), 'expired_at' => now()->subDay()]);
    RekapCache::invalidate();

    foreach (['detail', 'ringkas'] as $mode) {
        // Halaman Inertia kedaluwarsa=0
        $this->actingAs($this->admin)
            ->get(route('dashboard.admin.periodic-recap.index', [
                'year' => 2026,
                'months' => '12',
                'tampilan' => $mode,
                'kedaluwarsa' => '0',
            ]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('kedaluwarsa', '0')
                ->where('showExpired', false)
            );

        // PDF print: tampil vs sembunyi
        $this->actingAs($this->admin)
            ->get(route('dashboard.admin.periodic-recap.print', [
                'year' => 2026,
                'months' => '12',
                'tampilan' => $mode,
                'kedaluwarsa' => '1',
            ]))
            ->assertOk()
            ->assertSee('Kedaluwarsa');

        $this->actingAs($this->admin)
            ->get(route('dashboard.admin.periodic-recap.print', [
                'year' => 2026,
                'months' => '12',
                'tampilan' => $mode,
                'kedaluwarsa' => '0',
            ]))
            ->assertOk()
            ->assertDontSee('Kedaluwarsa');

        // Excel: tampil vs sembunyi + merge colspan menyesuaikan
        $colsPerMonth = $mode === 'ringkas' ? 1 : 4;
        $this->actingAs($this->admin)
            ->get(route('dashboard.admin.periodic-recap.excel', [
                'year' => 2026,
                'months' => '12',
                'tampilan' => $mode,
                'kedaluwarsa' => '1',
            ]))
            ->assertOk()
            ->assertSee('Kedaluwarsa')
            ->assertSee('colspan="'.($colsPerMonth + 3).'"', false);

        $this->actingAs($this->admin)
            ->get(route('dashboard.admin.periodic-recap.excel', [
                'year' => 2026,
                'months' => '12',
                'tampilan' => $mode,
                'kedaluwarsa' => '0',
            ]))
            ->assertOk()
            ->assertDontSee('Kedaluwarsa')
            ->assertSee('colspan="'.($colsPerMonth + 2).'"', false);
    }
});
