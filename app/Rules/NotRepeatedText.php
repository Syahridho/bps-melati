<?php

namespace App\Rules;

use App\Support\SystemUiTextDetector;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Menolak teks yang berisi potongan berulang (tempelan ganda panjang maupun
 * pengulangan berurutan >= 4x untuk blok pendek).
 *
 * Ini hanya lapisan pengaman: akar masalah tetap harus diperbaiki di sumbernya.
 * Deteksi ada di App\Support\SystemUiTextDetector agar payload tanggapan
 * (`source_flagged`) dan validasi memakai aturan yang sama.
 */
class NotRepeatedText implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value)) {
            return;
        }

        if (SystemUiTextDetector::isRepeatedText($value)) {
            $fail('Pesan tanggapan terdeteksi berisi potongan teks yang berulang. Periksa kembali isi balasan sebelum mengirim.');
        }
    }
}
