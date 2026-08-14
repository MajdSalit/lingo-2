<?php

namespace App\Enums;

enum TreasuryLogType: string
{
    // Lowercase to match the main_treasury_logs / admin_treasury_logs columns. The
    // previous 'Income'/'Expense' casing matched no column, so the enum could not be
    // used as a cast and every migration hardcoded the values instead.
    case INCOME = 'income';
    case EXPENSE = 'expense';

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
