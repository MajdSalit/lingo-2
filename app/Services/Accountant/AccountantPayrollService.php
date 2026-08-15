<?php

namespace App\Services\Accountant;

use App\Enums\AttendanceStatus;
use App\Enums\AuditAction;
use App\Enums\PayrollAdvanceStatus;
use App\Enums\TreasuryCategory;
use App\Enums\TreasuryLogType;
use App\Interfaces\Accountant\AccountantPayrollServiceInterface;
use App\Interfaces\Accountant\TreasuryServiceInterface;
use App\Models\EmployeeLedger;
use App\Models\EmployeePayroll;
use App\Models\MainTreasuryLog;
use App\Models\PayrollAdvance;
use App\Models\StudentSessionReservation;
use App\Models\Teacher;
use App\Models\TeacherPayroll;
use App\Models\TeacherSessionPrice;
use App\Models\User;
use App\Services\AuditLogger;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Override;

class AccountantPayrollService implements AccountantPayrollServiceInterface
{
    /**
     * Task 9's payout() and actionAdvance() move real money and must go through the
     * treasury's single write path. The dependency is taken now so adding those
     * methods later is not also a rewrite of every instantiation in the tests.
     */
    public function __construct(
        private readonly TreasuryServiceInterface $treasuryService,
        // Defaulted to the class the container injects anyway, so the hand-built
        // instances in the unit tests keep working unchanged; a class-typed parameter is
        // still resolved through make() when the binding builds this service.
        private readonly AuditLogger $audit = new AuditLogger,
    ) {}

    #[Override]
    public function consolidated(int $month, int $year): array
    {
        // Both payroll models use BelongsToBranch.
        $staff = EmployeePayroll::with('employee.user')
            ->where('month', $month)->where('year', $year)->get();

        $teachers = TeacherPayroll::with('teacher.employee.user')
            ->where('month', $month)->where('year', $year)->get();

        $statuses = $staff->pluck('status')->merge($teachers->pluck('status'))->unique();

        return [
            'month' => $month,
            'year' => $year,
            // The sheet is only as advanced as its least-advanced row.
            'approval_status' => match (true) {
                $statuses->isEmpty() => 'empty',
                $statuses->contains('draft') => 'draft',
                $statuses->contains('pending_approval') => 'pending_approval',
                $statuses->contains('approved') => 'approved',
                default => 'paid',
            },
            'staff' => $staff->map(fn (EmployeePayroll $row) => [
                'id' => $row->id,
                'employee_id' => $row->employee_id,
                'staff_name' => $this->fullName($row->employee?->user),
                'base_salary_syp_new' => (float) $row->base_salary,
                'commissions_syp_new' => (float) $row->total_commissions,
                'deductions_syp_new' => (float) $row->total_deductions,
                'net_pay_syp_new' => (float) $row->net_pay,
                'status' => $row->status,
            ])->values()->all(),
            'teachers' => $teachers->map(fn (TeacherPayroll $row) => [
                'id' => $row->id,
                'teacher_id' => $row->teacher_id,
                'staff_name' => $this->fullName($row->teacher?->employee?->user),
                'sessions' => (int) $row->total_singular_sessions + (int) $row->total_plural_sessions,
                'gross_salary_syp_new' => (float) $row->gross_salary,
                'advance_syp_new' => (float) $row->advance_amount,
                'deductions_syp_new' => (float) $row->deductions,
                'net_salary_syp_new' => (float) $row->net_salary,
                'status' => $row->status,
            ])->values()->all(),
        ];
    }

    /** User has no `name` column or accessor — only first/middle/last. */
    private function fullName(?User $user): ?string
    {
        return $user ? trim("{$user->first_name} {$user->last_name}") : null;
    }

    #[Override]
    public function submitForApproval(int $month, int $year): int
    {
        return DB::transaction(function () use ($month, $year) {
            // Only drafts move. An approved row must never be dragged back.
            $staff = EmployeePayroll::where('month', $month)->where('year', $year)
                ->where('status', 'draft')->update(['status' => 'pending_approval']);

            $teachers = TeacherPayroll::where('month', $month)->where('year', $year)
                ->where('status', 'draft')->update(['status' => 'pending_approval']);

            // The period is what this operation was addressed by — there is no single row
            // behind it, so the entity id is the month itself.
            $this->audit->record(
                AuditAction::SUBMIT_PAYROLL->value,
                'Payrolls',
                sprintf('%04d-%02d', $year, $month),
                [
                    'month' => $month,
                    'year' => $year,
                    'employee_rows' => $staff,
                    'teacher_rows' => $teachers,
                ],
            );

            return $staff + $teachers;
        });
    }

