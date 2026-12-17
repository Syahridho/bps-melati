<?php

namespace App\Services\Social;

class SocialMessageSplitter
{
    /**
     * Pecah teks panjang berdasarkan jumlah karakter (mis. batas komentar Instagram 2.200 karakter).
     *
     * @return list<string>
     */
    public static function splitByChars(string $text, int $maxChars = 2200): array
    {
        return self::split($text, $maxChars, 'chars');
    }

    /**
     * Pecah teks panjang berdasarkan jumlah byte UTF-8 (mis. batas DM Instagram 1.000 byte).
     *
     * @return list<string>
     */
    public static function splitByBytes(string $text, int $maxBytes = 1000): array
    {
        return self::split($text, $maxBytes, 'bytes');
    }

    /**
     * @return list<string>
     */
    private static function split(string $text, int $limit, string $mode): array
    {
        $normalized = trim($text);
        if ($normalized === '') {
            return [];
        }

        if (self::measure($normalized, $mode) <= $limit) {
            return [$normalized];
        }

        // Sisakan ruang untuk penanda "99/99 " (maks ~8 karakter).
        $prefixReserve = 8;
        $chunkLimit = max(20, $limit - $prefixReserve);
        $rawChunks = self::chunkText($normalized, $chunkLimit, $mode);

        if (count($rawChunks) <= 1) {
            return [$normalized];
        }

        $total = count($rawChunks);
        $numbered = [];
        foreach ($rawChunks as $index => $chunk) {
            $prefix = ($index + 1)."/{$total} ";
            $numbered[] = $prefix.$chunk;
        }

        return $numbered;
    }

    /**
     * @return list<string>
     */
    private static function chunkText(string $text, int $limit, string $mode): array
    {
        $chunks = [];
        $remaining = $text;

        while ($remaining !== '') {
            if (self::measure($remaining, $mode) <= $limit) {
                $chunks[] = $remaining;
                break;
            }

            $cut = self::findBestBreak($remaining, $limit, $mode);
            $part = trim(mb_substr($remaining, 0, $cut));
            if ($part === '') {
                $part = mb_substr($remaining, 0, max(1, $cut));
            }
            $chunks[] = $part;
            $remaining = ltrim(mb_substr($remaining, mb_strlen($part)));
        }

        return $chunks;
    }

    private static function findBestBreak(string $text, int $limit, string $mode): int
    {
        $charLen = mb_strlen($text);
        $maxCharIndex = $mode === 'chars' ? min($limit, $charLen) : self::maxCharsWithinBytes($text, $limit);
        $window = mb_substr($text, 0, $maxCharIndex);

        $separators = ["\n\n", "\n", '. ', '! ', '? ', ' '];
        $minAcceptable = (int) floor($maxCharIndex * 0.4);

        foreach ($separators as $sep) {
            $pos = mb_strrpos($window, $sep);
            if ($pos !== false && $pos >= $minAcceptable) {
                $offset = in_array($sep, ['. ', '! ', '? '], true) ? 1 : 0;

                return $pos + $offset;
            }
        }

        return max(1, $maxCharIndex);
    }

    private static function maxCharsWithinBytes(string $text, int $maxBytes): int
    {
        if (strlen($text) <= $maxBytes) {
            return mb_strlen($text);
        }

        $truncated = mb_strcut($text, 0, $maxBytes, 'UTF-8');

        return max(1, mb_strlen($truncated));
    }

    private static function measure(string $text, string $mode): int
    {
        return $mode === 'bytes' ? strlen($text) : mb_strlen($text);
    }
}
