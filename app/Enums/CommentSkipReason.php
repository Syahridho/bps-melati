<?php

namespace App\Enums;

enum CommentSkipReason: string
{
    case Duplicate = 'duplicate';
    case OwnAccount = 'own_account';
    case OwnReply = 'own_reply';
    case TooShort = 'too_short';
    case TooFewWords = 'too_few_words';
    case IgnoredOnly = 'ignored_only';
    case Unclassified = 'unclassified';

    public function label(): string
    {
        return match ($this) {
            self::Duplicate => 'duplikat',
            self::OwnAccount => 'akun sendiri',
            self::OwnReply => 'balasan sendiri disinkronkan',
            self::TooShort => 'terlalu pendek',
            self::TooFewWords => 'kata terlalu sedikit',
            self::IgnoredOnly => 'hanya kata diabaikan',
            self::Unclassified => 'tidak terklasifikasi',
        };
    }
}
