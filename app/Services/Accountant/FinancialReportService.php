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
