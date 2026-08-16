<?php

namespace App\Services\Accountant;

use App\Enums\TreasuryLogType;
use App\Interfaces\Accountant\FinancialReportServiceInterface;
use App\Models\Branch;
use App\Models\MainTreasuryLog;
use App\Models\StudentCourse;
use App\Models\TreasuryClosure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Override;

/**
 * Management reporting: one branch's numbers, and every branch's numbers.
 *
 * Two rules govern this whole class.
 *
 * 1. RECEIVABLES ARE NOT `total_price - paid`. Since fines became first-class,
 *    student_course.total_price is the COURSE FEE ALONE and unsettled fines live in
 *    student_fines. StudentFinanceService::REMAINING_SQL is the single definition of
 *    what a student owes — dues() filters on it and the statement header reports it —
 *    so this class SUMs that same expression rather than writing a fourth one. If it
 *    wrote its own, the summary would disagree with the dues list it totals.
 *
 * 2. EVERY WINDOW IS INCLUSIVE OF BOTH ENDPOINTS. `whereBetween('created_at', [$start,
 *    $end])` on a datetime column binds the end at midnight and silently drops the
 *    closing day's takings, so the end is pushed to endOfDay(). The columns are
 *    datetime(0), and Laravel binds a Carbon as 'Y-m-d H:i:s', so the bound value is
 *    exactly `$end 23:59:59` — the last instant the column can hold.
 *
 * 3. DATE-CAST COLUMNS ARE COMPARED BY DAY, NOT BY STRING. endOfDay only rescues a
 *    datetime column. A `date`-cast attribute is written back as 'Y-m-d H:i:s', which
 *    MySQL truncates in its DATE column and SQLite stores whole, so a string BETWEEN
 *    agrees on one driver and drops the closing day on the other. Those predicates use
 *    whereDate >= / <=, which both drivers compile to a day-granular comparison.
 */
class FinancialReportService implements FinancialReportServiceInterface
{
    /**
     * The outstanding-debt sum, expressed once.
     *
     * COALESCE(SUM(...)) is standard SQL and runs on MySQL and SQLite alike; the
     * correlated sub-select inside REMAINING_SQL already excludes soft-deleted fines,
     * and needs no branch predicate of its own because a fine is always written with
     * its enrolment's branch_id and the outer query is confined to one branch.
     */
    private const RECEIVABLES_SQL = 'COALESCE(SUM('.StudentFinanceService::REMAINING_SQL.'), 0) as due';

    #[Override]
    public function summary(int $branchId, string $start, string $end): array
    {
        // Explicitly branch-filtered rather than leaning on BelongsToBranch. The scope
        // only exists when a user is authenticated, so a caller that resolves this
        // service outside a request — a console command, a unit test — would otherwise
        // sum every branch in the institute into one branch's report.
        $logs = MainTreasuryLog::withoutGlobalScope('branch')
            ->where('branch_id', $branchId)
            ->whereBetween('created_at', $this->window($start, $end));

        $revenue = (float) (clone $logs)->where('transaction_type', TreasuryLogType::INCOME->value)->sum('amount');
        $expenses = (float) (clone $logs)->where('transaction_type', TreasuryLogType::EXPENSE->value)->sum('amount');

        return [
            'period' => ['start_date' => $start, 'end_date' => $end],
            'total_revenue_syp_new' => $revenue,
            'total_expenses_syp_new' => $expenses,
            'net_profit_syp_new' => $revenue - $expenses,
            // Deliberately NOT windowed. Receivables are a stock, not a flow: the
            // question is what is owed right now, not what fell due inside the period.
            'total_pending_receivables_syp_new' => $this->receivables($branchId),
        ];
    }

    #[Override]
    public function branchComparison(string $start, string $end): array
    {
        $window = $this->window($start, $end);

        // Branch carries no branch_id and no BelongsToBranch — its rows ARE the branches
        // — so there is no 'branch' scope here to drop. SoftDeletes is left on, on
        // purpose: a closed branch must not reappear in a management report.
        return Branch::where('is_active', true)
            ->orderBy('id')
            ->get()
            ->map(function (Branch $branch) use ($window, $start, $end) {
                $branchId = (int) $branch->id;

                // withoutGlobalScope('branch'), never withoutGlobalScopes(): the latter
                // also strips SoftDeletes, which would drag deleted fines back into the
                // receivables figure. Each model then re-filters on the branch being
                // reported on — the one place in this API where an explicit
                // where('branch_id', ...) is the correct thing to write.
                $logs = MainTreasuryLog::withoutGlobalScope('branch')
                    ->where('branch_id', $branchId)
                    ->whereBetween('created_at', $window);

                return [
                    'branch_id' => $branchId,
                    'branch_name' => $branch->name,
                    'active_students_count' => $this->enrolments($branchId)
                        ->distinct()->count('student_id'),
                    'total_collected_syp_new' => (float) $logs
                        ->where('transaction_type', TreasuryLogType::INCOME->value)->sum('amount'),
                    'pending_receivables_syp_new' => $this->receivables($branchId),
                    // whereDate, not whereBetween on the raw strings. closure_date is a
                    // DATE column but the model casts it to `date`, and Laravel writes a
                    // Carbon back with the model's 'Y-m-d H:i:s' format: MySQL's DATE
                    // type truncates that to '2026-08-31', SQLite's dynamic typing keeps
                    // '2026-08-31 00:00:00' verbatim. A string BETWEEN then sorts the
                    // stored value AFTER the '2026-08-31' bound and drops the closing
                    // day's closure on SQLite only. whereDate compiles to date(...) on
                    // MySQL and strftime('%Y-%m-%d', ...) on SQLite, so both drivers
                    // compare day to day and agree.
                    'closure_discrepancy_count' => TreasuryClosure::withoutGlobalScope('branch')
                        ->where('branch_id', $branchId)
                        ->whereDate('closure_date', '>=', $start)
                        ->whereDate('closure_date', '<=', $end)
                        ->where('discrepancy', '!=', 0)
                        ->count(),
                ];
            })->all();
    }

