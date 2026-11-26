<?php

namespace App\Enums;

enum AllergenTag: string
{
    case Dairy = 'dairy';
    case Caffeine = 'caffeine';
    case Nuts = 'nuts';
    case Soy = 'soy';
    case Gluten = 'gluten';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }
}
