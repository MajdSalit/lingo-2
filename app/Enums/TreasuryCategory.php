<?php

namespace App\Enums;

/**
 * The system-generated values of main_treasury_logs.category — the ones code writes and
 * later reads back. Manual vouchers carry free text the accountant types and are
 * deliberately not represented here.
 */
enum TreasuryCategory: string
{
    case COURSE_FEES = 'course_fees';
    case FINES = 'fines';
    case INSTRUCTOR_PAYOUT = 'instructor_payout';
    case PAYROLL_ADVANCE = 'payroll_advance';

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
