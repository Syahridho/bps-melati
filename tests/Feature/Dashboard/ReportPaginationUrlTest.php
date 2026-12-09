<?php

use App\Models\Channel;
use App\Models\Ticket;
use App\Models\User;
use App\Support\LaporanCache;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

function seedPaginationTickets(int $count, array $overrides = []): void
{
    $channel = Channel::firstOrCreate(
        ['slug' => 'website'],
        ['name' => 'Website', 'sort_order' => 1, 'is_active' => true]
    );

    for ($i = 1; $i <= $count; $i++) {
        Ticket::create(array_merge([
            'ticket_number' => 'L-1400/122026/'.fake()->unique()->numerify('8###'),
            'period' => '2026-12',
            'sequence' => fake()->unique()->numberBetween(1000, 99999),
            'classification' => 'pengaduan',
            'title' => "Laporan Uji Paginasi {$i}",
            'channel_id' => $channel->id,
            'content' => "Isi laporan uji paginasi {$i}.",
            'status' => 'baru',
            'assignment_mode' => 'claim',
            'source_app' => 'web',
        ], $overrides));
    }
}

/**
 * Ambil seluruh URL non-null dari prop `tickets.links`.
 *
 * @param  array<int, array{url: string|null, label: string, active: bool}>  $links
 * @return list<string>
 */
function nonNullPaginationUrls(array $links): array
{
    return array_values(array_filter(array_map(
        static fn (array $link): ?string => $link['url'] ?? null,
        $links,
    )));
}

beforeEach(function () {
    LaporanCache::invalidate();
});

test('operator incoming reports pagination links stay on operator prefix even after admin warms cache', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $operator = User::factory()->create(['role' => 'operator']);

    seedPaginationTickets(15);

    // Admin membuka halaman lebih dulu sehingga cache terisi.
    $this->actingAs($admin)
        ->get(route('dashboard.admin.incoming-reports.index'))
        ->assertOk()
        ->assertInertia(function (Assert $page): void {
            $page->where('tickets.last_page', 2);
            $links = nonNullPaginationUrls($page->toArray()['props']['tickets']['links']);
            expect($links)->not->toBeEmpty();
            foreach ($links as $url) {
                expect($url)->toContain('/dashboard/admin/incoming-reports')
                    ->not->toContain('/dashboard/operator/');
            }
        });

    // Operator membuka halaman yang sama: link pagination wajib memakai prefix operator.
    $this->actingAs($operator)
        ->get(route('dashboard.operator.incoming-reports.index'))
        ->assertOk()
        ->assertInertia(function (Assert $page): void {
            $page->where('tickets.last_page', 2);
            $links = nonNullPaginationUrls($page->toArray()['props']['tickets']['links']);
            expect($links)->not->toBeEmpty();
            foreach ($links as $url) {
                expect($url)->toContain('/dashboard/operator/incoming-reports')
                    ->not->toContain('/dashboard/admin/');
            }
        });

    // Operator dapat membuka halaman 2 tanpa 403, dan route admin tetap 403.
    $this->actingAs($operator)
        ->get(route('dashboard.operator.incoming-reports.index', ['page' => 2]))
        ->assertOk();

    $this->actingAs($operator)
        ->get(route('dashboard.admin.incoming-reports.index', ['page' => 2]))
        ->assertForbidden();
});

test('admin incoming reports pagination links stay on admin prefix even after operator warms cache', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $operator = User::factory()->create(['role' => 'operator']);

    seedPaginationTickets(15);

    $this->actingAs($operator)
        ->get(route('dashboard.operator.incoming-reports.index'))
        ->assertOk();

    $this->actingAs($admin)
        ->get(route('dashboard.admin.incoming-reports.index'))
        ->assertOk()
        ->assertInertia(function (Assert $page): void {
            $links = nonNullPaginationUrls($page->toArray()['props']['tickets']['links']);
            expect($links)->not->toBeEmpty();
            foreach ($links as $url) {
                expect($url)->toContain('/dashboard/admin/incoming-reports')
                    ->not->toContain('/dashboard/operator/');
            }
        });
});

