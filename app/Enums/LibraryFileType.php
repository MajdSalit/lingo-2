<?php

namespace App\Enums;

enum LibraryFileType: string
{
    case PDF = 'PDF';
    case AUDIO = 'Audio';
    case VIDEO = 'Video';

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
