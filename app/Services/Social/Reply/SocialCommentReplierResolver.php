<?php

namespace App\Services\Social\Reply;

class SocialCommentReplierResolver
{
    public function resolve(string $platform): SocialCommentReplier
    {
        return match ($platform) {
            'instagram' => app(InstagramCommentReplier::class),
            'facebook' => app(FacebookCommentReplier::class),
            'youtube' => app(YouTubeCommentReplier::class),
            default => throw new \InvalidArgumentException("Platform media sosial tidak dikenal: {$platform}"),
        };
    }
}
