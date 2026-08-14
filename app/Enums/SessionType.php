<?php

namespace App\Enums;

enum SessionType: string
{
    case VIRTUAL = 'virtual';
    /** The frontend calls this "physical"; the column has always stored 'on-site'. */
    case ON_SITE = 'on-site';

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