    #[Override]
    public function deductionsLog(array $filters, int $perPage = 15): LengthAwarePaginator
    {
        // employee_ledgers has no branch_id and no BelongsToBranch, so the branch filter
        // is applied by joining through employees, which does carry the trait.
        $query = EmployeeLedger::with('employee.user')
            ->whereHas('employee')
            ->where('amount', '<', 0)
            ->latest('id');

        if (! empty($filters['employee_id'])) {
            $query->where('employee_id', $filters['employee_id']);
        }

        return $query->paginate($perPage);
    }

    /**
     * Teachers belonging to a branch.
     *
     * `teachers` has no branch_id and no BelongsToBranch by design, so a teacher reaches
     * its branch one join out, through its employee row. Two ways in, because the two
     * callers have different information:
     *
     * - With an explicit $branchId (payout(), which is handed one by the controller) the
     *   subquery from StorePayrollAdvanceRequest is mirrored exactly. It runs on the query
     *   BUILDER, so Employee's global scope does not apply and is not wanted — the branch
     *   is stated, not inferred.
     * - Without one (timesheet(), whose signature carries no branch) the scoping falls to
     *   whereHas('employee'), which DOES pick up Employee's BelongsToBranch and so filters
     *   to the authenticated employee's branch. With no authenticated user — seeders and
     *   unit tests — it degrades to "has an employee row", exactly as every other implicit
     *   branch scope in this application does.
     */
    private function branchTeachers(?int $branchId = null): Builder
    {
        if ($branchId === null) {
            return Teacher::whereHas('employee');
        }

        return Teacher::whereIn('employee_id', fn ($sub) => $sub->select('id')
            ->from('employees')->where('branch_id', $branchId));
    }

    #[Override]
    public function payout(int $teacherId, int $branchId, int $employeeId, array $data): MainTreasuryLog
    {
        // Resolved before a single piaster leaves the drawer, and resolved WITHIN THE
        // CALLER'S BRANCH. The id arrives straight off the route with no model binding and
        // no exists: rule, so without this a payout to a teacher who does not exist debited
        // the drawer and wrote a voucher carrying source_id=999999 that could never be
        // reconciled — and a payout to a teacher at ANOTHER branch debited this branch's
        // drawer for someone on nobody's sheet here. The TeacherPayroll flip below IS
        // branch-scoped, which makes that worse rather than better: the cash left branch A
        // with no row anywhere recording it, and branch B could still pay the same teacher.
        //
        // This is the hole StorePayrollAdvanceRequest closed for advances, on an endpoint
        // moving considerably more cash. findOrFail gives 404, matching the existing
        // unknown-teacher behaviour, rather than the 422 an exists: rule would give — the
        // id is a route parameter, not a field.
        $teacher = $this->branchTeachers($branchId)->findOrFail($teacherId);

        return DB::transaction(function () use ($teacher, $branchId, $employeeId, $data) {
            // record() runs its own transaction and validates the legs; a negative leg or
            // a USD payment with no rate throws out of here and rolls the whole thing back,
            // so the payroll rows below are never marked paid against a voucher that failed.
            $log = $this->treasuryService->record($branchId, $employeeId, [
                'transaction_type' => TreasuryLogType::EXPENSE->value,
                'category' => TreasuryCategory::INSTRUCTOR_PAYOUT->value,
                'title' => 'Instructor payout',
                'description' => "Payout for teacher #{$teacher->id} covering "
                    ."{$data['period_start_date']} to {$data['period_end_date']}",
                'paid_usd' => $data['paid_usd'] ?? 0,
                'paid_syp_new' => $data['paid_syp_new'] ?? 0,
                'source_type' => 'teachers',
                'source_id' => $teacher->id,
            ]);

            // EVERY month the window touches, not just the closing one: a payment covering
            // 2026-07-01 to 2026-08-31 used to mark August and leave July claiming it was
            // unpaid, so half the sheet contradicted the drawer.
            $months = $this->periodMonths($data['period_start_date'], $data['period_end_date']);

            // Only an APPROVED row may become paid. The ladder is
            // draft -> pending_approval -> approved -> paid, and submitForApproval() picks
            // up drafts only, so a row shoved from draft straight to paid could never
            // re-enter the workflow. Rows in any other status are LEFT EXACTLY AS THEY ARE
            // and the payout is still recorded: a cashier handing over cash must not be
            // blocked by the state of the sheet, and the brief requires a payout with no
            // payroll row at all to succeed. So a payout does not always flip the sheet.
            if ($months !== []) {
                $this->wherePeriodMonths(
                    TeacherPayroll::where('teacher_id', $teacher->id)->where('status', 'approved'),
                    $months
                )->update(['status' => 'paid']);
            }

            $this->audit->record(
                AuditAction::PAYOUT_INSTRUCTOR->value,
                'Teachers',
                (string) $teacher->id,
                [
                    'branch_id' => $branchId,
                    'treasury_log_id' => $log->id,
                    'amount_syp_new' => (float) $log->amount,
                    'period_start_date' => $data['period_start_date'],
                    'period_end_date' => $data['period_end_date'],
                ],
            );

            return $log;
        });
    }

