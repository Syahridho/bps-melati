<?php

use App\Models\Channel;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

function makeNavContextTicket(array $overrides = []): Ticket
{
    $channel = Channel::firstOrCreate(
        ['slug' => 'website'],
        ['name' => 'Website', 'sort_order' => 1, 'is_active' => true]
    );

    return Ticket::create(array_merge([
        'ticket_number' => 'A-1400/122026/'.fake()->unique()->numerify('7###'),
        'period' => '2026-12',
        'sequence' => fake()->unique()->numberBetween(1000, 99999),
        'classification' => 'aspirasi',
        'title' => 'Laporan Uji Konteks Navigasi',
        'channel_id' => $channel->id,
        'content' => 'Isi laporan uji konteks navigasi.',
        'status' => 'baru',
        'assignment_mode' => 'claim',
        'source_app' => 'web',
    ], $overrides));
}

test('operator detail page resolves from prop for explicit origin and active pic fallback', function () {
    $operator = User::factory()->create(['role' => 'operator']);
    $otherOperator = User::factory()->create(['role' => 'operator']);

    $ownActive = makeNavContextTicket([
        'assigned_to' => $operator->id,
        'assigned_at' => now(),
        'status' => 'baru',
    ]);
    $otherActive = makeNavContextTicket([
        'assigned_to' => $otherOperator->id,
        'assigned_at' => now(),
        'status' => 'baru',
    ]);
    $ownCompleted = makeNavContextTicket([
        'assigned_to' => $operator->id,
        'assigned_at' => now(),
        'status' => 'selesai',
        'completed_at' => now(),
    ]);

    // 1. Dibuka dengan origin=my-reports -> from = my-reports
    $this->actingAs($operator)
        ->get(route('dashboard.operator.incoming-reports.show', [
            'ticketNumber' => $ownActive->ticket_number,
            'origin' => 'my-reports',
            'page' => 2,
        ]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('from', 'my-reports'));

    // 2. Dibuka tanpa origin (mis. notifikasi) untuk tiket milik operator aktif -> fallback ke my-reports
    $this->actingAs($operator)
        ->get(route('dashboard.operator.incoming-reports.show', [
            'ticketNumber' => $ownActive->ticket_number,
        ]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('from', 'my-reports'));

    // 3. Dibuka dengan origin tidak valid -> diabaikan, fallback aman
    $this->actingAs($operator)
        ->get(route('dashboard.operator.incoming-reports.show', [
            'ticketNumber' => $otherActive->ticket_number,
            'origin' => 'invalid-origin',
        ]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('from', 'incoming-reports'));

    // 4. Tiket selesai dibuka di completed-reports -> 200 OK
    $this->actingAs($operator)
        ->get(route('dashboard.operator.completed-reports.show', [
            'ticketNumber' => $ownCompleted->ticket_number,
        ]))
        ->assertOk();
});

test('admin detail page never resolves to my-reports even when origin=my-reports is passed', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $ticket = makeNavContextTicket(['assigned_to' => $admin->id, 'assigned_at' => now()]);

    $this->actingAs($admin)
        ->get(route('dashboard.admin.incoming-reports.show', [
            'ticketNumber' => $ticket->ticket_number,
            'origin' => 'my-reports',
        ]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('from', 'incoming-reports'));
});