test('incoming reports pagination preserves query string filters for operator and admin', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $operator = User::factory()->create(['role' => 'operator']);

    seedPaginationTickets(15, ['classification' => 'pengaduan', 'title' => 'Pengaduan Khusus']);

    $query = [
        'tab' => 'pengaduan',
        'q' => 'Khusus',
        'per_page' => 10,
        'from' => 'semua',
        'to' => 'semua',
    ];

    $this->actingAs($operator)
        ->get(route('dashboard.operator.incoming-reports.index', $query))
        ->assertOk()
        ->assertInertia(function (Assert $page): void {
            $links = nonNullPaginationUrls($page->toArray()['props']['tickets']['links']);
            expect($links)->not->toBeEmpty();
            foreach ($links as $url) {
                expect($url)->toContain('/dashboard/operator/incoming-reports')
                    ->toContain('tab=pengaduan')
                    ->toContain('q=Khusus')
                    ->toContain('per_page=10');
            }
        });

    $this->actingAs($admin)
        ->get(route('dashboard.admin.incoming-reports.index', $query))
        ->assertOk()
        ->assertInertia(function (Assert $page): void {
            $links = nonNullPaginationUrls($page->toArray()['props']['tickets']['links']);
            expect($links)->not->toBeEmpty();
            foreach ($links as $url) {
                expect($url)->toContain('/dashboard/admin/incoming-reports')
                    ->toContain('tab=pengaduan')
                    ->toContain('q=Khusus')
                    ->toContain('per_page=10');
            }
        });
});

test('completed reports, input data, and my reports pagination links match active role prefix', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $operator = User::factory()->create(['role' => 'operator']);

    seedPaginationTickets(16, [
        'status' => 'selesai',
        'completed_at' => now(),
    ]);
    seedPaginationTickets(12, [
        'source_app' => 'admin',
        'status' => 'baru',
    ]);
    seedPaginationTickets(12, [
        'assigned_to' => $operator->id,
        'assigned_at' => now(),
        'status' => 'baru',
    ]);

    // Completed Reports: admin dulu lalu operator
    $this->actingAs($admin)
        ->get(route('dashboard.admin.completed-reports.index', ['from' => 'semua', 'to' => 'semua']))
        ->assertOk()
        ->assertInertia(function (Assert $page): void {
            $links = nonNullPaginationUrls($page->toArray()['props']['tickets']['links']);
            foreach ($links as $url) {
                expect($url)->toContain('/dashboard/admin/completed-reports')
                    ->not->toContain('/dashboard/operator/');
            }
        });

    $this->actingAs($operator)
        ->get(route('dashboard.operator.completed-reports.index', ['from' => 'semua', 'to' => 'semua']))
        ->assertOk()
        ->assertInertia(function (Assert $page): void {
            $links = nonNullPaginationUrls($page->toArray()['props']['tickets']['links']);
            foreach ($links as $url) {
                expect($url)->toContain('/dashboard/operator/completed-reports')
                    ->not->toContain('/dashboard/admin/');
            }
        });

    $this->actingAs($operator)
        ->get(route('dashboard.operator.completed-reports.index', ['from' => 'semua', 'to' => 'semua', 'page' => 2]))
        ->assertOk();

    // Input Data: admin dan operator
    $this->actingAs($operator)
        ->get(route('dashboard.operator.input-data.index'))
        ->assertOk()
        ->assertInertia(function (Assert $page): void {
            $links = nonNullPaginationUrls($page->toArray()['props']['tickets']['links']);
            foreach ($links as $url) {
                expect($url)->toContain('/dashboard/operator/input-data')
                    ->not->toContain('/dashboard/admin/');
            }
        });

    $this->actingAs($operator)
        ->get(route('dashboard.operator.input-data.index', ['page' => 2]))
        ->assertOk();

    // Laporan Saya: operator
    $this->actingAs($operator)
        ->get(route('dashboard.operator.my-reports.index'))
        ->assertOk()
        ->assertInertia(function (Assert $page): void {
            $links = nonNullPaginationUrls($page->toArray()['props']['tickets']['links']);
            foreach ($links as $url) {
                expect($url)->toContain('/dashboard/operator/my-reports')
                    ->not->toContain('/dashboard/admin/');
            }
        });

    $this->actingAs($operator)
        ->get(route('dashboard.operator.my-reports.index', ['page' => 2]))
        ->assertOk();
});
