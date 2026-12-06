<?php

namespace App\Services\Social\Reply;

class YouTubeCommentReplier implements SocialCommentReplier
{
    public function platform(): string
    {
        return 'youtube';
    }

    public function reply(string $externalCommentId, string $message): ReplyResult
    {
        return ReplyResult::fail(
            errorMessage: 'Balasan otomatis untuk YouTube belum tersedia.',
            errorCode: 'not_implemented',
            retryable: false,
        );
    }
}