    /**
     * The payroll tables key a period by (month, year), never by a date range, so a
     * window is matched by listing the calendar months it touches. The months are built
     * in PHP on purpose: MySQL and SQLite spell their date functions differently and CI
     * runs on SQLite.
     *
     * @return list<array{int, int}> [month, year] pairs, oldest first
     */
    private function periodMonths(string $startDate, string $endDate): array
    {
        $cursor = Carbon::parse($startDate)->startOfMonth();
        $last = Carbon::parse($endDate)->startOfMonth();

        $months = [];

        while ($cursor->lessThanOrEqualTo($last)) {
            $months[] = [$cursor->month, $cursor->year];
            $cursor->addMonth();
        }

        return $months;
    }

    /**
     * Constrains a payroll query to the given (month, year) pairs. Callers must skip an
     * empty list — an empty nested where() is dropped by the query builder and would
     * silently match every row.
     *
     * @param  list<array{int, int}>  $months
     */
    private function wherePeriodMonths(Builder $query, array $months): Builder
    {
        return $query->where(function (Builder $group) use ($months) {
            foreach ($months as [$month, $year]) {
                $group->orWhere(fn (Builder $pair) => $pair->where('month', $month)->where('year', $year));
            }
        });
    }

    #[Override]
    public function timesheet(int $teacherId, string $startDate, string $endDate): array
    {
        // Branch-scoped for the same reason payout() is, one severity down: this discloses
        // no cash but it still reports another branch's teacher's earnings. No $branchId
        // reaches here, so the scope is taken from Employee's BelongsToBranch instead of a
        // literal — see branchTeachers().
        $teacher = $this->branchTeachers()->with('employee.user')->findOrFail($teacherId);

        // Only sessions that actually happened. A `scheduled` row is a booking, not work,
        // and paying against it would pay for lessons that were never held.
        // session_date is a dateTime, so the window is compared by date — a BETWEEN
        // against the bare end date would stop at midnight and drop the closing day.
        $sessions = StudentSessionReservation::whereHas('lessonPlan',
            fn ($q) => $q->where('teacher_id', $teacherId))
            ->whereDate('session_date', '>=', $startDate)
            ->whereDate('session_date', '<=', $endDate)
            ->where('attended', AttendanceStatus::ATTENDED->value)
            ->count();

        $price = TeacherSessionPrice::where('teacher_id', $teacherId)->latest('id')->first();
        $perSession = (float) ($price?->plural_session_price ?? 0);

        // Matched by month/year OVERLAP with the window, not by the row's own start_date
        // falling inside it: a query for 2026-08-05..2026-08-20 against an August row
        // (start_date 2026-08-01) summed nothing, so an already-paid month reported its
        // full earnings as still owed and invited a second payment.
        $months = $this->periodMonths($startDate, $endDate);

        // TO-DO: this sums what the SHEET says is owed for the months it marked paid, not
        // the payout vouchers actually written. payout() flips an approved row to `paid`
        // for every month the window touches whatever the amount handed over, so a PARTIAL
        // payout against an approved row reports the full net_salary as paid and
        // understates what is still owed — the remaining balance below reads zero on a
        // teacher who is still owed most of the month. The known counterpart is the same
        // defect from the other side: a payout with no payroll row at all never reduces
        // the balance, because there is no row for it to mark. Both go when this sums
        // main_treasury_logs under source_type `teachers` instead; that table is the
        // record of what actually left the drawer.
        $paid = $months === [] ? 0.0 : (float) $this->wherePeriodMonths(
            TeacherPayroll::where('teacher_id', $teacherId)->where('status', 'paid'),
            $months
        )->sum('net_salary');

        $earned = $sessions * $perSession;

        return [
            'teacher_id' => $teacherId,
            'teacher_name' => $this->fullName($teacher->employee?->user),
            'period' => ['start_date' => $startDate, 'end_date' => $endDate],
            'total_sessions' => $sessions,
            'session_price_syp_new' => $perSession,
            'total_earned_syp_new' => $earned,
            'total_paid_syp_new' => $paid,
            'remaining_balance_syp_new' => $earned - $paid,
            // ===================================================================
            // STUBBED: no table backs this yet.
            // TO-DO: rewire once teachers are priced per hour. `teacher_session_prices`
            // stores a per-SESSION price, so an hourly figure cannot be derived; the
            // contract asks for one, so a fixed value is returned meanwhile.
            // ===================================================================
            'hourly_rate_syp_new' => 600000,
        ];
    }

