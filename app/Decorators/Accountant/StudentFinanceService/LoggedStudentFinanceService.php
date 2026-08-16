<?php

namespace App\Decorators\Accountant\StudentFinanceService;

use App\Interfaces\Accountant\StudentFinanceServiceInterface;
use App\Models\MainTreasuryLog;
use App\Models\Student;
use App\Models\StudentCertificateRequest;
use App\Models\StudentCourse;
use App\Models\StudentFine;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Log;

class LoggedStudentFinanceService implements StudentFinanceServiceInterface
{
    public function __construct(private StudentFinanceServiceInterface $innerService) {}

    /** A log line must never be what breaks a money write. */
    private function scalar(mixed $value, string $fallback = '0'): string
    {
        if ($value instanceof \BackedEnum) {
            return (string) $value->value;
        }

        return is_scalar($value) ? (string) $value : $fallback;
    }

    public function dues(array $filters, int $perPage = 15): LengthAwarePaginator
    {
        return $this->innerService->dues($filters, $perPage);
    }

    public function register(int $branchId, int $employeeId, array $data): Student
    {
        $start = microtime(true);
        Log::info("[StudentFinanceService] Employee {$employeeId} registering a student on Branch ID: {$branchId}");

        try {
            $result = $this->innerService->register($branchId, $employeeId, $data);
            $ms = round((microtime(true) - $start) * 1000, 2);
            Log::info("[StudentFinanceService] Registered student #{$result->id} ({$result->student_code}) in {$ms}ms");

            return $result;
        } catch (\Exception $e) {
            Log::error("[StudentFinanceService] FAILED to register a student on Branch ID: {$branchId}. Error: ".$e->getMessage());
            throw $e;
        }
    }

    public function recordPayment(int $studentId, int $branchId, int $employeeId, array $data): MainTreasuryLog
    {
        $start = microtime(true);
        $usd = $this->scalar($data['paid_usd'] ?? 0);
        $sypNew = $this->scalar($data['paid_syp_new'] ?? 0);
        Log::info("[StudentFinanceService] Employee {$employeeId} taking a payment from student {$studentId} ({$usd} USD + {$sypNew} SYP-new)");

        try {
            $result = $this->innerService->recordPayment($studentId, $branchId, $employeeId, $data);
            $ms = round((microtime(true) - $start) * 1000, 2);
            Log::info("[StudentFinanceService] Payment booked as voucher #{$result->id} ({$result->amount} SYP-new) in {$ms}ms");

            return $result;
        } catch (\Exception $e) {
            Log::error("[StudentFinanceService] FAILED to take a payment from student {$studentId}. Error: ".$e->getMessage());
            throw $e;
        }
    }

    public function adjust(int $studentId, int $branchId, int $employeeId, array $data): MainTreasuryLog
    {
        $start = microtime(true);
        $type = $this->scalar($data['type'] ?? '', 'unknown');
        $amount = $this->scalar($data['amount_syp_new'] ?? 0);
        Log::info("[StudentFinanceService] Employee {$employeeId} applying a {$type} of {$amount} SYP-new to student {$studentId} on Branch ID: {$branchId}");

        try {
            $result = $this->innerService->adjust($studentId, $branchId, $employeeId, $data);
            $ms = round((microtime(true) - $start) * 1000, 2);
            Log::info("[StudentFinanceService] Adjustment booked as voucher #{$result->id} in {$ms}ms");

            return $result;
        } catch (\Exception $e) {
            Log::error("[StudentFinanceService] FAILED to adjust student {$studentId}. Error: ".$e->getMessage());
            throw $e;
        }
    }

    public function statement(int $studentId): array
    {
        return $this->innerService->statement($studentId);
    }

    /**
     * Unlogged, like the other reads. The one caller is the deliverable claim gate, and
     * the event worth a line there is the REFUSAL, which InventoryService raises with the
     * student and the item in hand — logging the balance here as well would put a money
     * figure in the log for every claim that goes through fine.
     */
    public function outstandingFor(int $studentId): float
    {
        return $this->innerService->outstandingFor($studentId);
    }

