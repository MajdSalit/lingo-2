<?php

namespace App\Services\Accountant;

use App\Enums\AttendanceStatus;
use App\Enums\AuditAction;
use App\Enums\PayrollAdvanceStatus;
use App\Enums\PayrollApprovalStatus;
use App\Enums\TreasuryCategory;
use App\Enums\TreasuryLogType;
use App\Exceptions\Accountant\AccountantApiException;
use App\Interfaces\Accountant\AccountantPayrollServiceInterface;
use App\Interfaces\Accountant\TreasuryServiceInterface;
use App\Models\EmployeeLedger;
use App\Models\EmployeePayroll;
use App\Models\MainTreasuryLog;
use App\Models\PayrollAdvance;
use App\Models\PayrollPeriod;
use App\Models\StudentSessionReservation;
use App\Models\Teacher;
use App\Models\TeacherPayroll;
use App\Models\TeacherSessionPrice;
use App\Models\User;
use App\Services\Accountant\Concerns\RefusesCancelledCurrency;
use App\Services\AuditLogger;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Override;

class AccountantPayrollService implements AccountantPayrollServiceInterface
{
    // The §2.2 refusal, shared with InventoryService and StudentFinanceService rather
    // than copied a third time: a safety rule written four times is a rule that will be
    // right in three of them.
    use RefusesCancelledCurrency;

    /**
     * The contract's message, verbatim: "a salary cannot be disbursed before the finance
     * manager has confirmed the payroll funds were received". It is the single rule the
     * payroll_periods table was built to enforce (spec §2.6), so it is pinned as a
     * constant rather than typed at the one call site that raises it today.
     */
    private const FUNDS_NOT_RECEIVED_MESSAGE = 'لا يمكن صرف الراتب قبل تأكيد استلام الأموال المخصصة للرواتب من المدير المالي';

    /**
     * The period ladder of spec §2.6: which state each state may move to, and nothing
     * else. Written as data rather than as a guard per method so the whole machine can be
     * read in one place — the failure this shape prevents is a rung that is legal going up
     * in one method and going down in another.
     *
     * `rejected` returns to `pending_approval`, which is a resubmission, not a rung
     * backwards: the month goes back to the manager with the reason cleared.
     * `paid` is terminal.
     *
     * @var array<string, list<string>>
     */
    private const PERIOD_LADDER = [
        'draft' => ['pending_approval'],
        'pending_approval' => ['payroll_approved', 'rejected'],
        'payroll_approved' => ['funds_requested'],
        'funds_requested' => ['funds_sent_notification'],
        'funds_sent_notification' => ['funds_received'],
        'funds_received' => ['paid'],
        'rejected' => ['pending_approval'],
        'paid' => [],
    ];

