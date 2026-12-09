<?php

namespace App\Services\Social\Reply;

final readonly class PrivateReplyResult
{
    public function __construct(
        public bool $success,
        public ?string $messageId = null,
        public ?string $recipientId = null,
        public ?string $errorCode = null,
        public ?int $errorSubcode = null,
        public ?string $errorMessage = null,
        public ?string $rawError = null,
        public bool $retryable = false,
    ) {}

    public static function ok(string $messageId, ?string $recipientId = null): self
    {
        return new self(
            success: true,
            messageId: $messageId,
            recipientId: $recipientId,
        );
    }

    public static function fail(
        string $errorMessage,
        ?string $errorCode = null,
        ?int $errorSubcode = null,
        ?string $rawError = null,
        bool $retryable = false,
    ): self {
        return new self(
            success: false,
            errorCode: $errorCode,
            errorSubcode: $errorSubcode,
            errorMessage: $errorMessage,
            rawError: $rawError,
            retryable: $retryable,
        );
    }
}
