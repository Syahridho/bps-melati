<?php

namespace App\Enums;

enum HolidayType: string
{
    case Nasional = 'nasional';

    case CutiBersama = 'cuti_bersama';

    case Kustom = 'kustom';

    public function label(): string
    {
        return match ($this) {
            self::Nasional => 'Libur Nasional',
            self::CutiBersama => 'Cuti Bersama',
            self::Kustom => 'Libur Kustom',
        };
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(fn (self $type): string => $type->value, self::cases());
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        $options = [];

        foreach (self::cases() as $type) {
            $options[$type->value] = $type->label();
        }

        return $options;
    }
}
