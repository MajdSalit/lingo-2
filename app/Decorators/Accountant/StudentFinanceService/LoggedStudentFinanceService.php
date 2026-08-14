<?php

namespace App\Decorators\Accountant\StudentFinanceService;

use App\Interfaces\Accountant\StudentFinanceServiceInterface;
use App\Models\MainTreasuryLog;
use App\Models\Student;
use App\Models\StudentCertificateRequest;
use App\Models\StudentCourse;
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

    public function receipt(int $treasuryLogId): array
    {
        return $this->innerService->receipt($treasuryLogId);
    }

    public function recordAttendance(int $reservationId, int $branchId): array
    {
        throw new \RuntimeException('Not implemented until Task 7.');
    }

    public function certificates(array $filters, int $perPage = 15): LengthAwarePaginator
    {
        throw new \RuntimeException('Not implemented until Task 7.');
    }

    public function updateCertificateStatus(int $id, string $status): StudentCertificateRequest
    {
        throw new \RuntimeException('Not implemented until Task 7.');
    }

    public function withdraw(int $studentId, array $data): StudentCourse
    {
        throw new \RuntimeException('Not implemented until Task 7.');
    }
}
