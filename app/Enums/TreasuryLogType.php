<?php

namespace App\Enums;

enum TreasuryLogType: string
{
    case INCOME = 'Income';
    case EXPENSE = 'Expense';

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}