<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class MeaningfulPublicReplyText implements ValidationRule
{
    public const ERROR_MESSAGE = 'Pesan terlihat bukan kalimat balasan. Periksa kembali isi pesan.';

    public static function isInvalid(string $value): bool
    {
        $trimmed = trim($value);
        if ($trimmed === '') {
            return true;
        }

        // Tolak pesan yang hanya terdiri dari satu token tanpa spasi (mis. nilai header / path)
        // atau tidak mengandung huruf sama sekali.
        if (preg_match('/\s/u', $trimmed) !== 1) {
            return true;
        }

        return preg_match('/\p{L}/u', $trimmed) !== 1;
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value)) {
            $fail(self::ERROR_MESSAGE);

            return;
        }

        if (self::isInvalid($value)) {
            $fail(self::ERROR_MESSAGE);
        }
    }
}
