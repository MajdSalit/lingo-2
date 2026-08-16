<?php

namespace App\Enums;

/**
 * The state of a payroll *period* — payroll_periods.approval_status (spec §2.6).
 *
 * The happy path is seven states long and strictly ordered:
 *
 *   draft → pending_approval → payroll_approved → funds_requested
 *         → funds_sent_notification → funds_received → paid
 *
 * REJECTED is the eighth: it is reachable from pending_approval only, carries a reason,
 * and returns the period to draft when it is resubmitted. It lives in the same column
 * because it is the same question — "where is August?" — and a separate boolean would
 * let a row read approved and rejected at once.
 *
 * NOT the per-person status on teacher_payrolls / employee_payrolls, which stays the
 * draft|pending_approval|approved string it has always been. The two overlap by name and
 * mean different things: one is a payslip, this is a month.
 */
enum PayrollApprovalStatus: string
{
    case DRAFT = 'draft';
    case PENDING_APPROVAL = 'pending_approval';
    case PAYROLL_APPROVED = 'payroll_approved';
    case FUNDS_REQUESTED = 'funds_requested';
    case FUNDS_SENT_NOTIFICATION = 'funds_sent_notification';
    // The gate: an individual salary cannot be paid before the period reads this.
    case FUNDS_RECEIVED = 'funds_received';
    case PAID = 'paid';
    case REJECTED = 'rejected';

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
