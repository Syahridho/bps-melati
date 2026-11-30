<?php

use App\Actions\AutoCloseTickets;
use App\Actions\CompleteTicketByReporter;
use App\Models\AuditLog;
use App\Models\Channel;
use App\Models\Setting;
use App\Models\Ticket;
use App\Models\TicketResponse;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;

use function Pest\Laravel\get;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->channel = Channel::firstOrCreate(['slug' => 'website'], ['name' => 'Website', 'is_active' => true]);
    $this->admin = User::factory()->create(['role' => 'admin']);

    Setting::set('auto_close_pengaduan_days', '3');
    Setting::set('auto_close_aspirasi_days', '1');
    Setting::set('auto_close_permintaan_informasi_days', '5');
    Setting::set('rating_enabled', '1');
});

afterEach(function () {
    Carbon::setTestNow();
});

/**
 * Tiket + balasan petugas 5 hari lalu sehingga layak ditutup otomatis
 * (batas pengaduan 3 hari).
 */
function autoCloseRatingTicket(string $ticketNumber = 'L-1400/102026/9001'): Ticket
{
    $ticket = Ticket::create([
        'ticket_number' => $ticketNumber,
        'period' => '2026-10',
        'sequence' => random_int(1000, 999999),
        'classification' => 'pengaduan',
        'title' => 'Tiket uji rating otomatis',
        'channel_id' => test()->channel->id,
        'content' => 'Isi laporan uji rating otomatis.',
        'status' => 'respon_awal',
        'source_app' => 'web',
        'is_read' => true,
    ]);

    $ticket->responses()->create([
        'user_id' => test()->admin->id,
        'type' => 'respon_awal',
        'message' => 'Tanggapan petugas.',
        'sent_at' => now()->subDays(5),
    ]);

    return $ticket->refresh();
}

test('auto close memberi rating 5 otomatis tanpa komentar saat penilaian aktif', function () {
    Carbon::setTestNow(Carbon::parse('2026-10-11 09:00:00'));

    $ticket = autoCloseRatingTicket();

    app(AutoCloseTickets::class)->handle();

    $ticket->refresh();

    expect($ticket->status)->toBe('selesai')
        ->and($ticket->closed_reason)->toBe('auto_close')
        ->and($ticket->rating)->toBe(5)
        ->and($ticket->rating_comment)->toBeNull()
        ->and($ticket->rating_source)->toBe('auto')
        ->and($ticket->rated_at)->not->toBeNull()
        ->and($ticket->rated_at?->equalTo($ticket->completed_at))->toBeTrue();
});

test('audit log penutupan otomatis mencatat rating 5 tanpa komentar', function () {
    Carbon::setTestNow(Carbon::parse('2026-10-11 09:00:00'));

    autoCloseRatingTicket();

    app(AutoCloseTickets::class)->handle();

    $log = AuditLog::where('event_type', 'ticket.auto_closed')->first();

    expect($log)->not->toBeNull()
        ->and($log->meta['closed_reason'])->toBe('auto_close')
        ->and($log->meta['auto_rating_applied'])->toBeTrue()
        ->and($log->meta['rating'])->toBe(5)
        ->and($log->meta)->not->toHaveKey('rating_comment');
});

test('auto close tidak memberi rating saat penilaian pelapor nonaktif', function () {
    Setting::set('rating_enabled', '0');

    Carbon::setTestNow(Carbon::parse('2026-10-11 09:00:00'));

    $ticket = autoCloseRatingTicket();

    app(AutoCloseTickets::class)->handle();

    $ticket->refresh();

    expect($ticket->status)->toBe('selesai')
        ->and($ticket->rating)->toBeNull()
        ->and($ticket->rating_comment)->toBeNull()
        ->and($ticket->rated_at)->toBeNull();
});

test('config rating_ignores_toggle memaksa rating walau penilaian nonaktif', function () {
    Setting::set('rating_enabled', '0');
    config(['auto_close.rating_ignores_toggle' => true]);

    Carbon::setTestNow(Carbon::parse('2026-10-11 09:00:00'));

    $ticket = autoCloseRatingTicket();

    app(AutoCloseTickets::class)->handle();

    $ticket->refresh();

    expect($ticket->rating)->toBe(5)
        ->and($ticket->rating_source)->toBe('auto');
});

test('rating pelapor yang sudah ada tidak ditimpa auto close', function () {
    Carbon::setTestNow(Carbon::parse('2026-10-11 09:00:00'));

    $ticket = autoCloseRatingTicket();
    $ratedAt = now()->subDay();

    $ticket->update([
        'rating' => 4,
        'rating_comment' => 'Sudah bagus sebelumnya',
        'rated_at' => $ratedAt,
        'rating_source' => 'reporter',
    ]);

    app(AutoCloseTickets::class)->handle();

    $ticket->refresh();

    expect($ticket->status)->toBe('selesai')
        ->and($ticket->rating)->toBe(4)
        ->and($ticket->rating_comment)->toBe('Sudah bagus sebelumnya')
        ->and($ticket->rating_source)->toBe('reporter')
        ->and($ticket->rated_at?->equalTo($ratedAt))->toBeTrue();
});

test('penutupan manual oleh pelapor menandai rating_source reporter', function () {
    $rated = autoCloseRatingTicket('L-1400/102026/9002');

    app(CompleteTicketByReporter::class)->handle($rated, 5, 'Pelayanan cepat');
    $rated->refresh();

    expect($rated->status)->toBe('selesai')
        ->and($rated->rating)->toBe(5)
        ->and($rated->rating_comment)->toBe('Pelayanan cepat')
        ->and($rated->rating_source)->toBe('reporter');

    $unrated = autoCloseRatingTicket('L-1400/102026/9003');

    app(CompleteTicketByReporter::class)->handle($unrated, null, null);
    $unrated->refresh();

    expect($unrated->status)->toBe('selesai')
        ->and($unrated->rating)->toBeNull()
        ->and($unrated->rating_comment)->toBeNull()
        ->and($unrated->rating_source)->toBeNull();
});

