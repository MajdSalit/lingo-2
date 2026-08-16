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
    // What a counter sale of stock puts in the drawer (spec §2.4). Added for the same
    // reason SHIPPING was: the voucher goes through TreasuryService::record() like every
    // other movement, and a category it can be reported under has to exist or the receipt
    // lands as uncategorised free text. main_treasury_logs.category is a plain nullable
    // string with no DB constraint, so this is a code-only change.
    case INVENTORY_SALE = 'inventory_sale';
    // One person's salary leaving the drawer (spec §4, endpoint 18). Distinct from
    // INSTRUCTOR_PAYOUT, which settles a teacher's session earnings against a date
    // window: this one disburses a named payslip for a named month, and reporting the
    // two under one category would make it impossible to tell a month's payroll from
    // the ad-hoc payouts around it. Added for the same reason SHIPPING and
    // INVENTORY_SALE were — main_treasury_logs.category is a plain nullable string with
    // no DB constraint, so this is a code-only change.
    case SALARY = 'salary';

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
