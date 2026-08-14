<?php

namespace App\Interfaces\Accountant;

use App\Models\MainTreasuryLog;
use App\Models\Student;
use App\Models\StudentCertificateRequest;
use App\Models\StudentCourse;
use Illuminate\Pagination\LengthAwarePaginator;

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
}
