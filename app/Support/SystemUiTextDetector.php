<?php

namespace App\Support;

use App\Models\Ticket;

/**
 * Satu sumber deteksi untuk teks yang tidak boleh dikirim ke pelapor:
 * - teks pemberitahuan/antarmuka sistem yang tidak sengaja tersalin,
 * - nomor laporan berulang tanpa spasi,
 * - potongan teks berulang (tempelan ganda),
 * - isi yang sama persis dengan judul/isi laporan.
 *
 * Dipakai oleh rule validasi dan oleh payload tanggapan (`source_flagged`)
 * agar dialog "Kirim ke pelapor?" tidak mengisi textarea dengan teks rusak.
 */
final class SystemUiTextDetector
{
    /** @var list<string> */
    private const FORBIDDEN_EXACT_TEXTS = [
        'anda bukan operator bertugas hari ini. jawaban anda hanya tersimpan sebagai catatan internal dan tidak dikirim ke pelapor.',
        'pesan tanggapan terdeteksi berisi potongan teks yang berulang. periksa kembali isi balasan sebelum mengirim.',
        'anda tidak memiliki hak untuk mengirim balasan pada laporan ini.',
        'gagal menyimpan tanggapan. silakan coba lagi.',
        'gagal mengirim tanggapan. silakan coba lagi.',
    ];

    /** @var list<string> */
    private const FORBIDDEN_PATTERNS = [
        '/^gagal menyimpan tanggapan \(kode: [a-z0-9]+\)\. silakan coba lagi\.$/u',
    ];

    /** @var list<string> */
    private const COMPOSER_UI_MARKERS = [
        'tambah catatan internal',
        'catatan hanya terlihat oleh petugas di riwayat tanggapan',
        'tanggapan akan dikirim ke pelapor melalui kanal yang tersedia',
        'tuliskan catatan internal untuk riwayat penanganan laporan',
        'tuliskan pesan tanggapan yang akan dikirimkan kepada pelapor',
        'petugas hari ini:',
        'anda bukan operator bertugas hari ini',
    ];

    /** @var list<string> */
    private const COMPOSER_UI_HEADINGS = [
        'tambah catatan internal',
        'catatan hanya terlihat oleh petugas di riwayat tanggapan',
    ];

    private const MIN_DOUBLE_PASTE_LENGTH = 25;

    private const MIN_EXACT_HALF_TOTAL_LENGTH = 20;

    private const MIN_BLOCK_LENGTH = 4;

    private const MAX_BLOCK_LENGTH = 250;

    private const MAX_REPETITIONS = 3;

    private const MAX_LENGTH = 5000;

    public static function isFlaggedForDelivery(string $value, ?Ticket $ticket = null): bool
    {
        if (trim($value) === '') {
            return false;
        }

        if (self::isSystemUiText($value) || self::isRepeatedText($value)) {
            return true;
        }

        if ($ticket !== null) {
            $normalized = self::normalize($value);

            foreach ([$ticket->title, $ticket->content] as $source) {
                $candidate = self::normalize((string) $source);

                if (mb_strlen($candidate) >= self::MIN_EXACT_HALF_TOTAL_LENGTH && $candidate === $normalized) {
                    return true;
                }
            }
        }

        return false;
    }

    public static function isSystemUiText(string $value): bool
    {
        $normalized = self::normalize($value);

        if ($normalized === '') {
            return false;
        }

        if (in_array($normalized, self::FORBIDDEN_EXACT_TEXTS, true)) {
            return true;
        }

        foreach (self::FORBIDDEN_PATTERNS as $pattern) {
            if (preg_match($pattern, $normalized) === 1) {
                return true;
            }
        }

        if (self::isComposerUiText($normalized)) {
            return true;
        }

        if (self::isRepeatedTicketNumber($normalized)) {
            return true;
        }

        return preg_match('#(?:^|\s)(?:https?://\S+)?/dashboard/(?:admin|operator)/incoming-reports/\S*#i', $normalized) === 1
            || preg_match('#^(?:https?://\S+)?/?incoming-reports/\S+$#i', $normalized) === 1;
    }

    /**
     * Tempelan ganda: dua paruh persis sama, blok panjang diulang 2x, blok
     * panjang diulang dengan spasi, atau blok pendek diulang >= 4x.
     */
    public static function isRepeatedText(string $value): bool
    {
        $text = mb_substr($value, 0, self::MAX_LENGTH);
        $trimmed = trim($text);
        $len = mb_strlen($trimmed);

        if ($len >= self::MIN_EXACT_HALF_TOTAL_LENGTH && $len % 2 === 0) {
            $half = intdiv($len, 2);
            $firstHalf = mb_substr($trimmed, 0, $half);

            if ($firstHalf === mb_substr($trimmed, $half) && preg_match('/\p{L}/u', $firstHalf) === 1) {
                return true;
            }
        }

        $doublePattern = sprintf('/(.{%d,%d}?)\1{1,}/su', self::MIN_DOUBLE_PASTE_LENGTH, self::MAX_BLOCK_LENGTH);

        if (preg_match($doublePattern, $text, $doubleMatches) === 1 && preg_match('/\p{L}/u', $doubleMatches[1]) === 1) {
            return true;
        }

        $spacedPattern = sprintf('/(.{%d,%d}?)\s+\1/su', self::MIN_DOUBLE_PASTE_LENGTH, self::MAX_BLOCK_LENGTH);

        if (preg_match($spacedPattern, $text, $spacedMatches) === 1 && preg_match('/\p{L}/u', $spacedMatches[1]) === 1) {
            return true;
        }

        $pattern = sprintf('/(.{%d,%d}?)\1{%d,}/su', self::MIN_BLOCK_LENGTH, self::MAX_BLOCK_LENGTH, self::MAX_REPETITIONS);

        if (! preg_match($pattern, $text, $matches)) {
            return false;
        }

        return preg_match('/\p{L}/u', $matches[1]) === 1;
    }

    private static function normalize(string $value): string
    {
        return mb_strtolower((string) preg_replace('/\s+/u', ' ', trim($value)));
    }

    private static function isComposerUiText(string $normalized): bool
    {
        foreach (self::COMPOSER_UI_HEADINGS as $heading) {
            if (str_starts_with($normalized, $heading)) {
                return true;
            }
        }

        $hits = 0;

        foreach (self::COMPOSER_UI_MARKERS as $marker) {
            if (str_contains($normalized, $marker)) {
                $hits++;

                if ($hits >= 2) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function isRepeatedTicketNumber(string $normalized): bool
    {
        $compact = (string) preg_replace('/\s+/u', '', $normalized);

        return preg_match('#^([a-z]{1,3}-\d{2,6}/\d{4,8}/[a-z0-9]{3,12})(?:\1)+$#u', $compact) === 1;
    }
}
