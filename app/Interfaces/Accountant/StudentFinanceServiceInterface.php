<?php

namespace App\Interfaces\Accountant;

use App\Models\MainTreasuryLog;
use App\Models\Student;
use App\Models\StudentCertificateRequest;
use App\Models\StudentCourse;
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
}
