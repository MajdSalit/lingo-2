<?php

namespace App\Enums;

enum MultimediaType: string
{
    case IMAGE = 'image';
    case VIDEO = 'video';
    case AUDIO = 'audio';

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
