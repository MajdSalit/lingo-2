<?php

namespace App\Decorators\Accountant\StudentFinanceService;

use App\Interfaces\Accountant\StudentFinanceServiceInterface;
use App\Models\MainTreasuryLog;
use App\Models\Student;
use App\Models\StudentCertificateRequest;
use App\Models\StudentCourse;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Cache;

class CachedStudentFinanceService implements StudentFinanceServiceInterface
{
    public function __construct(private StudentFinanceServiceInterface $innerService) {}

    private function bump(): void
    {
        // increment() on a missing key lands on 1, which equals the read default below
        // — so the first write would silently fail to invalidate. add() first, with the
        // TTL, guarantees the counter moves off the default.
        Cache::add('student_finance_version', 1, 3600);
        Cache::increment('student_finance_version');
    }

    /**
     * dues() and certificates() read tables carrying BelongsToBranch, so two branches
     * asking the identical question get different answers and must not share an entry.
     * The interface carries no branch argument, so the key takes the branch from the
     * same place the global scope does. Without it, Redis serves one accountant the
     * other branch's students.
     */
    private function branchKey(): string
    {
        return (string) (request()->user()?->employee?->branch_id ?? 0);
    }

    public function dues(array $filters, int $perPage = 15): LengthAwarePaginator
    {
        $version = Cache::get('student_finance_version', 1);
        $page = request()->integer('page', 1);
        $key = 'student_dues_v'.$version.'_'.$this->branchKey().'_'
            .md5(json_encode($filters))."_page_{$page}_{$perPage}";

        return Cache::remember($key, 3600, fn () => $this->innerService->dues($filters, $perPage));
    }

    public function register(int $branchId, int $employeeId, array $data): Student
    {
        $result = $this->innerService->register($branchId, $employeeId, $data);
        $this->bump();

        return $result;
    }

    public function recordPayment(int $studentId, int $branchId, int $employeeId, array $data): MainTreasuryLog
    {
        // The bump is immediate, not deferred to DB::afterCommit as CachedTreasuryService
        // does: record() has an in-transaction caller (recordPayment), these methods have
        // none — the controller is the only caller and it opens no transaction. Deferring
        // anyway would also make invalidation unobservable under RefreshDatabase, which
        // never reaches transaction level 0 and so never runs afterCommit callbacks.
        $result = $this->innerService->recordPayment($studentId, $branchId, $employeeId, $data);
        $this->bump();

        return $result;
    }

    public function adjust(int $studentId, int $branchId, int $employeeId, array $data): MainTreasuryLog
    {
        throw new \RuntimeException('Not implemented until Task 6.');
    }

    public function statement(int $studentId): array
    {
        throw new \RuntimeException('Not implemented until Task 6.');
    }

    public function receipt(int $treasuryLogId): array
    {
        throw new \RuntimeException('Not implemented until Task 6.');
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
