<?php

use App\Models\Channel;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function redistributeTicket(array $overrides = []): Ticket
{
    static $counter = 0;
    $counter++;

    $channel = Channel::firstOrCreate(
        ['slug' => 'website'],
        ['name' => 'Website', 'sort_order' => 1, 'is_active' => true]
    );

    return Ticket::create(array_merge([
        'ticket_number' => 'L-1400/112026/'.str_pad((string) (9000 + $counter), 4, '0', STR_PAD_LEFT),
        'period' => '2026-11',
        'sequence' => 9000 + $counter,
        'classification' => 'pengaduan',
        'title' => 'Laporan tanpa PIC '.$counter,
        'channel_id' => $channel->id,
        'content' => 'Isi laporan untuk pengujian pembagian.',
        'status' => 'baru',
        'source_app' => 'web',
    ], $overrides));
}

test('laporan tanpa PIC dibagi merata ke operator terpilih', function () {
    $admin = User::factory()->admin()->create();
    $operators = User::factory()->count(3)->operator()->create();

    foreach (range(1, 7) as $index) {
        redistributeTicket(['title' => "Tiket {$index}"]);
    }

    $this->actingAs($admin)
        ->post(route('settings.assignment.redistribute'), [
            'operator_ids' => $operators->pluck('id')->all(),
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect(Ticket::where('assigned_to', $operators[0]->id)->count())->toBe(3)
        ->and(Ticket::where('assigned_to', $operators[1]->id)->count())->toBe(2)
        ->and(Ticket::where('assigned_to', $operators[2]->id)->count())->toBe(2)
        ->and(Ticket::whereNull('assigned_to')->count())->toBe(0)
        ->and(Ticket::whereNull('assigned_at')->count())->toBe(0);

    $this->assertDatabaseHas('ticket_assignment_logs', [
        'action' => 'redistributed',
        'to_user_id' => $operators[0]->id,
        'performed_by' => $admin->id,
    ]);

    $this->assertDatabaseHas('audit_logs', [
        'event_type' => 'ticket.assignment_bulk_redistributed',
        'actor_id' => $admin->id,
    ]);
});

test('laporan selesai, laporan ber PIC, dan laporan input data tidak ikut dibagi', function () {
    $admin = User::factory()->admin()->create();
    $operator = User::factory()->operator()->create();
    $existingPic = User::factory()->operator()->create();

    $completed = redistributeTicket(['status' => 'selesai']);
    $alreadyAssigned = redistributeTicket(['assigned_to' => $existingPic->id, 'assigned_at' => now()]);
    $inputData = redistributeTicket(['source_app' => 'admin', 'created_by' => $admin->id]);
    $eligible = redistributeTicket(['title' => 'Laporan aktif tanpa PIC']);

    $this->actingAs($admin)
        ->post(route('settings.assignment.redistribute'), [
            'operator_ids' => [$operator->id],
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect($eligible->fresh()->assigned_to)->toBe($operator->id)
        ->and($completed->fresh()->assigned_to)->toBeNull()
        ->and($alreadyAssigned->fresh()->assigned_to)->toBe($existingPic->id)
        ->and($inputData->fresh()->assigned_to)->toBeNull()
        ->and($eligible->fresh()->assigned_at)->not->toBeNull();
});

test('operator tim dan operator nonaktif ditolak oleh validasi', function () {
    $admin = User::factory()->admin()->create();
    $operatorTim = User::factory()->create(['role' => 'operator_tim']);
    $inactive = User::factory()->create(['role' => 'operator', 'is_active' => false]);
    redistributeTicket();

    $this->actingAs($admin)
        ->post(route('settings.assignment.redistribute'), [
            'operator_ids' => [$operatorTim->id],
        ])
        ->assertSessionHasErrors('operator_ids.0');

    $this->actingAs($admin)
        ->post(route('settings.assignment.redistribute'), [
            'operator_ids' => [$inactive->id],
        ])
        ->assertSessionHasErrors('operator_ids.0');

    expect(Ticket::whereNull('assigned_to')->count())->toBe(1);
});

test('operator yang tidak dipilih tidak menerima laporan', function () {
    $admin = User::factory()->admin()->create();
    $selected = User::factory()->count(2)->operator()->create();
    $notSelected = User::factory()->operator()->create();

    foreach (range(1, 4) as $index) {
        redistributeTicket(['title' => "Tiket {$index}"]);
    }

    $this->actingAs($admin)
        ->post(route('settings.assignment.redistribute'), [
            'operator_ids' => $selected->pluck('id')->all(),
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect(Ticket::where('assigned_to', $selected[0]->id)->count())->toBe(2)
        ->and(Ticket::where('assigned_to', $selected[1]->id)->count())->toBe(2)
        ->and(Ticket::where('assigned_to', $notSelected->id)->count())->toBe(0);
});

test('pembagian gagal bila daftar operator kosong', function () {
    $admin = User::factory()->admin()->create();
    redistributeTicket();

    $this->actingAs($admin)
        ->post(route('settings.assignment.redistribute'), [
            'operator_ids' => [],
        ])
        ->assertSessionHasErrors('operator_ids');

    expect(Ticket::whereNull('assigned_to')->count())->toBe(1);
});

test('hanya admin yang dapat membagi laporan dan melihat status', function () {
    $operator = User::factory()->operator()->create();
    redistributeTicket();

    $this->actingAs($operator)
        ->post(route('settings.assignment.redistribute'), [
            'operator_ids' => [$operator->id],
        ])
        ->assertForbidden();

    $this->actingAs($operator)
        ->get(route('settings.assignment.redistribute.status'))
        ->assertForbidden();

    expect(Ticket::whereNull('assigned_to')->count())->toBe(1);
});

test('endpoint status mengembalikan jumlah laporan tanpa PIC', function () {
    $admin = User::factory()->admin()->create();
    redistributeTicket();
    redistributeTicket();

    $this->actingAs($admin)
        ->getJson(route('settings.assignment.redistribute.status'))
        ->assertOk()
        ->assertJson([
            'state' => 'idle',
            'unassigned_count' => 2,
        ]);
});