    /**
     * The period states in which a payslip may still be edited (spec §4, endpoint 17 —
     * "قبل الاعتماد فقط", before approval only). Everything from `payroll_approved`
     * onwards is a figure somebody has already signed off, asked head office for, or been
     * sent money against.
     *
     * @var list<string>
     */
    private const EDITABLE_PERIOD_STATES = ['draft', 'pending_approval', 'rejected'];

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
    public function submitForApproval(int $month, int $year, ?int $branchId = null, ?int $employeeId = null): int
    {
        return DB::transaction(function () use ($month, $year, $branchId, $employeeId) {
            // Only drafts move. An approved row must never be dragged back.
            $staff = EmployeePayroll::where('month', $month)->where('year', $year)
                ->where('status', 'draft')->update(['status' => 'pending_approval']);

            $teachers = TeacherPayroll::where('month', $month)->where('year', $year)
                ->where('status', 'draft')->update(['status' => 'pending_approval']);

            // Phase 4: the same submission, recorded once for the MONTH. The per-person
            // flips above say "this payslip is ready"; the period row says "the branch
            // sent August up", which is the fact the approval ladder of spec §2.6 runs
            // on and the only thing that ever fills submitted_by / submitted_at.
            //
            // Guarded on $branchId because the pre-Phase-4 callers — and the unit tests —
            // pass two arguments and have no branch to name. Without one there is no row
            // to open: payroll_periods is unique per (branch, month, year) and a
            // branchless period is not a period.
            if ($branchId !== null) {
                $this->openPeriod($month, $year, $branchId, $employeeId);
            }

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

    // ======================================================================================
    //  Phase 4 — the payroll period's approval ladder, and the two per-record operations
    //  it gates (spec §2.6, §2.7, endpoints 12-18).
    //
    //  CANONICAL LOCK ORDER FOR EVERYTHING BELOW: period -> payslip -> treasury. The
    //  period is the coarser row and the one both per-record operations consult, so it is
    //  taken first every time; the treasury is taken last, inside record(), exactly as
    //  every other money path in this role does. Phase 1 shipped two deadlocks by
    //  inverting an order, one confirmed with a live ERROR 1205.
    // ======================================================================================

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function approvePeriod(int $month, int $year, int $branchId, int $employeeId): PayrollPeriod
    {
        return DB::transaction(function () use ($month, $year, $branchId, $employeeId) {
            $period = $this->lockedPeriod($month, $year, $branchId);
            $this->assertPeriodAllows($period, PayrollApprovalStatus::PAYROLL_APPROVED);

            $period->approval_status = PayrollApprovalStatus::PAYROLL_APPROVED->value;
            $period->approved_by = $employeeId;
            $period->approved_at = now();
            // A period must never read approved while still carrying the reason it was
            // refused: the two together are a row nobody can act on without opening the
            // history to find out which of them is stale.
            $period->rejection_reason = null;
            $period->save();

            // The per-person `status` columns are deliberately NOT touched (spec §2.6).
            // They answer a different question — "is this payslip ready?" — and the whole
            // reason this table exists is that duplicating the month's state across every
            // payslip lets two people's rows disagree about whether August was approved.

            $this->audit->record(
                AuditAction::APPROVE_PAYROLL->value,
                'PayrollPeriods',
                (string) $period->id,
                [
                    'branch_id' => $branchId,
                    'month' => $month,
                    'year' => $year,
                    'approved_by' => $employeeId,
                ],
            );

            return $period;
        });
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function rejectPeriod(int $month, int $year, int $branchId, int $employeeId, string $reason): PayrollPeriod
    {
        return DB::transaction(function () use ($month, $year, $branchId, $employeeId, $reason) {
            $period = $this->lockedPeriod($month, $year, $branchId);
            $this->assertPeriodAllows($period, PayrollApprovalStatus::REJECTED);

            $period->approval_status = PayrollApprovalStatus::REJECTED->value;
            $period->rejection_reason = $reason;
            // The same column as an approval, on purpose: it records who ruled on the
            // month, and a rejection is a ruling. approved_at is left alone — the month
            // was not approved, and stamping it would make a refused period look signed.
            $period->approved_by = $employeeId;
            $period->save();

            // Audited even though no money moved and no payslip changed: "who refused
            // August, and why" is precisely the question the trail is opened to answer,
            // and the reason lives only on a row a resubmission is about to clear.
            $this->audit->record(
                AuditAction::REJECT_PAYROLL->value,
                'PayrollPeriods',
                (string) $period->id,
                [
                    'branch_id' => $branchId,
                    'month' => $month,
                    'year' => $year,
                    'rejected_by' => $employeeId,
                    'reason' => $reason,
                ],
            );

            return $period;
        });
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function requestFunds(int $month, int $year, int $branchId, int $employeeId, ?float $amount = null): PayrollPeriod
    {
        return DB::transaction(function () use ($month, $year, $branchId, $amount) {
            $period = $this->lockedPeriod($month, $year, $branchId);
            $this->assertPeriodAllows($period, PayrollApprovalStatus::FUNDS_REQUESTED);

            // Defaulted to what the sheet itself adds up to, rather than made required.
            // A hand-typed total is a third number free to disagree with the two it sums,
            // and the branch would be retyping a figure this service can read.
            // $employeeId is not stored: payroll_periods records who SUBMITTED, who
            // APPROVED and who CONFIRMED THE FUNDS (spec §3.4), and has no column for who
            // asked head office or who reported the transfer. It stays in the signature so
            // all five rungs read alike, and the Logged decorator puts it in the log —
            // which is the only place those two acts are recorded at all.
            $period->requested_amount_syp_new = $amount === null
                ? $this->sheetNetTotal($month, $year, $branchId)
                : round($amount, 2);
            $period->approval_status = PayrollApprovalStatus::FUNDS_REQUESTED->value;
            $period->funds_requested_at = now();
            $period->save();

            return $period;
        });
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function recordFundsTransfer(int $month, int $year, int $branchId, int $employeeId, float $amount): PayrollPeriod
    {
        return DB::transaction(function () use ($month, $year, $branchId, $amount) {
            $period = $this->lockedPeriod($month, $year, $branchId);
            $this->assertPeriodAllows($period, PayrollApprovalStatus::FUNDS_SENT_NOTIFICATION);

            // $employeeId is not stored here either — see requestFunds().
            //
            // NOT defaulted to the requested amount, and kept in its own column: the
            // difference between what was asked for and what arrived is the thing the
            // accountant chases, and a single column would lose it the moment a partial
            // transfer landed.
            $period->transferred_amount_syp_new = round($amount, 2);
            $period->approval_status = PayrollApprovalStatus::FUNDS_SENT_NOTIFICATION->value;
            $period->funds_sent_at = now();
            $period->save();

            // No treasury voucher. This is head office saying the money is on its way,
            // not cash crossing this branch's counter — booking it here would credit a
            // drawer that is still empty, and the salaries are booked out of it one by
            // one by payRecord() anyway.

            return $period;
        });
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function confirmFunds(int $month, int $year, int $branchId, int $employeeId): PayrollPeriod
    {
        return DB::transaction(function () use ($month, $year, $branchId, $employeeId) {
            $period = $this->lockedPeriod($month, $year, $branchId);
            $this->assertPeriodAllows($period, PayrollApprovalStatus::FUNDS_RECEIVED);

            $period->approval_status = PayrollApprovalStatus::FUNDS_RECEIVED->value;
            $period->funds_confirmed_by = $employeeId;
            $period->funds_received_at = now();
            $period->save();

            return $period;
        });
    }

    /**
     * {@inheritDoc}
     *
     * The two payroll tables are NOT symmetric, and that is the whole difficulty here:
     * base pay is `base_salary` on a staff row and `gross_salary` on a teacher's,
     * additions are `total_commissions` against `bonus`, and the net is **`net_pay`
     * against `net_salary`**. Writing `net_pay` on a teacher row does nothing at all —
     * no error, no change — so the mapping is per prefix and the net is recomputed with
     * the column set that row actually has.
     */
    #[Override]
    public function updateRecord(string $recordId, array $data, int $branchId, int $employeeId): Model
    {
        // Both refusals before anything is read or written, so neither costs a rollback.
        $this->refuseCancelledCurrency($data);
        $this->refuseHourlyPay($data);

        [$prefix, $id] = $this->parseRecordId($recordId);

        // Read UNLOCKED, and only to learn which month this payslip belongs to. The lock
        // order is period -> payslip, so the period has to be taken first, and it cannot
        // be named without reading the row. Reading is not locking; the authoritative
        // re-read under the lock is a few lines down, after the period is held.
        $unlocked = $this->findRecord($prefix, $id, $branchId);

        return DB::transaction(function () use ($prefix, $id, $branchId, $data, $unlocked) {
            $period = PayrollPeriod::where('branch_id', $branchId)
                ->where('month', $unlocked->month)
                ->where('year', $unlocked->year)
                ->lockForUpdate()
                ->first();

            // A month with no period row has never been submitted, so it is still a
            // draft in every sense — editable. Only a period that has actually been
            // signed off closes the sheet.
            if ($period !== null && ! in_array($this->periodStatus($period), self::EDITABLE_PERIOD_STATES, true)) {
                throw AccountantApiException::conflict(
                    'This payroll period has already been approved, so its records can no longer be edited. '
                    .'Payslips may only be corrected before approval.'
                );
            }

            $record = $this->lockRecord($prefix, $id, $branchId);

            if ($prefix === 'EMP') {
                $this->applyIfPresent($record, $data, [
                    'baseSalarySYPNew' => 'base_salary',
                    'bonusesSYPNew' => 'total_commissions',
                    'deductionsSYPNew' => 'total_deductions',
                ]);

                // Recomputed here, never taken from the body: a client-supplied net is a
                // fourth number free to disagree with the three it sums.
                $record->net_pay = round(
                    (float) $record->base_salary
                    + (float) $record->total_commissions
                    - (float) $record->total_deductions,
                    2
                );
            } else {
                $this->applyIfPresent($record, $data, [
                    'baseSalarySYPNew' => 'gross_salary',
                    'bonusesSYPNew' => 'bonus',
                    'deductionsSYPNew' => 'deductions',
                ]);

                // A teacher's net carries two more terms than a staff member's: last
                // month's remainder is still owed and an advance has already been handed
                // over, so both belong in what is left to pay.
                $record->net_salary = round(
                    (float) $record->gross_salary
                    + (float) $record->bonus
                    + (float) $record->previous_month_remainder
                    - (float) $record->deductions
                    - (float) $record->advance_amount,
                    2
                );
            }

            $record->save();

            // No audit line: AuditAction has no case for editing a payslip (spec §4.3
            // lists nine, and this is not one of them), and inventing a value here would
            // be swallowed by record()'s own guard and lost in silence. Recorded as an
            // open item rather than papered over.

            return $record;
        });
    }

    /**
     * {@inheritDoc}
     *
     * The 409 below is the rule the whole payroll_periods table exists for. Everything
     * else in this method is bookkeeping around it.
     */
    #[Override]
    public function payRecord(string $recordId, array $data, int $branchId, int $employeeId): Model
    {
        $this->refuseCancelledCurrency($data);

        [$prefix, $id] = $this->parseRecordId($recordId);

        // Unlocked, to learn the month. Same reasoning as updateRecord().
        $unlocked = $this->findRecord($prefix, $id, $branchId);

        return DB::transaction(function () use ($prefix, $id, $branchId, $employeeId, $data, $unlocked) {
            $period = PayrollPeriod::where('branch_id', $branchId)
                ->where('month', $unlocked->month)
                ->where('year', $unlocked->year)
                ->lockForUpdate()
                ->first();

            // THE GATE. A missing period row fails it for the same reason a `draft` one
            // does: nobody has confirmed the money landed, so there is nothing here to
            // hand over.
            if ($period === null || $this->periodStatus($period) !== PayrollApprovalStatus::FUNDS_RECEIVED->value) {
                throw AccountantApiException::conflict(self::FUNDS_NOT_RECEIVED_MESSAGE);
            }

            $record = $this->lockRecord($prefix, $id, $branchId);

            // Re-read under the lock, which is what makes it a guard rather than a
            // suggestion: two cashiers clicking pay on the same payslip both saw it
            // unpaid a moment ago, and the second one now sees this.
            if ($record->status === 'paid') {
                throw AccountantApiException::conflict('This salary has already been paid.');
            }

            $net = round((float) ($prefix === 'EMP' ? $record->net_pay : $record->net_salary), 2);

            if ($net <= 0) {
                // record() would accept a zero voucher and the drawer would not move, so
                // the row would read `paid` against a receipt for nothing.
                throw AccountantApiException::conflict(
                    'This payroll record has nothing left to disburse. Correct the payslip first.'
                );
            }

            // Through record(), never into main_treasury_logs (spec §2.3): it holds the
            // exchange-rate guard, the negative-amount guard, the drawer lock and its own
            // audit line, and it takes the treasury lock LAST — which is what the order
            // above exists to guarantee.
            //
            // Booked entirely in the new pound. The amount is the payslip's own net, not
            // a figure from the body: a salary is the number both sides already agreed
            // on, and accepting another one here would invent a partial-salary concept
            // that no column records.
            $log = $this->treasuryService->record($branchId, $employeeId, [
                'transaction_type' => TreasuryLogType::EXPENSE->value,
                'category' => TreasuryCategory::SALARY->value,
                'title' => 'Salary payment',
                'description' => $data['description']
                    ?? sprintf('Salary for %s-%d covering %02d-%d', $prefix, $record->id, $record->month, $record->year),
                'paid_usd' => 0,
                'paid_syp_new' => $net,
                'source_type' => $prefix === 'EMP' ? 'employee_payrolls' : 'teacher_payrolls',
                'source_id' => $record->id,
            ]);

            $record->status = 'paid';
            $record->save();

            // The last rung of the ladder, and the only way anything reaches it: a period
            // is `paid` exactly when it has no payslip left unpaid. Counted inside this
            // transaction and after the save above, so the row just paid counts as paid.
            $this->closePeriodIfFullyPaid($period, $branchId);

            $this->audit->record(
                AuditAction::PAY_PAYROLL_RECORD->value,
                'PayrollRecords',
                // The COMPOSITE id, which is what the operation was addressed by and
                // what somebody reading the trail has in front of them. The bare integer
                // would name two different people (spec §2.7).
                $prefix.'-'.$record->id,
                [
                    'branch_id' => $branchId,
                    'month' => (int) $record->month,
                    'year' => (int) $record->year,
                    'amount_syp_new' => $net,
                    'treasury_log_id' => $log->id,
                    'paid_by' => $employeeId,
                ],
            );

            // Handed to the Resource as a relation rather than written to a column: these
            // tables have nowhere to store a voucher id, and inventing one here would be
            // a migration in the middle of a money path.
            return $record->setRelation('paymentLog', $log);
        });
    }

    // ---- internals ---------------------------------------------------------------------

    /**
     * Opens — or re-opens — the period row for a submitted month. Called from inside
     * submitForApproval()'s transaction.
     */
    private function openPeriod(int $month, int $year, int $branchId, ?int $employeeId): PayrollPeriod
    {
        $period = PayrollPeriod::where('branch_id', $branchId)
            ->where('month', $month)
            ->where('year', $year)
            ->lockForUpdate()
            ->first()
            ?? new PayrollPeriod([
                'branch_id' => $branchId,
                'month' => $month,
                'year' => $year,
                'approval_status' => PayrollApprovalStatus::DRAFT->value,
            ]);

        // Through the same ladder as every other transition, so a month that has already
        // been approved — or paid — cannot be dragged back to pending_approval by somebody
        // re-submitting the sheet. submitForApproval() picks up `draft` payslips only for
        // exactly the same reason.
        if (in_array(
            PayrollApprovalStatus::PENDING_APPROVAL->value,
            self::PERIOD_LADDER[$this->periodStatus($period)] ?? [],
            true
        )) {
            $period->approval_status = PayrollApprovalStatus::PENDING_APPROVAL->value;
            $period->submitted_at = now();
            // Kept when the caller has no employee to name, rather than nulled: losing
            // who submitted it is worse than recording the first submitter twice.
            $period->submitted_by = $employeeId ?? $period->submitted_by;
            // A resubmission clears the refusal. A row reading pending_approval while
            // still carrying last time's reason is two answers to one question.
            $period->rejection_reason = null;
        }

        // Outside the guard: a period being opened for the first time has to be persisted
        // even in the (unreachable) case where the ladder refuses the move.
        $period->save();

        return $period;
    }

    /**
     * The period row a transition was addressed to, held for the rest of the transaction.
     *
     * 409 rather than 404 when it is missing: the row's absence is a fact about where the
     * process is, not about a bad URL, and the caller can retry after submitting the
     * sheet — which is exactly what 409 means and 404 does not.
     */
    private function lockedPeriod(int $month, int $year, int $branchId): PayrollPeriod
    {
        // No BelongsToBranch on PayrollPeriod (spec §3.4), so the branch predicate is
        // written by hand — and being written by hand it also fences the operation: a
        // period at another branch is simply not found, and nothing is written.
        $period = PayrollPeriod::where('branch_id', $branchId)
            ->where('month', $month)
            ->where('year', $year)
            ->lockForUpdate()
            ->first();

        if ($period === null) {
            throw AccountantApiException::conflict(
                'No payroll sheet has been submitted for this period at your branch, so there is '
                .'nothing to act on yet. Submit the sheet for approval first.'
            );
        }

        return $period;
    }

    /**
     * The ladder of spec §2.6, enforced in one place.
     *
     * **409, not the 400 the shipment ladder answers.** A shipment can never walk back
     * down its ladder from any state, so there is no state the caller could wait for —
     * which is what makes 400 right there. Here every rung IS reachable, just not yet:
     * the caller has to wait for the month to get there, and 409 is the code that says so.
     */
    private function assertPeriodAllows(PayrollPeriod $period, PayrollApprovalStatus $target): void
    {
        $current = $this->periodStatus($period);

        if (! in_array($target->value, self::PERIOD_LADDER[$current] ?? [], true)) {
            throw AccountantApiException::conflict(
                "This payroll period is '{$current}' and cannot move to '{$target->value}'."
            );
        }
    }

    /**
     * The period's state as a plain string.
     *
     * The column is cast to PayrollApprovalStatus, but a value just assigned as a string
     * comes back as a string until the model is refreshed, and a `===` between the two is
     * false — which would silently open every gate in this file.
     */
    private function periodStatus(PayrollPeriod $period): string
    {
        $status = $period->approval_status;

        return $status instanceof PayrollApprovalStatus ? $status->value : (string) $status;
    }

    /** What the month's payslips actually add up to, both tables, net of everything. */
    private function sheetNetTotal(int $month, int $year, int $branchId): float
    {
        $staff = (float) EmployeePayroll::withoutGlobalScope('branch')
            ->where('branch_id', $branchId)->where('month', $month)->where('year', $year)
            ->sum('net_pay');

        // net_salary, not net_pay — the teacher table spells the same concept differently
        // and the wrong column here would sum a column that does not exist and return 0.
        $teachers = (float) TeacherPayroll::withoutGlobalScope('branch')
            ->where('branch_id', $branchId)->where('month', $month)->where('year', $year)
            ->sum('net_salary');

        return round($staff + $teachers, 2);
    }

    /**
     * The period reaches `paid` when nothing is left unpaid — never by being told so.
     *
     * Called inside payRecord()'s transaction while the period row is locked. A month
     * with no payslips at all is left alone: "everything is paid" is not true of a sheet
     * that was never written.
     */
    private function closePeriodIfFullyPaid(PayrollPeriod $period, int $branchId): void
    {
        $month = (int) $period->month;
        $year = (int) $period->year;

        $staff = EmployeePayroll::withoutGlobalScope('branch')
            ->where('branch_id', $branchId)->where('month', $month)->where('year', $year);

        $teachers = TeacherPayroll::withoutGlobalScope('branch')
            ->where('branch_id', $branchId)->where('month', $month)->where('year', $year);

        if ((clone $staff)->count() + (clone $teachers)->count() === 0) {
            return;
        }

        $unpaid = (clone $staff)->where('status', '!=', 'paid')->count()
            + (clone $teachers)->where('status', '!=', 'paid')->count();

        if ($unpaid === 0) {
            $period->approval_status = PayrollApprovalStatus::PAID->value;
            $period->save();
        }
    }

    /**
     * The composite id of spec §2.7, split into its table and its key.
     *
     * A bare integer is refused rather than guessed: teachers and staff are paid from two
     * different tables, so `101` names two different people and guessing picks the wrong
     * one's salary half the time.
     *
     * @return array{0: string, 1: int}
     */
    private function parseRecordId(string $recordId): array
    {
        // Case-insensitive on the prefix alone. `emp-12` is unambiguously the same
        // payslip; there is nothing to guess.
        if (preg_match('/^(EMP|TCH)-(\d+)$/i', trim($recordId), $matches) !== 1) {
            throw ValidationException::withMessages([
                'id' => 'A payroll record id must be EMP-{id} for a staff payslip or TCH-{id} for a '
                    .'teacher payslip. Staff and teachers are paid from two different tables, so a '
                    .'bare number does not identify one person.',
            ]);
        }

        return [strtoupper($matches[1]), (int) $matches[2]];
    }

    /** Which model a prefix addresses. */
    private function recordModel(string $prefix): string
    {
        return $prefix === 'EMP' ? EmployeePayroll::class : TeacherPayroll::class;
    }

    /**
     * The payslip, unlocked, fenced to the caller's branch.
     *
     * 404 for a row that does not exist (the id is a route parameter, not a field, which
     * is the same call payout() makes) and 403 for one at another branch — before
     * anything is written, and told apart on purpose: "no such payslip" and "not yours"
     * are different facts and merging them would send an accountant hunting for a row
     * that is sitting there.
     */
    private function findRecord(string $prefix, int $id, int $branchId): Model
    {
        $model = $this->recordModel($prefix);

        // withoutGlobalScope('branch') and an explicit predicate: the services are
        // reachable outside a request, where the scope has no employee to read a branch
        // from and would find everything.
        $record = $model::withoutGlobalScope('branch')->whereKey($id)->firstOrFail();

        if ((int) $record->branch_id !== $branchId) {
            throw AccountantApiException::forbidden(
                'Unauthorized. You may only work on payroll records at your own branch.'
            );
        }

        return $record;
    }

    /** The same row again, under its lock, inside the transaction. */
    private function lockRecord(string $prefix, int $id, int $branchId): Model
    {
        $model = $this->recordModel($prefix);

        $record = $model::withoutGlobalScope('branch')->whereKey($id)->lockForUpdate()->firstOrFail();

        // Re-checked under the lock rather than trusted from the unlocked read: a row
        // cannot change branch today, but the guard costs nothing and the day it can, the
        // failure would be money leaving the wrong drawer.
        if ((int) $record->branch_id !== $branchId) {
            throw AccountantApiException::forbidden(
                'Unauthorized. You may only work on payroll records at your own branch.'
            );
        }

        return $record;
    }

    /**
     * Copies the body's keys onto the row's columns — but only the keys that were sent.
     *
     * A PUT here is a correction of one or two figures, not a replacement of the payslip:
     * treating an absent key as zero would wipe a deduction the caller never mentioned.
     *
     * @param  array<string, string>  $map  body key => column
     */
    private function applyIfPresent(Model $record, array $data, array $map): void
    {
        foreach ($map as $key => $column) {
            if (array_key_exists($key, $data) && $data[$key] !== null) {
                $record->{$column} = round((float) $data[$key], 2);
            }
        }
    }

    /**
     * The hourly-pay legs the v4 body carries for a teacher, refused rather than dropped.
     *
     * `teacher_payrolls` has no hourly-rate and no hours column, and neither does
     * `employee_payrolls`. Phase 1 already recorded `hourly_rate_syp_new` as STUBBED for
     * the same reason: `teacher_session_prices` stores a per-SESSION price, and this
     * project pays teachers by the session everywhere it pays them at all —
     * `total_singular_sessions` / `total_plural_sessions` are the columns that exist.
     *
     * Accepting the keys and writing nothing is the `sypOld` mistake in a different
     * costume: the accountant would be told the rate was saved, and next month nobody
     * could say what rate had been used. Adding the columns was the alternative and was
     * rejected deliberately — it would introduce a second, unbacked pay model that
     * nothing computes, nothing seeds and no other endpoint reads, and it would put
     * `gross_salary` under two authors. The schema delta for this phase is also closed:
     * the ERD (plan Task 7) is drawn and committed against exactly five new tables and
     * four new columns.
     *
     * So the field is refused, loudly, with the field that IS persisted named in the
     * message.
     */
    private function refuseHourlyPay(array $data): void
    {
        foreach (['hourlyRateSYPNew', 'hoursWorked'] as $key) {
            if (($data[$key] ?? null) !== null) {
                throw ValidationException::withMessages([
                    $key => 'Hourly pay is not recorded by this system: teachers are paid per session, '
                        .'and no payroll table has an hourly rate or an hours column. Send the total as '
                        .'baseSalarySYPNew instead — nothing here can store the rate it was worked out from.',
                ]);
            }
        }
    }
}
