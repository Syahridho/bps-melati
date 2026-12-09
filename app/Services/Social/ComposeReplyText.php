<?php

namespace App\Services\Social;

class ComposeReplyText
{
    /**
     * @param  list<string>  $extraTags
     */
    public function compose(string $message, ?string $primaryTag = null, array $extraTags = []): string
    {
        $body = trim($message);
        $tags = [];

        foreach (array_merge([$primaryTag], $extraTags) as $tag) {
            $tag = ltrim(trim((string) $tag), '@');
            if ($tag === '' || $this->alreadyTagged($body, $tag) || in_array($tag, $tags, true)) {
                continue;
            }

            $tags[] = $tag;
        }

        if ($tags === []) {
            return $body;
        }

        return trim(implode(' ', array_map(fn (string $tag): string => '@'.$tag, $tags)).' '.$body);
    }

    public function sanitizeFacebookName(?string $name): ?string
    {
        if ($name === null) {
            return null;
        }

        // Hapus karakter yang dapat merusak format tag @[id] atau injeksi baris baru.
        $cleaned = preg_replace('/[\[\]@\r\n\t]+/u', ' ', $name) ?? '';
        $cleaned = trim(preg_replace('/\s+/u', ' ', $cleaned) ?? '');

        return $cleaned !== '' ? mb_substr($cleaned, 0, 80) : null;
    }

    public function sanitizeFacebookUserId(?string $userId): ?string
    {
        if ($userId === null) {
            return null;
        }

        $trimmed = trim($userId);

        return preg_match('/^\d{5,30}$/', $trimmed) === 1 ? $trimmed : null;
    }

    public function composeFacebookRealTag(string $message, string $userId, ?string $displayName = null): string
    {
        $body = trim($message);
        $cleanId = $this->sanitizeFacebookUserId($userId);
        if ($cleanId === null) {
            return $this->composeFacebookTextTag($body, $displayName);
        }

        $token = '@['.$cleanId.']';
        if (str_contains($body, $token)) {
            return $body;
        }

        $sanitizedName = $this->sanitizeFacebookName($displayName);
        if ($sanitizedName !== null && $this->alreadyTaggedFacebookName($body, $sanitizedName)) {
            return $body;
        }

        return trim($token.' '.$body);
    }

    public function composeFacebookTextTag(string $message, ?string $displayName): string
    {
        $body = trim($message);
        $sanitizedName = $this->sanitizeFacebookName($displayName);
        if ($sanitizedName === null) {
            return $body;
        }

        if ($this->alreadyTaggedFacebookName($body, $sanitizedName)) {
            return $body;
        }

        return trim('@'.$sanitizedName.' '.$body);
    }

    private function alreadyTagged(string $text, string $tag): bool
    {
        return preg_match('/(?<![\w.])@'.preg_quote($tag, '/').'(?![\w.])/iu', $text) === 1;
    }

    private function alreadyTaggedFacebookName(string $text, string $sanitizedName): bool
    {
        return preg_match('/(?<!\w)@'.preg_quote($sanitizedName, '/').'(?!\w)/iu', $text) === 1;
    }
}
