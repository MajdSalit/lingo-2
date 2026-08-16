<?php

namespace App\Decorators\Accountant\StudentFinanceService;

use App\Decorators\Student\StudentCourseService\CachedStudentCourseService;
use App\Interfaces\Accountant\StudentFinanceServiceInterface;
use App\Models\MainTreasuryLog;
use App\Models\Student;
use App\Models\StudentCertificateRequest;
use App\Models\StudentCourse;
use App\Models\StudentFine;
use App\Models\StudentSessionReservation;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Cache;

class CachedStudentFinanceService implements StudentFinanceServiceInterface
{
    public function __construct(private StudentFinanceServiceInterface $innerService) {}

    /** This subsystem's counter, named once so a typo cannot silently stop invalidating. */
    public const VERSION_KEY = 'student_finance_version';

    /**
     * The treasury's counter, as CachedTreasuryService spells it.
     *
     * Repeated as a literal rather than referenced, because that decorator holds it as a
     * literal too — but never re-derived at a call site: spec §5 requires a fine payment
     * to orphan BOTH domains, and Phase 1 shipped a cross-service staleness bug by
     * bumping one of two counters. One name, one place, in this file.
     */
    private const TREASURY_VERSION_KEY = 'treasury_version';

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
     * Still true after Task 7: withdraw() is the only new write that opens a transaction,
     * and it opens it inside the BASE service, so it has committed by the time the bump
     * below runs. If a later method calls another through $this, or a caller wraps a
     * decorated call in DB::transaction, switch this to DB::afterCommit as
     * CachedTreasuryService does.
     */
    private function bump(string ...$keys): void
    {
        $keys = $keys === [] ? [self::VERSION_KEY] : $keys;

        foreach ($keys as $key) {
            // increment() on a missing key lands on 1, which equals the read default below
            // — so the first write would silently fail to invalidate. add() first, with the
            // TTL, guarantees the counter moves off the default.
            Cache::add($key, 1, 3600);
            Cache::increment($key);
        }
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
        $version = Cache::get(self::VERSION_KEY, 1);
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
        $version = Cache::get(self::VERSION_KEY, 1);

        // Branch in the key: statement() reads branch-scoped tables, and student ids are
        // institute-wide, so without it one branch's accountant can be served a statement
        // assembled under another branch's scope.
        return Cache::remember("student_statement_v{$version}_{$this->branchKey()}_{$studentId}", 3600,
            fn () => $this->innerService->statement($studentId));
    }

    /**
     * Deliberately NOT cached, and the only read here that isn't.
     *
     * This is a gate, not a report: it decides whether physical stock leaves the branch
     * with a student. student_finance_version is bumped by every write that moves a
     * balance, so a cached entry would usually be right — but "usually" is the wrong
     * standard for the one number standing between a debtor and a certificate. The
     * failure mode is silent and one-directional: a student pays somewhere the bump does
     * not reach and is refused (annoying), or a fine is levied by a path that forgets to
     * bump and they walk out with the goods (the Phase 1 bug §2.9 exists to prevent).
     * It is one indexed read on a row the caller is about to write next to anyway.
     */
    public function outstandingFor(int $studentId): float
    {
        return $this->innerService->outstandingFor($studentId);
    }

    public function receipt(int $treasuryLogId): array
    {
        $version = Cache::get(self::VERSION_KEY, 1);

        // Versioned rather than permanent even though the voucher itself is immutable:
        // the receipt carries remaining_balance_syp_new, which moves with every later
        // payment or fine on the same enrolment.
        return Cache::remember("student_receipt_v{$version}_{$this->branchKey()}_{$treasuryLogId}", 3600,
            fn () => $this->innerService->receipt($treasuryLogId));
    }

