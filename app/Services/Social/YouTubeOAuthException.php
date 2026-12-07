<?php

namespace App\Services\Social;

use RuntimeException;

class YouTubeOAuthException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly string $errorCode = 'oauth_error',
        public readonly bool $retryable = false,
    ) {
        parent::__construct($message);
    }
}
