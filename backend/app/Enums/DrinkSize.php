<?php

namespace App\Enums;

enum DrinkSize: string
{
    case S = 'S';
    case M = 'M';
    case L = 'L';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }
}
