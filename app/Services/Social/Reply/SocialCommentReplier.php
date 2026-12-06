<?php

namespace App\Services\Social\Reply;

interface SocialCommentReplier
{
    public function platform(): string;

    public function reply(string $externalCommentId, string $message): ReplyResult;
}
