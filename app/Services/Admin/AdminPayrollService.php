<?php

namespace App\Services\Admin;

use App\Enums\AttendanceStatus;
use App\Interfaces\Accountant\AccountantPayrollServiceInterface;
use App\Interfaces\Admin\AdminPayrollServiceInterface;
use App\Models\EmployeePayroll;
use App\Models\PayrollPeriod;
use App\Models\StudentSessionReservation;
use App\Models\TeacherPayroll;
use App\Models\TeacherSessionPrice;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * Admin payroll (spec §3, §5.1).
 *
 * THE MODEL, stated once at the top of the file it governs:
 *
 *   grossTotal = total_singular_sessions × plural_session_price
 *              + total_plural_sessions   × dual_session_price
 *   totalHours = Σ (duration_minutes of each ATTENDED session's language) ÷ 60
 *   hourRate   = grossTotal ÷ totalHours          (0 when totalHours is 0)
 *
 * Sessions PAY. Hours are REPORTED. There is no stored hourly rate and this class
 * must never gain one — spec §2.3 rejects `teachers.hourly_rate` by name, because a
 * stored rate would put `gross_salary` under two authors that could disagree.
 *
 * Everything below is computed at read time; `teacher_payrolls` has no `hours` column.
 */
class AdminPayrollService implements AdminPayrollServiceInterface
{
    /** Currency of the whole payroll surface. SYP-new only — spec decision 8. */
    private const CURRENCY = 'SYP';

    /**
     * The visibility lock Admin\PayrollService already enforces, preserved (spec §5.1).
     * A draft payslip is the accountant's working copy; the admin never sees one.
     */
    private const HIDDEN_STATUS = 'draft';

    /** Minutes-by-date memo, so a row asked for twice in one request is queried once. */
    private array $minutesMemo = [];

    public function __construct(private AccountantPayrollServiceInterface $accountantPayroll) {}

    /**
     * {@inheritDoc}
     */
    public function index(int $branchId, string $month, string $role, int $perPage = 10): array
    {
        [$start, $end] = $this->monthBounds($month);

        $base = $this->baseQuery($branchId, $role, $start);

        // totals sum the WHOLE filtered set, from a clone taken before pagination —
        // the shape Admin\PayrollService already uses. A page-local total would silently
        // change meaning as the reader clicked through.
        $all = (clone $base)->get();

        /** @var LengthAwarePaginator $paginator */
        $paginator = $base->paginate($perPage, ['*'], 'page', request()->integer('page', 1));

        $prices = $role === 'Teacher' ? $this->pricesByTeacher($branchId) : [];

        $shape = fn ($row) => $role === 'Teacher'
            ? $this->teacherLine($row, $prices[$row->teacher_id] ?? null, $start, $end)
            : $this->employeeLine($row);

        $items = $paginator->getCollection()->map($shape)->values()->all();
        $everything = $all->map($shape);

        return [
            'items' => $items,
            'totals' => [
                'grossTotal' => round((float) $everything->sum('grossTotal'), 2),
                'totalHours' => round((float) $everything->sum('totalHours'), 2),
                'deductions' => round((float) $everything->sum('deductions'), 2),
                'netSalary' => round((float) $everything->sum('netSalary'), 2),
                'currency' => self::CURRENCY,
            ],
            'paginator' => $paginator,
        ];
    }

    /**
     * {@inheritDoc}
     *
     * 404 when the teacher has no visible payslip for the month at this branch — which
     * is also how another branch's payroll stays invisible: the branch predicate is part
     * of the lookup, so a foreign teacher is simply not found rather than refused with a
     * message that would confirm the row exists.
     */
    public function details(int $branchId, int $teacherId, string $month): array
    {
        [$start, $end] = $this->monthBounds($month);

        $row = TeacherPayroll::withoutGlobalScopes()
            ->where('branch_id', $branchId)
            ->where('teacher_id', $teacherId)
            ->where('month', $start->month)
            ->where('year', $start->year)
            ->where('status', '!=', self::HIDDEN_STATUS)
            ->first();

        if ($row === null) {
            throw (new ModelNotFoundException)->setModel(TeacherPayroll::class, [$teacherId]);
        }

        $line = $this->teacherLine($row, $this->pricesByTeacher($branchId)[$teacherId] ?? null, $start, $end);

        $hourRate = $line['hourRate'];
        $dailyLogs = [];

        foreach ($this->minutesByDate($teacherId, $start, $end) as $date => $minutes) {
            $hours = round($minutes / 60, 2);

            $dailyLogs[] = [
                'date' => $date,
                'day' => Carbon::parse($date)->format('l'),
                'hours' => $hours,
                'hourRate' => $hourRate,
                'dailyTotal' => round($hours * $hourRate, 2),
                'currency' => self::CURRENCY,
            ];
        }

        return $line + [
            // "NOV 2025" — space, not hyphen, per the contract's own example (spec §5.1).
            'period' => strtoupper($start->format('M')).' '.$start->year,
            'dailyLogs' => $dailyLogs,
        ];
    }

    /**
     * {@inheritDoc}
     *
     * Delegates to the Accountant's payroll_periods ladder rather than duplicating it —
     * one definition of "approved", one audit trail (spec §4.2). `{reportId}` is a
     * payroll_periods id; the Accountant method addresses a month, so the id is
     * translated to (month, year) here after its branch has been checked.
     */
    public function approve(int $branchId, int $reportId, int $employeeId): array
    {
        $period = $this->periodAtBranch($branchId, $reportId);

        $approved = $this->accountantPayroll->approvePeriod(
            $period->month, $period->year, $branchId, $employeeId
        );

        return [
            'reportId' => $approved->id,
            'month' => $approved->month,
            'year' => $approved->year,
            'monthName' => Carbon::create($approved->year, $approved->month, 1)->format('F'),
            'status' => 'Approved',
            'approvedAt' => optional($approved->approved_at)->toIso8601String(),
        ];
    }

    /**
     * {@inheritDoc}
     */
    public function confirmFunds(int $branchId, int $reportId, int $employeeId): array
    {
        $period = $this->periodAtBranch($branchId, $reportId);

        $confirmed = $this->accountantPayroll->confirmFunds(
            $period->month, $period->year, $branchId, $employeeId
        );

        return [
            'reportId' => $confirmed->id,
            'month' => $confirmed->month,
            'year' => $confirmed->year,
            'status' => 'Fund Confirmed',
            'confirmedAt' => optional($confirmed->funds_received_at)->toIso8601String(),
        ];
    }

    // ==================================================================================
    //  The arithmetic
    // ==================================================================================

    /**
     * Spec §3, decision 3: singular sessions are paid at `plural_session_price` and
     * plural sessions at `dual_session_price`. The names do not line up across the two
     * tables — this is the pairing the owner ruled on, and it is why this is a named
     * method rather than an expression inlined at three call sites.
     */
    private function gross(TeacherPayroll $row, ?TeacherSessionPrice $price): array
    {
        $singularUnit = (float) ($price?->plural_session_price ?? 0);
        $dualUnit = (float) ($price?->dual_session_price ?? 0);

        $singularCount = (int) $row->total_singular_sessions;
        $dualCount = (int) $row->total_plural_sessions;

        return [
            'singular' => [
                'count' => $singularCount,
                'unitPrice' => $singularUnit,
                'total' => $singularCount * $singularUnit,
            ],
            'dual' => [
                'count' => $dualCount,
                'unitPrice' => $dualUnit,
                'total' => $dualCount * $dualUnit,
            ],
            'grossTotal' => $singularCount * $singularUnit + $dualCount * $dualUnit,
        ];
    }

    /**
     * Hours worked in a month, from spec §3. Hours are REPORTED, never paid.
     *
     * A session's length comes from its language (`language_session_durations`), reached
     * through student_course -> courses -> languages. A language with no row contributes
     * 0 minutes rather than aborting: a missing duration is a configuration gap, not a
     * payroll failure, and inventing 60 would silently misstate hours.
     *
     * Only `attended` sessions count toward minutes. A `scheduled` row is a booking, not
     * work — the same rule AccountantPayrollService::timesheet() already applies. Such a
     * date is still returned, with 0 minutes, because the contract's own dailyLogs
     * example carries a zero row (spec §3).
     *
     * Returns minutes keyed by 'Y-m-d' so the monthly total and getPayrollDetails'
     * dailyLogs come from one query rather than two that could disagree.
     *
     * @return array<string, int> date => minutes
     */
    private function minutesByDate(int $teacherId, Carbon $start, Carbon $end): array
    {
        $key = $teacherId.'|'.$start->toDateString();

        if (array_key_exists($key, $this->minutesMemo)) {
            return $this->minutesMemo[$key];
        }

        $rows = StudentSessionReservation::query()
            ->join('lesson_plans', 'lesson_plans.id', '=', 'student_session_reservations.lesson_plan_id')
            ->join('student_course', 'student_course.id', '=', 'student_session_reservations.student_course_id')
            ->join('courses', 'courses.id', '=', 'student_course.course_id')
            // leftJoin, deliberately: an inner join would DROP a session whose language has
            // no duration row, quietly reducing the count. The left join keeps the day and
            // reports 0 minutes for it.
            ->leftJoin('language_session_durations', 'language_session_durations.language_id', '=', 'courses.language_id')
            ->where('lesson_plans.teacher_id', $teacherId)
            ->whereDate('student_session_reservations.session_date', '>=', $start->toDateString())
            ->whereDate('student_session_reservations.session_date', '<=', $end->toDateString())
            ->get([
                'student_session_reservations.session_date',
                'student_session_reservations.attended',
                'language_session_durations.duration_minutes',
            ]);

        $byDate = [];

        foreach ($rows as $row) {
            $date = Carbon::parse($row->session_date)->toDateString();
            $attended = $row->attended instanceof AttendanceStatus
                ? $row->attended->value
                : (string) $row->attended;

            $minutes = $attended === AttendanceStatus::ATTENDED->value
                ? (int) ($row->duration_minutes ?? 0)
                : 0;

            $byDate[$date] = ($byDate[$date] ?? 0) + $minutes;
        }

        ksort($byDate);

        return $this->minutesMemo[$key] = $byDate;
    }

    // ==================================================================================
    //  Row shaping
    // ==================================================================================

    private function teacherLine(TeacherPayroll $row, ?TeacherSessionPrice $price, Carbon $start, Carbon $end): array
    {
        $gross = $this->gross($row, $price);
        $grossTotal = round((float) $gross['grossTotal'], 2);

        $minutes = array_sum($this->minutesByDate((int) $row->teacher_id, $start, $end));
        $totalHours = round($minutes / 60, 2);

        // Derived, never stored: hourRate × totalHours reconciles to grossTotal by
        // construction, which is the property the test suite pins.
        $hourRate = $totalHours > 0 ? round($grossTotal / $totalHours, 2) : 0.0;

        $deductions = round((float) $row->deductions, 2);

        return [
            'role' => 'Teacher',
            'id' => (int) $row->teacher_id,
            // Built explicitly. `$payroll->teacher->user->name` is null — `users` has no
            // `name` column — and is a long-standing bug in Admin\PayrollService.
            'name' => $this->fullName($row->teacher?->employee?->user),
            'totalHours' => $totalHours,
            'hourRate' => $hourRate,
            'grossTotal' => $grossTotal,
            'deductions' => $deductions,
            'netSalary' => round($grossTotal - $deductions, 2),
            'currency' => self::CURRENCY,
            'sessions' => [
                'singular' => $gross['singular'],
                'dual' => $gross['dual'],
            ],
            // From config('app.url'), not the contract's literal api.schoolplatform.com.
            'viewUrl' => rtrim((string) config('app.url'), '/')."/api/getPayrollDetails/{$row->teacher_id}",
        ];
    }

    /**
     * The Employee side reads `employee_payrolls`, which has no session columns at all:
     * staff are salaried. Hours and hourRate answer 0 rather than being omitted, so the
     * two roles return the same key set and a client does not branch on role to read it.
     */
    private function employeeLine(EmployeePayroll $row): array
    {
        $grossTotal = round((float) $row->base_salary + (float) $row->total_commissions, 2);
        $deductions = round((float) $row->total_deductions, 2);

        return [
            'role' => 'Employee',
            'id' => (int) $row->employee_id,
            'name' => $this->fullName($row->employee?->user),
            'totalHours' => 0.0,
            'hourRate' => 0.0,
            'grossTotal' => $grossTotal,
            'deductions' => $deductions,
            'netSalary' => round((float) $row->net_pay, 2),
            'currency' => self::CURRENCY,
            'sessions' => null,
            'viewUrl' => null,
        ];
    }

    // ==================================================================================
    //  Plumbing
    // ==================================================================================

    /**
     * `M-Y`, the project's month form, parsed case-insensitively: the contract's list
     * sends `Nov-2025` and its details example sends `NOV-2025` (spec §5.1).
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    private function monthBounds(string $month): array
    {
        $start = Carbon::createFromFormat('M-Y', ucfirst(strtolower(trim($month))))->startOfMonth();

        return [$start, (clone $start)->endOfMonth()];
    }

    private function baseQuery(int $branchId, string $role, Carbon $start): Builder
    {
        $query = $role === 'Teacher'
            ? TeacherPayroll::withoutGlobalScopes()->with('teacher.employee.user')
            : EmployeePayroll::withoutGlobalScopes()->with('employee.user');

        return $query
            ->where('branch_id', $branchId)
            ->where('month', $start->month)
            ->where('year', $start->year)
            // The visibility lock of spec §5.1.
            ->where('status', '!=', self::HIDDEN_STATUS)
            ->orderBy('id');
    }

    /** @return array<int, TeacherSessionPrice> teacher_id => price row */
    private function pricesByTeacher(int $branchId): array
    {
        return TeacherSessionPrice::withoutGlobalScopes()
            ->where('branch_id', $branchId)
            ->orderBy('id')
            ->get()
            ->keyBy('teacher_id')
            ->all();
    }

    /**
     * The period a `{reportId}` addresses, fenced to the caller's branch. Not found and
     * not-yours answer the same 404 on purpose: a distinct 403 would confirm that another
     * branch's period exists.
     */
    private function periodAtBranch(int $branchId, int $reportId): PayrollPeriod
    {
        $period = PayrollPeriod::where('id', $reportId)->where('branch_id', $branchId)->first();

        if ($period === null) {
            throw (new ModelNotFoundException)->setModel(PayrollPeriod::class, [$reportId]);
        }

        return $period;
    }

    /** `users` has no `name` column; the three parts are joined by hand. */
    private function fullName(?User $user): ?string
    {
        if ($user === null) {
            return null;
        }

        return trim(implode(' ', array_filter([
            $user->first_name, $user->middle_name, $user->last_name,
        ]))) ?: null;
    }
}
