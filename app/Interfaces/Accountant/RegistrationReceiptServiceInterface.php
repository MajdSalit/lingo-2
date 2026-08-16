<?php

namespace App\Interfaces\Accountant;

use App\Exceptions\Accountant\AccountantApiException;
use App\Models\RegistrationReceipt;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Validation\ValidationException;

/**
 * The registration collection queue (spec §2.5): what a student was ASKED to pay at
 * registration, and whether the counter has taken it.
 *
 * It is not a second enrolment. `registration_receipts` overlaps `student_course` on
 * total, paid and due date, and exists anyway for one column — `required_now_usd`, the
 * instalment due at this moment, which an enrolment has no concept of. Collecting one
 * still writes the payment through StudentFinanceService, so `student_course.paid` and
 * the treasury stay the single source of truth for what was actually RECEIVED; this
 * table records what was ASKED FOR.
 */
interface RegistrationReceiptServiceInterface
{
    /**
     * The branch's queue, newest first.
     *
     * `$filters` takes `status` (`all` plus the three RegistrationReceiptStatus values)
     * and `search` over the receipt code and the student's name or code.
     *
     * The branch is an argument rather than a global scope: RegistrationReceipt does not
     * use BelongsToBranch (Phase 2 §2.2), so the predicate is written by hand.
     */
    public function index(array $filters, int $branchId, int $perPage = 15): LengthAwarePaginator;

    /**
     * Take the instalment and close the receipt.
     *
     * **Strict-match**: the received amount must equal `required_now_usd` EXACTLY. A part
     * payment, a rounded figure or an overpayment is a **400** carrying the contract's
     * Arabic message — the frontend's `handleConfirmCollection` enforces the same rule
     * today, and a queue whose amounts drift is a queue nobody can reconcile.
     *
     * `$data` carries `amountUSD` (required), an optional `banknotes` list and `notes`,
     * plus the cancelled currency's legs, which are refused with a 422 when non-zero
     * (spec §2.2). USD only: the receipt is denominated in dollars and strict equality
     * across two currencies at a moving rate is not equality.
     *
     * @throws AccountantApiException 400 wrong amount, 403 foreign branch, 409 not pending
     * @throws ValidationException 422 cancelled currency, or anything the payment path refuses
     */
    public function collect(int $receiptId, array $data, int $branchId, int $employeeId): RegistrationReceipt;
}
