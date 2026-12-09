<?php

namespace App\Services\Social;

use RuntimeException;

class SocialApiException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly string $errorCode = 'api_error',
        public readonly bool $retryable = false,
    ) {
        parent::__construct($message);
    }
}
