<?php

use App\Enums\UserRole;
use App\Models\Channel;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;

use function Pest\Laravel\actingAs;

uses(RefreshDatabase::class);

function makeFilteredMyReport(User $pic, Channel $channel, array $overrides = []): Ticket
{
    static $seq = 1;
    $n = $seq++;

    return Ticket::create(array_merge([
        'ticket_number' => 'I-1400/122026/MR'.sprintf('%04d', $n),
        'period' => '2026-12',
        'sequence' => $n,
        'classification' => 'pengaduan',
        'title' => 'Laporan MR '.$n,
        'channel_id' => $channel->id,
        'reporter_name' => 'Pelapor '.$n,
        'content' => 'Isi laporan '.$n,
        'status' => 'baru',
        'source_app' => 'social_youtube',
        'assigned_to' => $pic->id,
        'assignment_mode' => 'round_robin',
    ], $overrides));
}

test('my-reports filters by channel, expands parent channel, and updates tab counts', function () {
    $op = User::factory()->create(['role' => UserRole::Operator]);

    $socialParent = Channel::firstOrCreate(['slug' => 'test-sosial-media'], ['name' => 'Sosial Media Test', 'sort_order' => 1, 'is_active' => true]);
    $youtube = Channel::firstOrCreate(['slug' => 'test-youtube'], ['parent_id' => $socialParent->id, 'name' => 'YouTube Test', 'sort_order' => 1, 'is_active' => true]);
    $instagram = Channel::firstOrCreate(['slug' => 'test-instagram'], ['parent_id' => $socialParent->id, 'name' => 'Instagram Test', 'sort_order' => 2, 'is_active' => true]);
    $website = Channel::firstOrCreate(['slug' => 'test-website'], ['name' => 'Website Test', 'sort_order' => 2, 'is_active' => true]);

    $tYt = makeFilteredMyReport($op, $youtube, ['classification' => 'aspirasi', 'title' => 'Aspirasi YouTube']);
    $tIg = makeFilteredMyReport($op, $instagram, ['classification' => 'pengaduan', 'title' => 'Pengaduan IG']);
    $tWeb = makeFilteredMyReport($op, $website, ['classification' => 'pengaduan', 'title' => 'Pengaduan Web']);

    // 1. Filter kanal anak (YouTube)
    actingAs($op)
        ->get(route('dashboard.operator.my-reports.index', ['channels' => [$youtube->id]]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('dashboard/operator/my-reports/index')
            ->has('channels')
            ->where('filters.channels', [$youtube->id])
            ->where('tickets.total', 1)
            ->where('tickets.data.0.id', $tYt->id)
            ->where('counts.semua', 1)
            ->where('counts.aspirasi', 1)
            ->where('counts.pengaduan', 0)
        );

    // 2. Filter kanal induk (Sosial Media) mencakup YouTube + Instagram, tidak Website
    actingAs($op)
        ->get(route('dashboard.operator.my-reports.index', ['channels' => [$socialParent->id]]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('tickets.total', 2)
            ->where('counts.semua', 2)
            ->where('counts.aspirasi', 1)
            ->where('counts.pengaduan', 1)
        );
});

test('my-reports combines channel, date range, status tab, and search while enforcing PIC isolation', function () {
    $opA = User::factory()->create(['role' => UserRole::Operator]);
    $opB = User::factory()->create(['role' => UserRole::Operator]);

    $youtube = Channel::firstOrCreate(['slug' => 'test-youtube-2'], ['name' => 'YouTube Test 2', 'sort_order' => 1, 'is_active' => true]);
    $instagram = Channel::firstOrCreate(['slug' => 'test-instagram-2'], ['name' => 'Instagram Test 2', 'sort_order' => 2, 'is_active' => true]);

    $match = makeFilteredMyReport($opA, $youtube, [
        'classification' => 'aspirasi',
        'title' => 'Usulan data kemiskinan',
    ]);
    $match->forceFill(['created_at' => '2026-12-05 10:00:00'])->save();

    $otherTab = makeFilteredMyReport($opA, $youtube, [
        'classification' => 'pengaduan',
        'title' => 'Usulan lain beda tab',
    ]);
    $otherTab->forceFill(['created_at' => '2026-12-05 10:00:00'])->save();

    $outOfRange = makeFilteredMyReport($opA, $youtube, [
        'classification' => 'aspirasi',
        'title' => 'Usulan luar rentang tanggal',
    ]);
    $outOfRange->forceFill(['created_at' => '2026-11-01 10:00:00'])->save();

    $otherChannel = makeFilteredMyReport($opA, $instagram, [
        'classification' => 'aspirasi',
        'title' => 'Usulan beda kanal',
    ]);
    $otherChannel->forceFill(['created_at' => '2026-12-05 10:00:00'])->save();

    // Milik opB — tidak boleh pernah muncul walau ada manipulasi param
    $otherPic = makeFilteredMyReport($opB, $youtube, [
        'classification' => 'aspirasi',
        'title' => 'Usulan milik operator lain',
    ]);
    $otherPic->forceFill(['created_at' => '2026-12-05 10:00:00'])->save();

    actingAs($opA)
        ->get(route('dashboard.operator.my-reports.index', [
            'channels' => [$youtube->id],
            'from' => '2026-12-01',
            'to' => '2026-12-10',
            'tab' => 'aspirasi',
            'q' => 'kemiskinan',
            'assigned_to' => $opB->id,
            'pic' => $opB->id,
        ]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('tickets.total', 1)
            ->where('tickets.data.0.id', $match->id)
            // Counts mengikuti tanggal + kanal + PIC (bukan search/tab)
            ->where('counts.semua', 2)
            ->where('counts.aspirasi', 1)
            ->where('counts.pengaduan', 1)
        );
});

test('my-reports ignores invalid channel ids without error and preserves filter query string on pagination', function () {
    $op = User::factory()->create(['role' => UserRole::Operator]);
    $youtube = Channel::firstOrCreate(['slug' => 'test-youtube-3'], ['name' => 'YouTube Test 3', 'sort_order' => 1, 'is_active' => true]);

    for ($i = 0; $i < 12; $i++) {
        makeFilteredMyReport($op, $youtube);
    }

    // Invalid channel id diabaikan tanpa 500
    actingAs($op)
        ->get(route('dashboard.operator.my-reports.index', ['channels' => ['abc', 999999]]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('filters.channels', [])
            ->where('tickets.total', 12)
        );

    // Pagination mempertahankan filter
    actingAs($op)
        ->get(route('dashboard.operator.my-reports.index', [
            'channels' => [$youtube->id],
            'per_page' => 10,
            'page' => 2,
        ]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('tickets.current_page', 2)
            ->where('tickets.data', fn ($items) => count($items) === 2)
            ->where('filters.channels', [$youtube->id])
        );
});

test('my-reports works with array cache fallback without redis', function () {
    config(['cache.default' => 'array']);
    Cache::setDefaultDriver('array');

    $op = User::factory()->create(['role' => UserRole::Operator]);
    $youtube = Channel::firstOrCreate(['slug' => 'test-youtube-3'], ['name' => 'YouTube Test 3', 'sort_order' => 1, 'is_active' => true]);
    $t = makeFilteredMyReport($op, $youtube);

    actingAs($op)
        ->get(route('dashboard.operator.my-reports.index', ['channels' => [$youtube->id]]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('tickets.total', 1)
            ->where('tickets.data.0.id', $t->id)
        );
});
