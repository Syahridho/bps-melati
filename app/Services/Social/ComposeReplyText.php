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

    private function alreadyTagged(string $text, string $tag): bool
    {
        return preg_match('/(?<![\w.])@'.preg_quote($tag, '/').'(?![\w.])/iu', $text) === 1;
    }
}
