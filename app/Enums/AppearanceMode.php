<?php

namespace App\Enums;

enum AppearanceMode: string
{
    case DARK = 'dark';
    case LIGHT = 'light';
    case SYSTEM = 'system';

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