    public function receipt(int $treasuryLogId): array
    {
        return $this->innerService->receipt($treasuryLogId);
    }

    public function recordAttendance(int $reservationId, int $branchId): array
    {
        $result = $this->innerService->recordAttendance($reservationId, $branchId);

        // Logged at both outcomes, and refusals at warning: a student turned away at the
        // door is the one event here somebody will come back and dispute.
        if ($result['is_allowed']) {
            Log::info("[StudentFinanceService] Session #{$reservationId} marked attended on Branch ID: {$branchId}");
        } else {
            Log::warning("[StudentFinanceService] Entry REFUSED for session #{$reservationId} on Branch ID: "
                ."{$branchId} ({$result['attendance_status']}, balance {$this->scalar($result['remaining_balance_syp_new'])})");
        }

        return $result;
    }

    public function certificates(array $filters, int $perPage = 15): LengthAwarePaginator
    {
        return $this->innerService->certificates($filters, $perPage);
    }

    public function updateCertificateStatus(int $id, string $status): StudentCertificateRequest
    {
        try {
            $result = $this->innerService->updateCertificateStatus($id, $status);
            Log::info("[StudentFinanceService] Certificate request #{$id} moved to {$status}");

            return $result;
        } catch (\Exception $e) {
            Log::error("[StudentFinanceService] FAILED to move certificate request #{$id} to {$status}. Error: ".$e->getMessage());
            throw $e;
        }
    }

    public function withdraw(int $studentId, array $data): StudentCourse
    {
        try {
            $result = $this->innerService->withdraw($studentId, $data);
            // The balance is frozen, not refunded, so what it stood at is worth recording.
            Log::info("[StudentFinanceService] Student {$studentId} withdrawn from enrolment #{$result->id} "
                ."(fee {$result->total_price}, paid {$result->paid}, no refund)");

            return $result;
        } catch (\Exception $e) {
            Log::error("[StudentFinanceService] FAILED to withdraw student {$studentId}. Error: ".$e->getMessage());
            throw $e;
        }
    }
    // ---- Phase 4 (endpoints 6-8) --------------------------------------------------

    /** Unlogged, like every other read here. */
    public function summary(int $branchId): array
    {
        return $this->innerService->summary($branchId);
    }

    public function fines(array $filters, int $branchId, int $perPage = 15): LengthAwarePaginator
    {
        return $this->innerService->fines($filters, $branchId, $perPage);
    }

    public function payFine(int $fineId, array $data, int $branchId, int $employeeId): StudentFine
    {
        $start = microtime(true);
        $usd = $this->scalar($data['amountUSD'] ?? 0);
        $sypNew = $this->scalar($data['amountSypNew'] ?? 0);
        Log::info("[StudentFinanceService] Employee {$employeeId} collecting fine {$fineId} on Branch ID: {$branchId} ({$usd} USD + {$sypNew} SYP-new)");

        try {
            $result = $this->innerService->payFine($fineId, $data, $branchId, $employeeId);
            $ms = round((microtime(true) - $start) * 1000, 2);
            // Whether the fine CLOSED is the half worth having: a part payment leaves a
            // receivable open, and that is what somebody chases next month.
            $state = $result->paid_at !== null ? 'settled' : 'still open';
            Log::info("[StudentFinanceService] Fine {$fineId} now {$result->paid_amount}/{$result->amount} ({$state}) in {$ms}ms");

            return $result;
        } catch (\Exception $e) {
            // Every refusal lands here — a foreign branch (403), an already-settled fine
            // (409), an overpayment or a cancelled-currency leg (422) — and all of them
            // are exactly what somebody will later insist never happened.
            Log::error("[StudentFinanceService] FAILED to collect fine {$fineId} on Branch ID: {$branchId}. Error: ".$e->getMessage());
            throw $e;
        }
    }
}
