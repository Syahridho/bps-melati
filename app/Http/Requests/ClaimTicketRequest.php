<?php

namespace App\Http\Requests;

use App\Models\Ticket;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Otorisasi dasar klaim: hanya operator aktif dan tersedia.
 *
 * Pemeriksaan mode aktif, status terbuka, dan PIC kosong dilakukan di
 * controller/service agar pesan yang diterima pengguna spesifik
 * ("Mode ... bukan Ambil Tiket", "Tiket sudah diambil oleh X").
 */
class ClaimTicketRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        $ticket = $this->route('ticket');

        return $ticket instanceof Ticket
            && $user !== null
            && $user->isOperator()
            && $user->is_active
            && $user->is_available
            && ! $user->trashed();
    }

    public function rules(): array
    {
        return [];
    }
}
