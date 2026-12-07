<?php

namespace App\Rules;

use App\Support\SystemUiTextDetector;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Menolak pesan yang isinya sama dengan teks alert/error antarmuka sistem
 * agar teks UI yang tidak sengaja tersalin tidak tersimpan sebagai isi balasan.
 *
 * Selain teks alert yang persis, nilai yang berasal dari salin-tempel UI juga
 * ditolak: blok judul komposer (mis. "Tambah Catatan Internal" beserta
 * keterangannya) dan nomor laporan yang ditempel berulang tanpa spasi.
 *
 * Deteksi sebenarnya ada di App\Support\SystemUiTextDetector agar payload
 * tanggapan (`source_flagged`) dan validasi memakai aturan yang sama.
 */
class NotSystemUiText implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value)) {
            return;
        }

        if (SystemUiTextDetector::isSystemUiText($value)) {
            $fail('Isi pesan sama dengan teks pemberitahuan sistem. Tuliskan jawaban atau catatan Anda sendiri.');
        }
    }
}
