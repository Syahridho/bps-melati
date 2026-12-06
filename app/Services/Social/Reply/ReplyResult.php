<?php

namespace App\Services\Social\Reply;

final readonly class ReplyResult
{
    public function __construct(
        public bool $success,
        public ?string $platformReplyId = null,
        public ?string $errorCode = null,
        public ?string $errorMessage = null,
        public bool $retryable = false,
    ) {}

    public static function ok(string $platformReplyId): self
    {
        return new self(
            success: true,
            platformReplyId: $platformReplyId,
        );
    }

    public static function fail(string $errorMessage, ?string $errorCode = null, bool $retryable = false): self
    {
        return new self(
            success: false,
            errorCode: $errorCode,
            errorMessage: $errorMessage,
            retryable: $retryable,
        );
    }
}
