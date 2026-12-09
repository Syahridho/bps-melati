<?php

namespace App\Services\Social;

class ReplyTextGuard
{
    /**
     * @param  list<string>  $extraTags
     */
    public function error(
        string $message,
        ?string $platform = 'instagram',
        bool $public = true,
        ?string $primaryTag = null,
        array $extraTags = [],
    ): ?string {
        $text = trim($message);
        if ($text === '') {
            return 'Pesan tanggapan wajib diisi.';
        }

        foreach ((array) config('social_reply.forbidden_patterns', []) as $rule) {
            $pattern = (string) ($rule['pattern'] ?? '');
            if ($pattern === '') {
                continue;
            }

            if (preg_match($pattern, $text) === 1) {
                return (string) ($rule['message'] ?? 'Teks balasan mengandung konten yang tidak diizinkan.');
            }
        }

        $body = $this->stripOwnTags($text, array_merge([$primaryTag], $extraTags));
        if ($body === '') {
            return 'Tuliskan isi balasan, bukan hanya tag @username.';
        }

        if ($platform === 'instagram') {
            $limits = (array) config('social_reply.instagram', []);
            $maxLength = (int) ($limits['max_length'] ?? 2200);
            $maxPublicLength = (int) ($limits['max_public_length'] ?? 1000);
            $composedLength = mb_strlen($this->composePreview($body, $primaryTag, $extraTags));

            if ($composedLength > $maxLength) {
                return "Balasan melebihi batas {$maxLength} karakter Instagram.";
            }

            if ($public && mb_strlen($body) > $maxPublicLength) {
                return "Balasan publik maksimal {$maxPublicLength} karakter (di luar tag @username).";
            }

            if (substr_count($body, '#') > (int) ($limits['max_hashtags'] ?? 30)) {
                return 'Balasan memuat terlalu banyak hashtag.';
            }

            if (preg_match_all('#https?://\S+#i', $body) > (int) ($limits['max_urls'] ?? 4)) {
                return 'Balasan memuat terlalu banyak tautan.';
            }
        }

        if ($platform === 'facebook') {
            $maxLength = (int) config('social_reply.facebook.max_length', 8000);
            $composedLength = $primaryTag !== null && $primaryTag !== ''
                ? mb_strlen($this->composeFacebookPreview($body, $primaryTag))
                : mb_strlen($text);

            if ($composedLength > $maxLength) {
                return "Balasan beserta tag pelapor melebihi batas {$maxLength} karakter Facebook.";
            }
        }

        return null;
    }

    /**
     * @param  list<string>  $tags
     */
    private function stripOwnTags(string $text, array $tags): string
    {
        $body = $text;
        foreach ($tags as $tag) {
            $tag = ltrim(trim((string) $tag), '@');
            if ($tag === '') {
                continue;
            }

            $body = preg_replace('/(?<![\w.])@'.preg_quote($tag, '/').'(?![\w.])/iu', ' ', $body) ?? $body;
        }

        return trim(preg_replace('/\s+/u', ' ', $body) ?? $body);
    }

    /**
     * @param  list<string>  $extraTags
     */
    private function composePreview(string $body, ?string $primaryTag, array $extraTags): string
    {
        $tags = array_values(array_filter(array_merge([$primaryTag], $extraTags)));
        $prefix = implode(' ', array_map(fn (string $tag): string => '@'.ltrim($tag, '@'), $tags));

        return trim($prefix.' '.$body);
    }

    private function composeFacebookPreview(string $body, string $primaryTag): string
    {
        $tag = trim($primaryTag);
        if ($tag === '') {
            return $body;
        }

        if (! str_starts_with($tag, '@')) {
            $tag = '@'.$tag;
        }

        return trim($tag.' '.$body);
    }
}
