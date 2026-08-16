<?php

namespace App\Interfaces\Accountant;

use App\Exceptions\Accountant\AccountantApiException;
use App\Models\MainTreasuryLog;
use App\Models\Student;
use App\Models\StudentCertificateRequest;
use App\Models\StudentCourse;
use App\Models\StudentFine;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Validation\ValidationException;

interface StudentFinanceServiceInterface
{
    // Task 5
    public function dues(array $filters, int $perPage = 15): LengthAwarePaginator;

    public function register(int $branchId, int $employeeId, array $data): Student;

    public function recordPayment(int $studentId, int $branchId, int $employeeId, array $data): MainTreasuryLog;

    // Task 6
    public function adjust(int $studentId, int $branchId, int $employeeId, array $data): MainTreasuryLog;

    public function statement(int $studentId): array;

    public function receipt(int $treasuryLogId): array;

    // Task 7
    public function recordAttendance(int $reservationId, int $branchId): array;

    public function certificates(array $filters, int $perPage = 15): LengthAwarePaginator;

    public function updateCertificateStatus(int $id, string $status): StudentCertificateRequest;

    public function withdraw(int $studentId, array $data): StudentCourse;

    // Phase 2, Task 7
    /**
     * What the student still owes on their live enrolment at the caller's branch — the
     * course fee AND unsettled fines, the REMAINING_SQL definition.
     *
     * Published on the interface for the deliverable claim gate (Phase 2 spec §2.9). The
     * arithmetic already existed as a private helper here and was reached only from
     * inside this service; the alternative — letting InventoryService compute
     * `total_price - paid` for itself — is the exact bug Phase 1 shipped, where a student
     * whose only debt was a fine collected a certificate. One definition of debt, one
     * entry point to it.
     *
     * Branch-scoped through BelongsToBranch on student_course, like every other read
     * here, so a student with no live enrolment at the caller's branch has no balance
     * this method can state and it throws rather than answering 0.0 — silently reading
     * "nothing owed" would open the gate for exactly the students it cannot see.
     *
     * @throws ValidationException 422, no active enrolment at this branch
     */
    public function outstandingFor(int $studentId): float;

    // Phase 4, Task 3 (spec §4, endpoints 6-8)
    /**
     * The header above the dues list: how many students owe, and how much.
     *
     * Every figure is an aggregate of the SAME expressions dues() filters and labels each
     * row with — REMAINING_SQL above all — so the header and the list it sits on top of
     * cannot disagree. Debt has exactly one definition in this API and this is not a
     * second one.
     *
     * Takes the branch explicitly rather than leaning on BelongsToBranch: the scope only
     * exists while a user is authenticated, and a report resolved outside a request would
     * otherwise total the whole institute into one branch's header.
     *
     * @return array<string, float|int>
     */
    public function summary(int $branchId): array;

    /**
     * The branch's fines, newest first.
     *
     * `$filters` takes `status` (`all|paid|unpaid`) and `search`. **`status` is derived,
     * not stored**: a fine is paid when `paid_amount >= amount`, which is a comparison
     * between two columns rather than a third column that can go stale. The filter runs
     * in SQL before paginate(), so the pagination metadata describes the rows the caller
     * actually gets.
     */
    public function fines(array $filters, int $branchId, int $perPage = 15): LengthAwarePaginator;

    /**
     * Take cash against ONE named fine.
     *
     * Distinct from recordPayment(), which takes a tender against the student as a whole
     * and spills it across the fines oldest-first: this endpoint names a fine, so cash it
     * cannot absorb is refused rather than moved somewhere the counter did not ask for.
     *
     * `$data` carries `amountUSD` / `amountSypNew`, the optional `banknotes` list, and the
     * cancelled currency's legs, which are refused with a 422 when non-zero (spec §2.2).
     * The voucher goes through TreasuryService::record() (spec §2.3) and the locks are
     * taken in the canonical enrolment → fines → treasury order.
     *
     * `paid_at` is stamped only when the payment SETTLES the fine, so it never contradicts
     * the derived status beside it. The returned model carries the payment voucher as a
     * `paymentLog` relation — `treasury_log_id` on the row itself is the zero-cash LEVY
     * voucher and is left alone.
     *
     * @throws AccountantApiException 403 foreign branch, 409 already settled
     * @throws ValidationException 422 overpayment, cancelled currency, missing serial
     */
    public function payFine(int $fineId, array $data, int $branchId, int $employeeId): StudentFine;
}