    public function recordAttendance(int $reservationId, int $branchId): array
    {
        // student_finance_version is NOT bumped here: nothing cached under it reads
        // attendance or total_attended_sessions — dues(), statement(), receipt() and
        // certificates() are all money — while the gate fires for every student walking
        // through the door, so bumping it would flush every branch's cached pages dozens
        // of times an hour to publish a change none of them display.
        //
        // A DIFFERENT cache does read it, though, on the Student side of the app:
        // recordAttendance() below increments student_course.total_attended_sessions,
        // which EnrolledCourseResource turns into the progress bar GET /courses/my-courses
        // returns, and CourseAttendanceResource turns into each session's `attended`
        // status on getCourseDetails() — both served by CachedStudentCourseService under
        // a key keyed on the student, not the branch, with nothing here to bump it.
        // Left alone, a student's own progress bar and attendance list can lag a real
        // mark-present by up to the cache's full TTL. So this crosses the service
        // boundary deliberately, through the one key CachedStudentCourseService exposes
        // for exactly this — do not delete this call as stray coupling.
        $result = $this->innerService->recordAttendance($reservationId, $branchId);

        $studentId = StudentSessionReservation::find($reservationId)?->studentCourse?->student_id;

        if ($studentId !== null) {
            CachedStudentCourseService::bumpVersionFor($studentId);
        }

        return $result;
    }

    public function certificates(array $filters, int $perPage = 15): LengthAwarePaginator
    {
        $version = Cache::get(self::VERSION_KEY, 1);
        $page = request()->integer('page', 1);
        $key = 'student_certificates_v'.$version.'_'.$this->branchKey().'_'
            .md5(json_encode($filters))."_page_{$page}_{$perPage}";

        return Cache::remember($key, 3600, fn () => $this->innerService->certificates($filters, $perPage));
    }

    public function updateCertificateStatus(int $id, string $status): StudentCertificateRequest
    {
        $result = $this->innerService->updateCertificateStatus($id, $status);
        $this->bump();

        return $result;
    }

    public function withdraw(int $studentId, array $data): StudentCourse
    {
        // dues() lists only enrolments with a null withdrawn_at, so every cached page
        // still showing this student is wrong the moment the row is closed.
        $result = $this->innerService->withdraw($studentId, $data);
        $this->bump();

        // Same cross-boundary reason as recordAttendance() above: withdraw() flips
        // student_course.ended to true, and CachedStudentCourseService::getMyCourses()/
        // getCompletedCourses() partition on that exact column (false/true respectively)
        // under a key this decorator has no other reason to touch. Without this, a
        // withdrawn student keeps seeing the course under "my courses" — and missing it
        // from "completed" — for up to an hour.
        CachedStudentCourseService::bumpVersionFor($studentId);

        return $result;
    }
    // ---- Phase 4 (endpoints 6-8) --------------------------------------------------

    /**
     * The branch is an ARGUMENT here, not read from the request, so it goes in the key
     * from the argument. branchKey() would agree today — the controller passes the
     * caller's own branch — but a key that describes something other than what the
     * method was asked for is one refactor away from serving branch 2 branch 1's totals.
     */
    public function summary(int $branchId): array
    {
        $version = Cache::get(self::VERSION_KEY, 1);

        return Cache::remember("student_finance_summary_v{$version}_{$branchId}", 3600,
            fn () => $this->innerService->summary($branchId));
    }

    public function fines(array $filters, int $branchId, int $perPage = 15): LengthAwarePaginator
    {
        $version = Cache::get(self::VERSION_KEY, 1);
        $page = request()->integer('page', 1);
        // Hashed rather than interpolated: `search` is free text, so an unhashed key
        // would let any caller grow a Redis key to whatever length they liked.
        $key = 'student_fines_v'.$version.'_'.$branchId.'_'
            .md5(json_encode($filters))."_page_{$page}_{$perPage}";

        return Cache::remember($key, 3600, fn () => $this->innerService->fines($filters, $branchId, $perPage));
    }

    public function payFine(int $fineId, array $data, int $branchId, int $employeeId): StudentFine
    {
        $result = $this->innerService->payFine($fineId, $data, $branchId, $employeeId);

        // BOTH counters (spec §5). The fine settles a receivable — so summary(), fines(),
        // dues() and every statement are stale — AND puts cash in the drawer, so the
        // treasury's transaction list and daily stats are stale too. Bumping only this
        // subsystem's counter is exactly the cross-service staleness bug Phase 1 shipped:
        // each set of numbers looks right on its own and the two disagree for an hour.
        // The inner Cached treasury decorator bumps its own counter as well, and that
        // redundancy is the point — this call site does not depend on a decorator two
        // layers down to keep the promise it made.
        //
        // Immediate, like every other write here: payFine() opens and closes its own
        // transaction inside the BASE service, so by the time this line runs the write
        // has committed. See bump() for what would invalidate that.
        $this->bump(self::VERSION_KEY, self::TREASURY_VERSION_KEY);

        return $result;
    }
}
