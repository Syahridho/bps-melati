<?php

namespace App\Enums;

enum LeaveType: string
{
    case Cuti = 'cuti';

    case Sakit = 'sakit';

    case Izin = 'izin';

    case DinasLuar = 'dinas_luar';

    case Lainnya = 'lainnya';

    public function label(): string
    {
        return match ($this) {
            self::Cuti => 'Cuti',
            self::Sakit => 'Sakit',
            self::Izin => 'Izin',
            self::DinasLuar => 'Dinas Luar',
            self::Lainnya => 'Lainnya',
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
