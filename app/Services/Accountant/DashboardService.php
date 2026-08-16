<?php

namespace App\Services\Accountant;

use App\Enums\RegistrationReceiptStatus;
use App\Enums\TreasuryLogType;
use App\Exceptions\Accountant\AccountantApiException;
use App\Interfaces\Accountant\DashboardServiceInterface;
use App\Models\AuditLog;
use App\Models\DashboardActivityDismissal;
use App\Models\MainTreasury;
use App\Models\MainTreasuryLog;
use App\Models\RegistrationReceipt;
use App\Models\StaffNotification;
use App\Models\StudentCourse;
use App\Models\StudentFine;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Override;

/**
 * The accountant's landing page (spec §4, endpoints 25-27).
 *
 * Three rules govern this class.
 *
 * 1. **IT WRITES ONE TABLE, AND THAT TABLE IS `dashboard_activity_dismissals`.** Nothing
 *    here touches `audit_logs`, and nothing here may ever be given the ability to
 *    (spec §2.8). A dismissal is one employee saying "I have seen this"; the line stays
 *    where it is, visible in `GET /system/audit-logs` and on every other dashboard.
 *
 * 2. **THE SHAPES ARE INFERRED** (spec §2.9). The v4 mock's `stats` cards carry
 *    pre-formatted display strings, and those are reproduced verbatim in form because the
 *    Postman example is authoritative in this project — with the machine-readable value
 *    next to each one, so nobody has to parse `"$128,500"` back into a float.
 *
 * 3. **EVERY WINDOW COMPARES LIKE WITH LIKE.** `growth` is this period *so far* against
 *    the same elapsed slice of the previous period. Measuring three days of August
 *    against the whole of July would report a 90% collapse on the 3rd of every month,
 *    which is not a number anybody could act on.
 */
