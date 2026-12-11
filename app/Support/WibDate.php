<?php

namespace App\Support;

use DateTimeInterface;
use Illuminate\Support\Carbon;

class WibDate
{
    public const TIMEZONE = 'Asia/Jakarta';

    /**
     * Parse timestamp apa pun (ISO 8601 dengan offset, Unix timestamp, DateTime)
     * dan konversi ke timezone aplikasi (Asia/Jakarta / WIB).
     */
    public static function parse(mixed $value): Carbon
    {
        $tz = (string) config('app.timezone', self::TIMEZONE);
        if ($tz === '') {
            $tz = self::TIMEZONE;
        }

        if ($value instanceof Carbon) {
            return $value->copy()->setTimezone($tz);
        }

        if ($value instanceof DateTimeInterface) {
            return Carbon::instance($value)->setTimezone($tz);
        }

        if (is_int($value) || (is_string($value) && ctype_digit(trim($value)))) {
            return Carbon::createFromTimestampUTC((int) $value)->setTimezone($tz);
        }

        if (is_string($value) && trim($value) !== '') {
            return Carbon::parse($value)->setTimezone($tz);
        }

        return now()->setTimezone($tz);
    }

    /**
     * Format tanggal ke format Indonesia lengkap berakhiran "WIB".
     */
    public static function format(mixed $value): string
    {
        return self::parse($value)
            ->timezone(self::TIMEZONE)
            ->locale('id')
            ->translatedFormat('l, d F Y \p\u\k\u\l H.i').' WIB';
    }
}
