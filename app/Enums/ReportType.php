<?php

namespace App\Enums;

enum ReportType: string
{
    case INVENTORY = 'inventory';
    case FINANCIAL = 'financial';
    case STATISTICAL = 'statistical';

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
