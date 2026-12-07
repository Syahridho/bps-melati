<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Menutup tiket yang dijawab petugas tapi tidak dijawab pelapor.
// onOneServer() aman karena CACHE_STORE memakai Redis.
Schedule::command('tickets:auto-close')
    ->everyFifteenMinutes()
    ->timezone('Asia/Jakarta')
    ->onOneServer()
    ->withoutOverlapping(10)
    ->onFailure(function (string $message): void {
        Log::error('Jadwal tickets:auto-close gagal dijalankan.', ['message' => $message]);
    });

// Jaring pengaman untuk sesi yang ditinggalkan browser tanpa logout.
Schedule::command('sessions:cleanup')->everyMinute()->withoutOverlapping();

// Terapkan perubahan mode penanganan laporan yang sudah dijadwalkan admin.
Schedule::command('settings:apply-assignment-mode')
    ->everyMinute()
    ->timezone('Asia/Jakarta')
    ->onOneServer()
    ->withoutOverlapping(5)
    ->onFailure(function (string $message): void {
        Log::error('Jadwal settings:apply-assignment-mode gagal dijalankan.', ['message' => $message]);
    });

// Audit log autentikasi dipangkas sesuai retensi config.
Schedule::command('auth:prune-logs')->dailyAt('02:15');

// Snapshot metrik Horizon setiap 5 menit untuk grafik di dashboard.
Schedule::command('horizon:snapshot')->everyFiveMinutes();

// Impor komentar media sosial resmi BPS Riau menjadi tiket Input Data.
foreach (['youtube', 'facebook', 'instagram'] as $platform) {
    Schedule::command("social:import {$platform}")
        ->everyFiveMinutes()
        ->timezone('Asia/Jakarta')
        ->onOneServer()
        ->withoutOverlapping(5)
        ->onFailure(function (string $message) use ($platform): void {
            Log::error("Jadwal social:import {$platform} gagal dijalankan.", ['message' => $message]);
        });
}

// Heartbeat worker/scheduler untuk banner & endpoint kesehatan antrean admin.
Schedule::command('queue:heartbeat')
    ->everyMinute()
    ->withoutOverlapping(2);

// Beri tahu admin sekali per tanggapan yang macet dikirim ke kanal.
Schedule::command('social:mark-stuck-replies')
    ->everyMinute()
    ->onOneServer()
    ->withoutOverlapping(2);

// Ingatkan admin bila operator piket hari ini belum login melewati toleransi.
Schedule::command('duty:notify-missing-logins')
    ->weekdays()
    ->between('07:30', '17:00')
    ->everyFiveMinutes()
    ->timezone('Asia/Jakarta')
    ->onOneServer()
    ->withoutOverlapping(5);
