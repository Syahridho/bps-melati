<?php

namespace App\Rules;

use App\Services\Social\ReplyTextGuard;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class SafeSocialReplyText implements ValidationRule
{
    /**
     * @param  list<string>  $extraTags
     */
    public function __construct(
        private readonly ?string $platform = 'instagram',
        private readonly bool $public = true,
        private readonly ?string $primaryTag = null,
        private readonly array $extraTags = [],
    ) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value)) {
            return;
        }

        $error = app(ReplyTextGuard::class)->error(
            $value,
            $this->platform,
            $this->public,
            $this->primaryTag,
            $this->extraTags,
        );

        if ($error !== null) {
            $fail($error);
        }
    }
}
