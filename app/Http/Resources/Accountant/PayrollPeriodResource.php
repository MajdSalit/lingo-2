<?php

namespace App\Http\Resources\Accountant;

use App\Enums\PayrollApprovalStatus;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One `payroll_periods` row: where a branch's month stands on the ladder of spec §2.6.
 *
 * Not a payslip and not a sheet — the per-person rows keep their own `status` and are
 * reported by ConsolidatedPayrollResource. This answers "was August approved here, and has
 * the money arrived?", which is one question with one answer because of the unique key
 * behind the row.
 *
 * `period` is echoed in the contract's `M-Y` form because that is the string the caller
 * addressed the endpoint with; `month` and `year` are the columns.
 *
 * Keys are snake_case, per Phase 1's standing deviation from the camelCase contract.
 */
class PayrollPeriodResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $status = $this->approval_status instanceof PayrollApprovalStatus
            ? $this->approval_status->value
            : (string) $this->approval_status;

        $requested = (float) $this->requested_amount_syp_new;
        $transferred = (float) $this->transferred_amount_syp_new;

        return [
            'id' => $this->id,
            'branch_id' => $this->branch_id,
            'month' => (int) $this->month,
            'year' => (int) $this->year,
            'period' => sprintf('%s-%d', date('M', mktime(0, 0, 0, (int) $this->month, 1)), (int) $this->year),
            'approval_status' => $status,
            // Cleared on approval and on resubmission, so it never sits beside a state
            // that contradicts it.
            'rejection_reason' => $this->rejection_reason,
            'requested_amount_syp_new' => $requested,
            'transferred_amount_syp_new' => $transferred,
            // Derived, never stored: the gap between what was asked for and what arrived
            // is the number the accountant chases, and a stored copy is a third figure
            // free to disagree with the two it subtracts.
            'shortfall_syp_new' => round($requested - $transferred, 2),
            'submitted_by' => $this->submitted_by,
            'approved_by' => $this->approved_by,
            'funds_confirmed_by' => $this->funds_confirmed_by,
            'submitted_at' => $this->submitted_at?->toDateTimeString(),
            'approved_at' => $this->approved_at?->toDateTimeString(),
            'funds_requested_at' => $this->funds_requested_at?->toDateTimeString(),
            'funds_sent_at' => $this->funds_sent_at?->toDateTimeString(),
            'funds_received_at' => $this->funds_received_at?->toDateTimeString(),
        ];
    }
}
