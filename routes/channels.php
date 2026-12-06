<?php

use App\Models\Ticket;
use App\Models\User;
use Illuminate\Support\Facades\Broadcast;

/**
 * Kanal privat per pengguna. Dipakai antara lain oleh notifikasi
 * `.ticket.reply.from.reporter` (toast "Balasan baru dari pelapor") dan
 * `.session.terminated` / `.login.attempt.blocked`.
 *
 * Hanya pemilik id yang boleh berlangganan dan akunnya harus masih aktif —
 * scoping role/tiket dihitung di server saat event disiarkan
 * (lihat App\Events\TicketReplyFromReporter::broadcastOn()).
 */
Broadcast::channel('App.Models.User.{id}', function (User $user, int $id) {
    return (int) $user->id === (int) $id && $user->is_active === true;
});

/**
 * Kanal privat per pengguna: hanya akun tersebut yang boleh berlangganan.
 * Dipakai SessionTerminated dan LoginAttemptBlocked.
 */
Broadcast::channel('user.{userId}', function (User $user, int $userId) {
    if ((int) $user->id !== $userId) {
        return false;
    }

    // Akun nonaktif tidak boleh punya sesi aktif sama sekali.
    return $user->is_active === true;
});

/**
 * Presence channel detail tiket — dipakai halaman Laporan Masuk / Input Data.
 * Hanya admin & operator aktif yang boleh masuk. Return array (bukan true)
 * karena presence channel butuh data anggota untuk `.here()` di frontend.
 */
Broadcast::channel('ticket.{ticketId}', function (User $user, int $ticketId) {
    if (! (($user->isAdmin() || $user->isOperator() || $user->isOperatorTim()) && $user->is_active === true)) {
        return false;
    }

    if (! Ticket::whereKey($ticketId)->exists()) {
        return false;
    }

    return [
        'id' => $user->id,
        'name' => $user->name,
        'role' => $user->role->value,
    ];
});

/**
 * Private channel untuk halaman daftar. Scope dibatasi agar tidak ada kanal
 * liar yang bisa dik subscribing dari sisi klien.
 */
Broadcast::channel('inbox.{scope}', function (User $user, string $scope) {
    if (! in_array($scope, ['incoming-reports'], true)) {
        return false;
    }

    return ($user->isAdmin() || $user->isOperator()) && $user->is_active === true;
});

/**
 * Presence channel global untuk melacak pengguna online secara realtime.
 * Diikuti oleh semua pengguna terautentikasi (admin, operator, operator_tim).
 * HANYA mengembalikan id pengguna agar tidak ada kebocoran data.
 */
Broadcast::channel('online-users', function (User $user) {
    if (! $user->is_active) {
        return false;
    }

    return [
        'id' => $user->id,
    ];
});

/**
 * Private channel admin untuk pembaruan realtime data pengguna & operator (mis. login terakhir).
 * Hanya role admin yang diizinkan.
 */
Broadcast::channel('admin.operators', function (User $user) {
    return $user->isAdmin() && $user->is_active;
});

/**
 * Private channel admin untuk aliran log audit realtime (event AuditLogCreated).
 * Hanya role admin aktif yang diizinkan berlangganan.
 */
Broadcast::channel('audit.log', function (User $user) {
    return $user->isAdmin() && $user->is_active;
});

/**
 * Private channel dashboard admin untuk pembaruan realtime kartu statistik, grafik, dan laporan terbaru.
 * Hanya role admin aktif yang diizinkan.
 */
Broadcast::channel('dashboard.admin', function (User $user) {
    return $user->isAdmin() && $user->is_active === true;
});

/**
 * Private channel papan Jadwal Operator. Admin dan operator aktif boleh
 * berlangganan; payload event hanya sinyal reload, bukan data pribadi.
 */
Broadcast::channel('duty.schedule', function (User $user) {
    return ($user->isAdmin() || $user->isOperator()) && $user->is_active === true;
});

/**
 * Private channel admin untuk pembaruan realtime daftar laporan (flag, pengawasan, create, update).
 * Hanya role admin yang diizinkan menerima semua perubahan laporan.
 */
Broadcast::channel('laporan.admin', function (User $user) {
    return $user->isAdmin() && $user->is_active;
});

/**
 * Private channel operator untuk pembaruan realtime daftar laporan miliknya.
 * Hanya operator yang bersangkutan (berdasarkan actor atau pembuat tiket) yang diizinkan.
 */
Broadcast::channel('laporan.operator.{userId}', function (User $user, int $userId) {
    if (! ($user->isOperator() || $user->isOperatorTim())) {
        return false;
    }

    return (int) $user->id === (int) $userId && $user->is_active === true;
});

/**
 * Alias kanal privat operator (nama pendek) untuk konsistensi dengan pola
 * `operator.{userId}` yang dipakai sidebar badge realtime.
 */
Broadcast::channel('operator.{userId}', function (User $user, int $userId) {
    if (! ($user->isAdmin() || $user->isOperator() || $user->isOperatorTim())) {
        return false;
    }

    return (int) $user->id === (int) $userId && $user->is_active === true;
});

/**
 * Kanal privat staf (admin, operator, operator_tim) untuk pembaruan pengaturan.
 */
foreach (['staff', 'settings', 'settings.staff', 'dashboard.staff'] as $staffChannel) {
    Broadcast::channel($staffChannel, function (User $user) {
        return ($user->isAdmin() || $user->isOperator() || $user->isOperatorTim()) && $user->is_active === true;
    });
}
