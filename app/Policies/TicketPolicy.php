<?php

namespace App\Policies;

use App\Enums\AssignmentMode;
use App\Models\Ticket;
use App\Models\User;
use App\Services\AssignmentModeService;

class TicketPolicy
{
    /**
     * Aturan balas terpusat untuk semua jalur (web, API, kanal lain).
     *
     * Perilaku mengikuti mode yang tersimpan pada tiket, bukan mode global.
     */
    public function reply(User $user, Ticket $ticket): bool
    {
        // Status selesai tetap ditangani ReplyToTicket agar pesan 409-nya
        // konsisten; policy ini hanya mengatur siapa yang boleh membalas.
        if ($user->isAdmin()) {
            return true;
        }

        // PIC tiket (termasuk pembuat Input Data) selalu berhak membalas tiketnya sendiri.
        if ($ticket->assigned_to !== null && (int) $ticket->assigned_to === (int) $user->id) {
            return true;
        }

        if (! $user->isOperator()) {
            return false;
        }

        // Mode claim yang belum diambil: operator harus klaim dulu.
        if ($ticket->assignment_mode === AssignmentMode::Claim->value && $ticket->assigned_to === null) {
            return false;
        }

        // Tiket ber-PIC hanya boleh dibalas PIC atau admin.
        if ($ticket->assigned_to !== null) {
            return false;
        }

        // Mode free, atau tiket round robin tanpa kandidat operator.
        return true;
    }

    /**
     * Klaim mengikuti mode AKTIF saat ini, bukan mode yang tercatat saat
     * laporan dibuat. Laporan lama tanpa PIC tetap dapat diambil setelah admin
     * mengaktifkan mode Claim, tanpa mengubah data massal.
     */
    public function claim(User $user, Ticket $ticket): bool
    {
        return $user->is_active
            && $user->is_available
            && ! $user->trashed()
            && $user->isOperator()
            && $ticket->status !== 'selesai'
            // Klaim berlaku untuk tiket yang dibuat pada mode Claim, atau saat
            // mode aktif saat ini Claim (laporan lama tanpa PIC).
            && (
                $ticket->assignment_mode === AssignmentMode::Claim->value
                || app(AssignmentModeService::class)->current() === AssignmentMode::Claim
            )
            && $ticket->assigned_to === null;
    }

    public function reassign(User $user, Ticket $ticket): bool
    {
        return $user->isAdmin();
    }

    public function viewAssignmentHistory(User $user, Ticket $ticket): bool
    {
        return $user->isAdmin();
    }
}
