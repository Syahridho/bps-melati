<?php

namespace App\Enums;

enum DutyStatus: string
{
    case Active = 'active';

    case Conflict = 'conflict';

    public function label(): string
    {
        return match ($this) {
            self::Active => 'Aktif',
            self::Conflict => 'Perlu pengganti',
        };
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(fn (self $status): string => $status->value, self::cases());
    }
}
