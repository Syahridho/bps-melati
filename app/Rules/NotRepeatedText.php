<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Menolak teks yang berisi satu potongan yang diulang berturut-turut lebih dari
 * tiga kali (mis. tempelan ganda atau isian otomatis yang rusak).
 *
 * Ini hanya lapisan pengaman: akar masalah tetap harus diperbaiki di sumbernya.
 */
class NotRepeatedText implements ValidationRule
{
    /** Panjang minimal potongan yang diperiksa (karakter). */
    private const MIN_BLOCK_LENGTH = 2;

    /** Panjang maksimal potongan yang diperiksa (karakter). */
    private const MAX_BLOCK_LENGTH = 250;

    /** Jumlah pengulangan berurutan yang masih dianggap wajar. */
    private const MAX_REPETITIONS = 3;

    /** Batas panjang teks yang diperiksa; selaras dengan batas validasi pesan. */
    private const MAX_LENGTH = 5000;

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value)) {
            return;
        }

        $text = mb_substr($value, 0, self::MAX_LENGTH);

        $pattern = sprintf(
            '/(.{%d,%d}?)\1{%d,}/su',
            self::MIN_BLOCK_LENGTH,
            self::MAX_BLOCK_LENGTH,
            self::MAX_REPETITIONS,
        );

        if (! preg_match($pattern, $text, $matches)) {
            return;
        }

        // Pengulangan tanda baca/spasi saja (mis. garis pemisah) bukan indikasi bug.
        if (! preg_match('/[\p{L}\p{N}]/u', $matches[1])) {
            return;
        }

        $fail('Pesan tanggapan terdeteksi berisi potongan teks yang berulang. Periksa kembali isi balasan sebelum mengirim.');
    }
}