test('menjalankan auto close dua kali tidak mengubah rating ganda', function () {
    Carbon::setTestNow(Carbon::parse('2026-10-11 09:00:00'));

    $ticket = autoCloseRatingTicket();

    $this->artisan('tickets:auto-close')->assertSuccessful();
    $ticket->refresh();
    $ratedAt = $ticket->rated_at?->toIso8601String();

    $this->artisan('tickets:auto-close')->assertSuccessful();
    $ticket->refresh();

    expect($ticket->rating)->toBe(5)
        ->and($ticket->rating_source)->toBe('auto')
        ->and($ticket->rated_at?->toIso8601String())->toBe($ratedAt)
        ->and(TicketResponse::where('ticket_id', $ticket->id)->where('is_system', true)->count())->toBe(1);
});

test('kegagalan menyimpan rating membatalkan penutupan tiket', function () {
    Carbon::setTestNow(Carbon::parse('2026-10-11 09:00:00'));

    $ticket = autoCloseRatingTicket();

    $failing = new class extends AutoCloseTickets
    {
        protected function saveAutoRating(int $ticketId, Carbon $ratedAt): void
        {
            throw new RuntimeException('Kegagalan simpan rating buatan.');
        }
    };

    expect($failing->closeOne((int) $ticket->id, 3))->toBeFalse();

    $ticket->refresh();

    expect($ticket->status)->toBe('respon_awal')
        ->and($ticket->completed_at)->toBeNull()
        ->and($ticket->rating)->toBeNull()
        ->and($ticket->rating_source)->not->toBe('auto')
        ->and(TicketResponse::where('ticket_id', $ticket->id)->where('is_system', true)->count())->toBe(0);
});

test('halaman /check menampilkan tiket auto closed sebagai selesai dengan rating 5 tanpa komentar', function () {
    Carbon::setTestNow(Carbon::parse('2026-10-11 09:00:00'));

    $ticket = autoCloseRatingTicket();

    get(route('tickets.check', ['ticket_number' => $ticket->ticket_number]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('check/index')
            ->where('ticket.status', 'selesai')
            ->where('ticket.rating', 5)
            ->where('ticket.rating_comment', '')
            ->where('ticket.rated_at', now()->toIso8601String())
        );
});

test('API publik menampilkan tiket auto closed sebagai selesai dengan rating 5 tanpa komentar', function () {
    Carbon::setTestNow(Carbon::parse('2026-10-11 09:00:00'));

    $ticket = autoCloseRatingTicket();

    $this->withHeader('X-API-KEY', config('app.api_key', 'melati-secret-api-key'))
        ->getJson('/api/check/'.$ticket->ticket_number)
        ->assertOk()
        ->assertJsonPath('data.status', 'selesai')
        ->assertJsonPath('data.rating', 5)
        ->assertJsonPath('data.rating_comment', '');
});

test('backfill dry run tidak mengubah data dan force hanya mengisi tiket auto close tanpa rating', function () {
    Carbon::setTestNow(Carbon::parse('2026-10-11 09:00:00'));

    $unrated = Ticket::create([
        'ticket_number' => 'L-1400/102026/9101',
        'period' => '2026-10',
        'sequence' => 9101,
        'classification' => 'pengaduan',
        'title' => 'Auto close lama tanpa rating',
        'channel_id' => $this->channel->id,
        'content' => 'Isi.',
        'status' => 'selesai',
        'closed_reason' => 'auto_close',
        'completed_at' => now()->subDays(2),
        'source_app' => 'web',
    ]);

    $reporterRated = Ticket::create([
        'ticket_number' => 'L-1400/102026/9102',
        'period' => '2026-10',
        'sequence' => 9102,
        'classification' => 'pengaduan',
        'title' => 'Auto close lama sudah dinilai',
        'channel_id' => $this->channel->id,
        'content' => 'Isi.',
        'status' => 'selesai',
        'closed_reason' => 'auto_close',
        'completed_at' => now()->subDays(2),
        'rating' => 4,
        'rated_at' => now()->subDays(2),
        'rating_source' => 'reporter',
        'source_app' => 'web',
    ]);

    $manualClosed = Ticket::create([
        'ticket_number' => 'L-1400/102026/9103',
        'period' => '2026-10',
        'sequence' => 9103,
        'classification' => 'pengaduan',
        'title' => 'Ditutup manual tanpa rating',
        'channel_id' => $this->channel->id,
        'content' => 'Isi.',
        'status' => 'selesai',
        'closed_reason' => 'reporter',
        'completed_at' => now()->subDays(2),
        'source_app' => 'web',
    ]);

    $this->artisan('tickets:backfill-auto-close-rating')->assertSuccessful();

    expect($unrated->fresh()->rating)->toBeNull()
        ->and($unrated->fresh()->rating_source)->not->toBe('auto');

    $this->artisan('tickets:backfill-auto-close-rating --force')->assertSuccessful();

    $unrated->refresh();

    expect($unrated->rating)->toBe(5)
        ->and($unrated->rating_comment)->toBeNull()
        ->and($unrated->rating_source)->toBe('auto')
        ->and($unrated->rated_at?->equalTo($unrated->completed_at))->toBeTrue()
        ->and($reporterRated->fresh()->rating)->toBe(4)
        ->and($reporterRated->fresh()->rating_source)->toBe('reporter')
        ->and($manualClosed->fresh()->rating)->toBeNull()
        ->and($manualClosed->fresh()->rating_source)->not->toBe('auto');
});
