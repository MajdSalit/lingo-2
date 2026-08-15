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

    /**
     * The bump is IMMEDIATE, deliberately not deferred to DB::afterCommit() the way
     * CachedTreasuryService::bump() is.
     *
     * That is safe only while no decorated method here is called from inside someone
     * else's open transaction. It holds today for two structural reasons: the controller
     * is the only caller and opens no transaction, and register() reaches recordPayment()
     * on the BASE service rather than back through this decorator. INVALIDATED THE MOMENT
     * either becomes untrue — a decorated call made inside an outer transaction would
     * publish the new version key while its write is still uncommitted, and a concurrent
     * reader would repopulate the cache from pre-commit state under that key and serve it
     * for the full hour.
     *
     * Tasks 6 and 7 add seven more methods here: if any of them calls another through
     * $this, or if a caller wraps a decorated call in DB::transaction, switch this to
     * DB::afterCommit as CachedTreasuryService does.
     */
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
        // See bump() for why the invalidation below is immediate rather than deferred.
        $result = $this->innerService->recordPayment($studentId, $branchId, $employeeId, $data);
        $this->bump();

        return $result;
    }

    public function adjust(int $studentId, int $branchId, int $employeeId, array $data): MainTreasuryLog
    {
        // A fine does NOT move student_course.total_price — since Task 6b it is its own
        // receivable on student_fines, which was the entire point of the change. The
        // bump is still required, for a different reason: dues() and statement() both
        // read student_fines alongside the enrolment, so every cached dues page and
        // every cached statement is wrong the moment a fine is levied.
        //
        // It stays immediate for the same reason it does on recordPayment(): the base
        // service opens and closes its own transaction, so by the time this line runs
        // the write has committed.
        $result = $this->innerService->adjust($studentId, $branchId, $employeeId, $data);
        $this->bump();

        return $result;
    }

    public function statement(int $studentId): array
    {
        $version = Cache::get('student_finance_version', 1);

        // Branch in the key: statement() reads branch-scoped tables, and student ids are
        // institute-wide, so without it one branch's accountant can be served a statement
        // assembled under another branch's scope.
        return Cache::remember("student_statement_v{$version}_{$this->branchKey()}_{$studentId}", 3600,
            fn () => $this->innerService->statement($studentId));
    }

    public function receipt(int $treasuryLogId): array
    {
        $version = Cache::get('student_finance_version', 1);

        // Versioned rather than permanent even though the voucher itself is immutable:
        // the receipt carries remaining_balance_syp_new, which moves with every later
        // payment or fine on the same enrolment.
        return Cache::remember("student_receipt_v{$version}_{$this->branchKey()}_{$treasuryLogId}", 3600,
            fn () => $this->innerService->receipt($treasuryLogId));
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