    #[Override]
    public function requestAdvance(int $branchId, int $employeeId, array $data): PayrollAdvance
    {
        // A request is paperwork only. No treasury row is written here: the money
        // leaves the drawer on approval, not on asking.
        return PayrollAdvance::create([
            'branch_id' => $branchId,
            // Exactly one of these is set — an advance goes to a staff member or a teacher.
            'employee_id' => $data['employee_id'] ?? null,
            'teacher_id' => $data['teacher_id'] ?? null,
            'amount' => $data['amount'],
            'reason' => $data['reason'],
            'status' => PayrollAdvanceStatus::PENDING->value,
            'requested_by' => $employeeId,
        ]);
    }

    #[Override]
    public function actionAdvance(int $advanceId, int $employeeId, string $action): PayrollAdvance
    {
        return DB::transaction(function () use ($advanceId, $employeeId, $action) {
            // Lock the advance first, then the treasury inside record(): the canonical
            // order. Without the lock two concurrent approvals both read `pending` and
            // the drawer is emptied twice for one request.
            $advance = PayrollAdvance::lockForUpdate()->findOrFail($advanceId);

            if ($advance->status !== PayrollAdvanceStatus::PENDING) {
                throw ValidationException::withMessages([
                    'advance' => 'This advance has already been actioned.',
                ]);
            }

            $advance->status = $action === 'approve'
                ? PayrollAdvanceStatus::APPROVED->value
                : PayrollAdvanceStatus::REJECTED->value;
            $advance->actioned_by = $employeeId;
            $advance->actioned_at = now();
            $advance->save();

            if ($action === 'approve') {
                // Cash leaves the drawer only on approval; rejecting moves no money.
                $this->treasuryService->record($advance->branch_id, $employeeId, [
                    'transaction_type' => TreasuryLogType::EXPENSE->value,
                    'category' => TreasuryCategory::PAYROLL_ADVANCE->value,
                    'title' => 'Payroll advance',
                    'description' => $advance->reason,
                    'paid_usd' => 0,
                    'paid_syp_new' => (float) $advance->amount,
                    'source_type' => 'payroll_advances',
                    'source_id' => $advance->id,
                ]);
            }

            // Both outcomes are audited. A rejection moves no money, but "who refused
            // this advance, and when" is exactly the question an audit trail is asked.
            $this->audit->record(
                AuditAction::ACTION_ADVANCE->value,
                'PayrollAdvances',
                (string) $advance->id,
                [
                    'action' => $action,
                    'status' => $advance->status instanceof \BackedEnum
                        ? $advance->status->value
                        : $advance->status,
                    'amount' => (float) $advance->amount,
                    'branch_id' => $advance->branch_id,
                ],
            );

            return $advance;
        });
    }
}