class DashboardService implements DashboardServiceInterface
{
    /**
     * The outstanding-debt sum, borrowed rather than re-derived.
     *
     * StudentFinanceService::REMAINING_SQL is THE definition of what a student owes for
     * this whole API — the dues list filters on it and FinancialReportService sums it.
     * A fourth definition here would let the dashboard's receivables headline disagree
     * with the list it sits above.
     */
    private const RECEIVABLES_SQL = 'COALESCE(SUM('.StudentFinanceService::REMAINING_SQL.'), 0) as due';

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function overview(int $branchId, string $timeframe = 'month'): array
    {
        [$timeframe, $start, $end, $previousStart, $previousEnd] = $this->window($timeframe);

        $current = $this->flows($branchId, $start, $end);
        $previous = $this->flows($branchId, $previousStart, $previousEnd);

        return [
            'timeframe' => $timeframe,
            'period' => [
                'start_date' => $start->toDateTimeString(),
                'end_date' => $end->toDateTimeString(),
            ],
            // The comparison window is reported, not just used. `growth` is otherwise a
            // number against an invisible baseline, and the first question anybody asks
            // about a percentage is "compared with what".
            'comparison_period' => [
                'start_date' => $previousStart->toDateTimeString(),
                'end_date' => $previousEnd->toDateTimeString(),
            ],
            // The mock's `stats` object, key for key. Every card carries the display
            // string the View reads AND the number behind it (spec §2.9).
            'stats' => [
                // Named `monthlyRevenue` in the mock even though the window is the
                // caller's `timeframe`. Kept verbatim: renaming a key the View already
                // reads would break the page this endpoint exists to fill.
                'monthlyRevenue' => $this->card($current['revenue'], $previous['revenue']),
                'totalExpenses' => $this->card($current['expenses'], $previous['expenses']),
                'netProfit' => $this->card(
                    $current['revenue'] - $current['expenses'],
                    $previous['revenue'] - $previous['expenses'],
                ),
            ],
            // Not windowed, and deliberately outside `stats`: receivables are a STOCK,
            // not a flow. The question is what is owed right now, not what fell due
            // inside the period, so there is no honest previous value to grow from and
            // no `growth` key is invented for one.
            'receivables' => [
                'outstanding_syp_new' => $this->receivables($branchId),
                'students_in_debt_count' => (int) $this->enrolments($branchId)
                    ->whereRaw(StudentFinanceService::REMAINING_SQL.' > 0')
                    ->distinct()
                    ->count('student_id'),
            ],
            // Also a stock. `main_treasuries.balance` is a SYP-new equivalent maintained
            // by TreasuryService::record(); summed rather than taken from one row,
            // because a branch may hold more than one drawer.
            'treasury' => [
                'balance_syp_new' => (float) MainTreasury::withoutGlobalScope('branch')
                    ->where('branch_id', $branchId)
                    ->where('is_active', true)
                    ->sum('balance'),
            ],
            // The work waiting at this counter. Counts, not money — the numbers a
            // landing page exists to put in front of somebody before they choose a page
            // to open.
            'pending' => [
                'unpaid_fines_count' => (int) StudentFine::withoutGlobalScope('branch')
                    ->where('branch_id', $branchId)
                    ->whereColumn('paid_amount', '<', 'amount')
                    ->count(),
                'uncollected_receipts_count' => (int) RegistrationReceipt::where('branch_id', $branchId)
                    ->where('status', RegistrationReceiptStatus::PENDING->value)
                    ->count(),
                'unread_notifications_count' => (int) StaffNotification::where('branch_id', $branchId)
                    ->whereNull('read_at')
                    ->count(),
            ],
        ];
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function activities(array $filters, int $branchId, int $employeeId, int $perPage = 15): LengthAwarePaginator
    {
        $query = AuditLog::query()
            // withTrashed on both, as SystemService does it: `users` and `branches`
            // soft-delete, and a line whose actor left last week would otherwise report a
            // null name on the dashboard.
            ->with([
                'user' => fn ($q) => $q->withTrashed(),
                'branch' => fn ($q) => $q->withTrashed(),
            ])
            // Grouped, not chained. An ungrouped orWhereNull would escape the dismissal
            // predicate below it and hand every branchless row back to the one person who
            // dismissed it.
            ->where(fn ($q) => $q->where('branch_id', $branchId)->orWhereNull('branch_id'))
            // THE dismissal filter. NOT EXISTS against a per-employee table rather than
            // anything on audit_logs itself: the line is untouched and this is the only
            // thing that hides it, from this employee alone.
            //
            // whereNotExists over whereDoesntHave: the relation would work, but this
            // subquery is one predicate on one indexed pair and compiles identically on
            // MySQL and SQLite.
            ->whereNotExists(fn ($q) => $q
                ->select(DB::raw(1))
                ->from('dashboard_activity_dismissals')
                ->whereColumn('dashboard_activity_dismissals.audit_log_id', 'audit_logs.id')
                ->where('dashboard_activity_dismissals.employee_id', $employeeId))
            // By id, not created_at, for the reason SystemService gives: the table is
            // append-only and the key is auto-incrementing, so id order IS insertion
            // order and is total — two lines written inside one money transaction cannot
            // swap places between page 1 and page 2.
            ->latest('id');

        // empty(), matching CachedDashboardService's key normalisation exactly: an absent
        // filter and one sent as `?action=` must ask the same question, or one answer is
        // cached twice under two keys.
        if (! empty($filters['action'])) {
            $query->where('action', $filters['action']);
        }

        return $query->paginate($perPage);
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function dismissActivity(int $auditLogId, int $employeeId, int $branchId): DashboardActivityDismissal
    {
        // 404 before 403, the ordering the whole Accountant API uses: the row must exist
        // before anybody is told whose it is.
        $log = AuditLog::findOrFail($auditLogId);

        // A line this employee's feed cannot show is a line they cannot hide. The feed
        // above serves their branch plus the branchless rows, so those are exactly the
        // two cases allowed here — without this guard a caller could paper over another
        // branch's activity by id, which would achieve nothing visible and still be a
        // row asserting something untrue.
        if ($log->branch_id !== null && (int) $log->branch_id !== $branchId) {
            throw AccountantApiException::forbidden(
                'Unauthorized. You may only dismiss activity from your own branch.'
            );
        }

        // firstOrCreate, so a double-click is the same assertion rather than a 500 off
        // the table's unique(employee_id, audit_log_id).
        //
        // The race it does not close is two requests arriving between the SELECT and the
        // INSERT; the unique index closes that one, and the catch below turns the
        // collision back into the row that won. Both paths answer with the same
        // dismissal, which is what idempotent means.
        try {
            return DashboardActivityDismissal::firstOrCreate([
                'employee_id' => $employeeId,
                'audit_log_id' => $log->id,
            ]);
        } catch (QueryException $e) {
            $existing = DashboardActivityDismissal::where('employee_id', $employeeId)
                ->where('audit_log_id', $log->id)
                ->first();

            // Only a lost race is swallowed. Anything else — a missing table, a dead
            // connection — is still a 500, because it is one.
            if (! $existing) {
                throw $e;
            }

            return $existing;
        }

        // NOTHING ELSE HAPPENS HERE. No delete, no update, no soft-delete on audit_logs
        // (spec §2.8), and no audit line of its own: AuditAction declares nine new cases
        // for this phase and dismissal is not among them, so emitting one would fail
        // AuditActionCoverageTest. The dismissal row carries its own who-and-when.
    }

    // ---- internals ---------------------------------------------------------------------

    /**
     * The window, its comparison window, and the timeframe actually used.
     *
     * The current period runs from its start to NOW. The previous one starts a whole
     * period earlier and runs for the SAME NUMBER OF SECONDS, so a month that is three
     * days old is measured against the first three days of last month. Anything else
     * makes `growth` a function of the calendar rather than of the business.
     *
     * @return array{0: string, 1: Carbon, 2: Carbon, 3: Carbon, 4: Carbon}
     */
    private function window(string $timeframe): array
    {
        $now = now();

        // Normalised here rather than trusted: the value reaches a cache key, and the
        // FormRequest bounds it for HTTP callers but this service is also called
        // directly. An unknown timeframe is a month, which is what the mock's
        // `monthlyRevenue` card is named for.
        $timeframe = in_array($timeframe, ['week', 'month', 'quarter', 'year'], true) ? $timeframe : 'month';

        $start = match ($timeframe) {
            'week' => $now->copy()->startOfWeek(),
            'quarter' => $now->copy()->startOfQuarter(),
            'year' => $now->copy()->startOfYear(),
            default => $now->copy()->startOfMonth(),
        };

        $previousStart = match ($timeframe) {
            'week' => $start->copy()->subWeek(),
            'quarter' => $start->copy()->subQuarter(),
            'year' => $start->copy()->subYear(),
            default => $start->copy()->subMonthNoOverflow(),
        };

        // The elapsed slice, in seconds, applied to the earlier start. Never
        // `$previousStart->copy()->addMonth()`, which would be the whole previous period.
        $elapsed = (int) $start->diffInSeconds($now);

        return [
            $timeframe,
            $start,
            $now->copy(),
            $previousStart,
            $previousStart->copy()->addSeconds($elapsed),
        ];
    }

    /**
     * Income and expense for one branch inside one window, in a single pass.
     *
     * `>=` / `<=` on a datetime column, never `whereBetween` against date strings — the
     * end would bind at midnight and drop the closing day's takings, which is the bug
     * ground rule 7 exists for. CASE WHEN is standard SQL and compiles on MySQL and
     * SQLite alike.
     *
     * @return array{revenue: float, expenses: float}
     */
    private function flows(int $branchId, Carbon $start, Carbon $end): array
    {
        // withoutGlobalScope('branch'), then the branch by hand: the scope only exists
        // when somebody is authenticated, so a console caller would otherwise sum the
        // whole institute into one branch's dashboard.
        $row = MainTreasuryLog::withoutGlobalScope('branch')
            ->where('branch_id', $branchId)
            ->where('created_at', '>=', $start)
            ->where('created_at', '<=', $end)
            ->selectRaw('COALESCE(SUM(CASE WHEN transaction_type = ? THEN amount ELSE 0 END), 0) as revenue',
                [TreasuryLogType::INCOME->value])
            ->selectRaw('COALESCE(SUM(CASE WHEN transaction_type = ? THEN amount ELSE 0 END), 0) as expenses',
                [TreasuryLogType::EXPENSE->value])
            ->first();

        return [
            'revenue' => (float) ($row->revenue ?? 0),
            'expenses' => (float) ($row->expenses ?? 0),
        ];
    }

    /**
     * One `stats` card: the mock's two display strings, plus the two numbers behind them.
     *
     * `"$128,500"` and `"+12.4%"` are strings in the mock, so they are strings here
     * (spec §2.9). The dollar sign is the mock's, not a currency claim — these figures
     * are SYP-new, which is what `main_treasury_logs.amount` holds; the `_syp_new` key
     * next to it says so unambiguously, and the mismatch is recorded as an open item
     * rather than silently corrected, because the View is already reading that string.
     *
     * @return array{total: string, growth: string, total_syp_new: float, growth_percentage: float}
     */
    private function card(float $current, float $previous): array
    {
        return [
            'total' => '$'.number_format($current),
            'growth' => sprintf('%+.1f%%', $this->growth($current, $previous)),
            'total_syp_new' => round($current, 2),
            'growth_percentage' => $this->growth($current, $previous),
        ];
    }

    /**
     * Percentage change, guarded at both ends.
     *
     * A previous period of zero has no percentage — the change from nothing is not 100%
     * of anything — but the card must carry a number, so a rise from zero is reported as
     * +100.0 and two zeroes as 0.0. Both are conventions, not measurements; the
     * `comparison_period` in the payload is what lets a reader see which case they are
     * looking at.
     */
    private function growth(float $current, float $previous): float
    {
        if (abs($previous) < 0.005) {
            return abs($current) < 0.005 ? 0.0 : 100.0;
        }

        return round((($current - $previous) / abs($previous)) * 100, 1);
    }

    /** Live enrolments for one branch, with the branch scope taken off and reapplied by hand. */
    private function enrolments(int $branchId): Builder
    {
        return StudentCourse::withoutGlobalScope('branch')
            ->where('student_course.branch_id', $branchId)
            ->whereNull('withdrawn_at');
    }

    /** Course fee plus unsettled fines, still owed, for one branch. */
    private function receivables(int $branchId): float
    {
        return (float) $this->enrolments($branchId)
            ->selectRaw(self::RECEIVABLES_SQL)
            ->value('due');
    }
}
