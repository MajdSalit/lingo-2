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
    // The carrier's fee, booked as an expense at the source branch when a shipment is
    // dispatched. main_treasury_logs.category is a plain nullable string with no DB
    // constraint, so adding a case here is a code-only change.
    case SHIPPING = 'shipping';

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
