<?php

use App\Models\Channel;
use App\Models\Setting;
use App\Models\Ticket;
use App\Models\User;

beforeEach(function () {
    $this->apiKey = config('app.api_key', 'melati-secret-api-key');
    $this->channel = Channel::firstOrCreate(
        ['slug' => 'website'],
        ['name' => 'Website', 'sort_order' => 1, 'is_active' => true]
    );
});

function ratingApiTicket(Channel $channel, string $ticketNumber, string $accessCode): Ticket
{
    return Ticket::create([
        'ticket_number' => $ticketNumber,
        'period' => '2026-11',
        'sequence' => (int) substr($ticketNumber, -3),
        'classification' => 'pengaduan',
        'title' => 'Laporan uji rating API',
        'channel_id' => $channel->id,
        'content' => 'Isi laporan untuk pengujian penilaian pelapor via API.',
        'access_code' => $accessCode,
        'status' => 'respon_substantif',
        'source_app' => 'android',
    ]);
}

test('endpoint status rating mengembalikan true saat fitur aktif', function () {
    Setting::set('rating_enabled', '1');

    $response = $this->withHeader('X-API-KEY', $this->apiKey)
        ->getJson('/api/settings/rating');

    $response->assertOk()
        ->assertJson([
            'success' => true,
            'data' => ['rating_enabled' => true],
        ]);

    expect((string) $response->headers->get('Cache-Control'))->toContain('no-store');
});

test('endpoint status rating mengembalikan false saat fitur nonaktif', function () {
    Setting::set('rating_enabled', '0');

    $this->withHeader('X-API-KEY', $this->apiKey)
        ->getJson('/api/settings/rating')
        ->assertOk()
        ->assertJsonPath('data.rating_enabled', false);
});

test('perubahan setting oleh admin langsung terlihat pada endpoint status', function () {
    $admin = User::factory()->admin()->create();
    Setting::set('rating_enabled', '0');

    $this->withHeader('X-API-KEY', $this->apiKey)
        ->getJson('/api/settings/rating')
        ->assertJsonPath('data.rating_enabled', false);

    $this->actingAs($admin)
        ->patch(route('settings.notification.rating'), ['rating_enabled' => true])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $this->withHeader('X-API-KEY', $this->apiKey)
        ->getJson('/api/settings/rating')
        ->assertOk()
        ->assertJsonPath('data.rating_enabled', true);

    $this->actingAs($admin)
        ->patch(route('settings.notification.rating'), ['rating_enabled' => false])
        ->assertRedirect();

    $this->withHeader('X-API-KEY', $this->apiKey)
        ->getJson('/api/settings/rating')
        ->assertJsonPath('data.rating_enabled', false);
});

test('menutup laporan saat rating nonaktif mengabaikan rating dan komentar tanpa error', function () {
    Setting::set('rating_enabled', '0');

    $accessCode = 'rating-off-access-code';
    $ticket = ratingApiTicket($this->channel, 'L-1400/112026/901', $accessCode);

    $this->withHeader('X-API-KEY', $this->apiKey)
        ->postJson("/api/check/{$ticket->ticket_number}/complete", [
            'access_code' => $accessCode,
            'rating' => 9,
            'comment' => 'Komentar yang harus diabaikan',
        ])
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.rating', null)
        ->assertJsonPath('data.rating_comment', null);

    $ticket->refresh();

    expect($ticket->status)->toBe('selesai')
        ->and($ticket->rating)->toBeNull()
        ->and($ticket->rating_comment)->toBeNull()
        ->and($ticket->rated_at)->toBeNull();
});

test('menutup laporan saat rating aktif menyimpan rating dan komentar', function () {
    Setting::set('rating_enabled', '1');

    $accessCode = 'rating-on-access-code';
    $ticket = ratingApiTicket($this->channel, 'L-1400/112026/902', $accessCode);

    $this->withHeader('X-API-KEY', $this->apiKey)
        ->postJson("/api/check/{$ticket->ticket_number}/complete", [
            'access_code' => $accessCode,
            'rating' => 4,
            'comment' => 'Pelayanan cepat dan ramah',
        ])
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.rating', 4)
        ->assertJsonPath('data.rating_comment', 'Pelayanan cepat dan ramah');

    $ticket->refresh();

    expect($ticket->status)->toBe('selesai')
        ->and($ticket->rating)->toBe(4)
        ->and($ticket->rating_comment)->toBe('Pelayanan cepat dan ramah')
        ->and($ticket->rated_at)->not->toBeNull();
});

test('rating di luar rentang 1 sampai 5 ditolak saat fitur aktif', function () {
    Setting::set('rating_enabled', '1');

    $accessCode = 'rating-invalid-access-code';
    $ticket = ratingApiTicket($this->channel, 'L-1400/112026/903', $accessCode);

    $this->withHeader('X-API-KEY', $this->apiKey)
        ->postJson("/api/check/{$ticket->ticket_number}/complete", [
            'access_code' => $accessCode,
            'rating' => 6,
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors('rating');

    expect($ticket->fresh()->status)->not->toBe('selesai');
});

test('detail cek laporan menyertakan rating_enabled', function () {
    Setting::set('rating_enabled', '1');

    $ticket = ratingApiTicket($this->channel, 'L-1400/112026/904', 'rating-detail-access-code');

    $this->withHeader('X-API-KEY', $this->apiKey)
        ->getJson("/api/check/{$ticket->ticket_number}")
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.rating_enabled', true);
});

test('endpoint status rating membutuhkan api key', function () {
    $this->getJson('/api/settings/rating')
        ->assertStatus(401)
        ->assertJson([
            'success' => false,
            'message' => 'Unauthorized. Invalid or missing API key.',
        ]);
});