    #[Override]
    public function revenueSources(int $branchId, string $start, string $end): array
    {
        $rows = MainTreasuryLog::withoutGlobalScope('branch')
            ->where('branch_id', $branchId)
            ->where('transaction_type', TreasuryLogType::INCOME->value)
            // window() returns Carbons, start-of-day to END-of-day, so the closing day is
            // in the window. Never plain date strings — rule 2 in this file's header.
            ->whereBetween('created_at', $this->window($start, $end))
            // COALESCE, not SUM alone: a category with rows summing to NULL cannot happen
            // today, but the cast below would turn one into 0.0 silently either way, and
            // the percentage divides by this.
            ->selectRaw('category, COALESCE(SUM(amount), 0) as total')
            ->groupBy('category')
            ->get();

        $total = (float) $rows->sum(fn ($row) => (float) $row->total);

        $sources = $rows
            ->map(fn ($row) => [
                // Manual vouchers carry free text the accountant typed and may carry
                // nothing at all; the column is nullable. Reported under one visible
                // bucket rather than as a null key nothing on the client can render.
                'category' => $row->category ?? 'uncategorised',
                'total_syp_new' => (float) $row->total,
                // Two decimals because this is a display figure; the amounts above are
                // the authority. Guarded against a window with no income at all — a
                // branch that took nothing must report zeroes, not a division by zero.
                'percentage' => $total > 0 ? round(((float) $row->total / $total) * 100, 2) : 0.0,
            ])
            // Ordered in PHP rather than by the driver: `total` is an aggregate alias and
            // ordering by it is portable, but ties would then fall in whatever order the
            // engine chose, differing between MySQL and SQLite. Sorted by amount and then
            // by name, the answer is the same on both.
            ->sortBy([['total_syp_new', 'desc'], ['category', 'asc']])
            ->values()
            ->all();

        return [
            'period' => ['start_date' => $start, 'end_date' => $end],
            'total_revenue_syp_new' => $total,
            'sources' => $sources,
        ];
    }

    #[Override]
    public function monthlyBreakdown(int $branchId, int $months): array
    {
        // At least one month, and capped: the value reaches a cache key and every extra
        // month is another pair of aggregates.
        $months = max(1, min($months, 24));

        $breakdown = [];

        // The current month is the LAST entry and is deliberately partial — the chart
        // this feeds shows the month in progress next to the ones that closed.
        $cursor = now()->startOfMonth()->subMonths($months - 1);

        for ($i = 0; $i < $months; $i++) {
            $start = $cursor->copy()->startOfMonth();
            $end = $cursor->copy()->endOfMonth();

            $row = MainTreasuryLog::withoutGlobalScope('branch')
                ->where('branch_id', $branchId)
                // >= start, <= end on a datetime column, never whereBetween against the
                // month's date strings: the end would bind at midnight and the closing
                // day's takings would fall out of the month entirely. endOfMonth() is
                // 23:59:59 on the last day, which is the last instant the column holds.
                ->where('created_at', '>=', $start)
                ->where('created_at', '<=', $end)
                // One pass per month rather than two: CASE WHEN is standard SQL and
                // compiles on MySQL and SQLite alike.
                ->selectRaw('COALESCE(SUM(CASE WHEN transaction_type = ? THEN amount ELSE 0 END), 0) as revenue',
                    [TreasuryLogType::INCOME->value])
                ->selectRaw('COALESCE(SUM(CASE WHEN transaction_type = ? THEN amount ELSE 0 END), 0) as expenses',
                    [TreasuryLogType::EXPENSE->value])
                ->first();

            $revenue = (float) ($row->revenue ?? 0);
            $expenses = (float) ($row->expenses ?? 0);

            $breakdown[] = [
                // 'Aug-2026', the project's M-Y form — the same string the payroll routes
                // take, so a client can hand one straight back.
                'month' => $start->format('M-Y'),
                'year' => (int) $start->year,
                'month_number' => (int) $start->month,
                'total_revenue_syp_new' => $revenue,
                'total_expenses_syp_new' => $expenses,
                'net_profit_syp_new' => $revenue - $expenses,
            ];

            $cursor->addMonth();
        }

        return $breakdown;
    }

    #[Override]
    public function export(array $data): array
    {
        // ===================================================================
        // STUBBED: no table backs this yet.
        // TO-DO: rewire once barryvdh/laravel-dompdf (PDF) and a spreadsheet writer
        // are in composer.json. Nothing renders a file today, so the URL points at a
        // path that will exist once generation is implemented.
        // ===================================================================
        $name = $data['report_type'].'_'.now()->format('Ymd').'.'
            .($data['file_format'] === 'excel' ? 'xlsx' : 'pdf');

        return [
            'download_url' => "/temp/downloads/{$name}",
            'file_name' => $name,
            'expires_at' => now()->addHours(3)->toIso8601String(),
        ];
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

    /**
     * The half-open trap, closed: the end of the window is the last instant of $end,
     * not its midnight. A test pins this, because the same bug has been written twice.
     */
    private function window(string $start, string $end): array
    {
        return [
            Carbon::parse($start)->startOfDay(),
            Carbon::parse($end)->endOfDay(),
        ];
    }
}
