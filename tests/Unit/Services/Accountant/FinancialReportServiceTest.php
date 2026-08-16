<?php

namespace Tests\Unit\Services\Accountant;

use App\Decorators\Accountant\FinancialReportService\CachedFinancialReportService;
use App\Enums\TreasuryLogType;
use App\Interfaces\Accountant\FinancialReportServiceInterface;
use App\Models\Branch;
use App\Models\Course;
use App\Models\Employee;
use App\Models\MainTreasury;
use App\Models\MainTreasuryLog;
use App\Models\Student;
use App\Models\StudentCourse;
use App\Models\StudentFine;
use App\Models\TreasuryClosure;
use App\Services\Accountant\FinancialReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * Task 10: the reporting layer.
 *
 * Every fixture here is built by hand rather than seeded. EmployeeSeeder puts all 155
 * employees in ONE branch, so only one branch in the seeded institute has a treasury or
 * any money at all — a cross-branch test resting on it would report zeros for four
 * branches and look green while proving nothing.
 */
class FinancialReportServiceTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branchA;

    private Branch $branchB;

    private array $ids = [];

    private StudentCourse $enrolmentA;

    private StudentFine $fineA;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branchA = $this->branch('Damascus');
        $this->branchB = $this->branch('Aleppo');

        // ---- Branch A: 642,750,000 in, 51,000,000 out, inside the window ----
        $this->log($this->branchA, TreasuryLogType::INCOME, 642750000, '2026-08-10 09:00:00');
        $this->log($this->branchA, TreasuryLogType::EXPENSE, 51000000, '2026-08-15 09:00:00');
        // Outside it, and must stay outside it.
        $this->log($this->branchA, TreasuryLogType::INCOME, 500000, '2026-09-05 09:00:00');

        // ---- Branch B: its own money, which branch A's caller must still see ----
        $this->log($this->branchB, TreasuryLogType::INCOME, 120000000, '2026-08-11 09:00:00');
        $this->log($this->branchB, TreasuryLogType::EXPENSE, 20000000, '2026-08-12 09:00:00');

        // ---- Branch A receivables: 2,250,000 of fee + 375,000 of unsettled fine ----
        $this->enrolmentA = $this->enrolment($this->branchA, 6750000, 4500000);
        $this->fineA = $this->fine($this->branchA, $this->enrolmentA, 375000);
        // Withdrawn: not a receivable, so its 900,000 must not appear.
        $this->fine($this->branchA, $this->enrolmentA, 900000)->delete();

        // A second live enrolment, fully paid: it adds a student to the head count
        // without moving the money.
        $this->enrolment($this->branchA, 1000000, 1000000);
        // A withdrawn enrolment: neither an active student nor a receivable.
        $this->enrolment($this->branchA, 3000000, 0, withdrawn: true);

        // ---- Branch B receivables: 2,000,000 of fee + 150,000 of part-paid fine ----
        $enrolmentB = $this->enrolment($this->branchB, 3000000, 1000000);
        $this->fine($this->branchB, $enrolmentB, 250000, paid: 100000);

        // ---- Closures: one clean, one short, on the last day of the window ----
        $this->closure($this->branchA, '2026-08-20', 0);
        $this->closure($this->branchA, '2026-08-31', -5000);
    }

    private function service(): FinancialReportService
    {
        return new FinancialReportService;
    }

    private function branch(string $name): Branch
    {
        $branch = Branch::factory()->create(['name' => $name]);
        $employee = Employee::factory()->create(['branch_id' => $branch->id]);
        $treasury = MainTreasury::withoutGlobalScopes()->create([
            'branch_id' => $branch->id, 'employee_id' => $employee->id,
            'name' => "{$name} drawer", 'balance' => 0,
        ]);

        $this->ids[$branch->id] = ['employee' => $employee->id, 'treasury' => $treasury->id];

        return $branch;
    }

    private function log(Branch $branch, TreasuryLogType $type, float $amount, string $when): MainTreasuryLog
    {
        $log = MainTreasuryLog::withoutGlobalScopes()->create([
            'branch_id' => $branch->id,
            'treasury_id' => $this->ids[$branch->id]['treasury'],
            'employee_id' => $this->ids[$branch->id]['employee'],
            'transaction_type' => $type->value,
            'amount' => $amount,
            'description' => 'fixture',
        ]);

        // created_at is not fillable, and the window is the whole point of these tests.
        $log->forceFill(['created_at' => $when])->save();

        return $log;
    }

    private function enrolment(Branch $branch, float $price, float $paid, bool $withdrawn = false): StudentCourse
    {
        return StudentCourse::withoutGlobalScopes()->create([
            'student_id' => Student::factory()->create()->id,
            'course_id' => Course::factory()->create(['branch_id' => $branch->id])->id,
            'branch_id' => $branch->id,
            'start_date' => '2026-08-01',
            'total_price' => $price,
            'paid' => $paid,
            'withdrawn_at' => $withdrawn ? '2026-08-05 12:00:00' : null,
        ]);
    }

    private function fine(Branch $branch, StudentCourse $enrolment, float $amount, float $paid = 0): StudentFine
    {
        return StudentFine::withoutGlobalScopes()->create([
            'branch_id' => $branch->id,
            'student_course_id' => $enrolment->id,
            'amount' => $amount,
            'paid_amount' => $paid,
            'reason' => 'fixture',
            'issued_by' => $this->ids[$branch->id]['employee'],
        ]);
    }

    private function closure(Branch $branch, string $date, float $discrepancy): TreasuryClosure
    {
        return TreasuryClosure::withoutGlobalScopes()->create([
            'branch_id' => $branch->id,
            'treasury_id' => $this->ids[$branch->id]['treasury'],
            'employee_id' => $this->ids[$branch->id]['employee'],
            'closure_date' => $date,
            'expected_syp_new' => 100000,
            'actual_syp_new' => 100000 + $discrepancy,
            'discrepancy' => $discrepancy,
        ]);
    }

    private function summaryA(string $start = '2026-08-01', string $end = '2026-08-31'): array
    {
        return $this->service()->summary($this->branchA->id, $start, $end);
    }

    public function test_the_summary_nets_income_against_expenses_for_the_period(): void
    {
        $summary = $this->summaryA();

        $this->assertSame(642750000.0, $summary['total_revenue_syp_new']);
        $this->assertSame(51000000.0, $summary['total_expenses_syp_new']);
        $this->assertSame(591750000.0, $summary['net_profit_syp_new']);
        $this->assertSame(['start_date' => '2026-08-01', 'end_date' => '2026-08-31'], $summary['period']);
    }

    public function test_the_summary_excludes_logs_outside_the_window(): void
    {
        // The September log is the only one in that window, so it is exactly what comes back.
        $this->assertSame(500000.0, $this->summaryA('2026-09-01', '2026-09-30')['total_revenue_syp_new']);
        $this->assertSame(0.0, $this->summaryA('2026-07-01', '2026-07-31')['total_revenue_syp_new']);
    }

    /**
     * The half-open-window bug, pinned. whereBetween on a datetime column with a bare
     * date binds the end at 00:00:00 and throws away everything the branch took on its
     * closing day — the busiest day of a month-end report.
     */
    public function test_the_window_includes_the_whole_of_the_closing_day(): void
    {
        $this->log($this->branchA, TreasuryLogType::INCOME, 1000000, '2026-08-31 23:30:00');

        $this->assertSame(643750000.0, $this->summaryA()['total_revenue_syp_new']);
    }

    public function test_the_window_includes_the_first_instant_of_the_opening_day(): void
    {
        $this->log($this->branchA, TreasuryLogType::INCOME, 7000000, '2026-08-01 00:00:00');

        $this->assertSame(649750000.0, $this->summaryA()['total_revenue_syp_new']);
    }

    /**
     * Receivables are fee AND fines, the definition StudentFinanceService::REMAINING_SQL
     * enforces everywhere else. total_price alone would report 2,250,000 and quietly
     * write off every unpaid fine in the branch.
     */
    public function test_receivables_count_unsettled_fines_as_well_as_unpaid_fees(): void
    {
        $this->assertSame(2625000.0, $this->summaryA()['total_pending_receivables_syp_new']);
    }

    public function test_receivables_ignore_withdrawn_enrolments_and_deleted_fines(): void
    {
        // The withdrawn enrolment owes 3,000,000 and the deleted fine 900,000; neither
        // is in the 2,625,000 above. Settling the live fine drops it out too.
        $this->fineA->update(['paid_amount' => 375000]);

        $this->assertSame(2250000.0, $this->summaryA()['total_pending_receivables_syp_new']);
    }

    public function test_the_summary_reports_one_branch_and_not_the_institute(): void
    {
        // Branch B took 120,000,000 in the same window. If it leaks into branch A's
        // summary, this is the number that moves.
        $this->assertSame(642750000.0, $this->summaryA()['total_revenue_syp_new']);
        $this->assertSame(120000000.0,
            $this->service()->summary($this->branchB->id, '2026-08-01', '2026-08-31')['total_revenue_syp_new']);
    }

    public function test_branch_comparison_reports_every_branch_not_just_the_callers(): void
    {
        $rows = $this->service()->branchComparison('2026-08-01', '2026-08-31');

        $this->assertCount(2, $rows);
        $this->assertSame([$this->branchA->id, $this->branchB->id], array_column($rows, 'branch_id'));
    }

    /**
     * The trap this whole task warns about: a comparison that returns the right NUMBER
     * of rows while every foreign row reads zero is indistinguishable from a working one
     * unless the foreign figures are asserted.
     */
    public function test_branch_comparison_carries_each_branchs_real_figures(): void
    {
        $rows = collect($this->service()->branchComparison('2026-08-01', '2026-08-31'))
            ->keyBy('branch_id');

        $a = $rows[$this->branchA->id];
        $this->assertSame('Damascus', $a['branch_name']);
        $this->assertSame(642750000.0, $a['total_collected_syp_new']);
        $this->assertSame(2625000.0, $a['pending_receivables_syp_new']);
        $this->assertSame(2, $a['active_students_count']);
        $this->assertSame(1, $a['closure_discrepancy_count']);

        $b = $rows[$this->branchB->id];
        $this->assertSame('Aleppo', $b['branch_name']);
        $this->assertNotSame(0.0, $b['total_collected_syp_new']);
        $this->assertSame(120000000.0, $b['total_collected_syp_new']);
        $this->assertSame(2150000.0, $b['pending_receivables_syp_new']);
        $this->assertSame(1, $b['active_students_count']);
        $this->assertSame(0, $b['closure_discrepancy_count']);
    }

    public function test_branch_comparison_skips_inactive_and_deleted_branches(): void
    {
        $this->branch('Homs')->update(['is_active' => false]);
        $this->branch('Latakia')->delete();

        $this->assertCount(2, $this->service()->branchComparison('2026-08-01', '2026-08-31'));
    }

    /**
     * The branch belongs in the summary cache key. Left out, the first accountant to ask
     * fills one shared entry and every other branch reads their figures for an hour.
     */
    public function test_the_summary_cache_key_is_scoped_to_the_branch(): void
    {
        $calls = 0;
        $cached = new CachedFinancialReportService(
            new class($calls) implements FinancialReportServiceInterface
            {
                public function __construct(private int &$calls) {}

                public function summary(int $branchId, string $start, string $end): array
                {
                    $this->calls++;

                    return ['branch' => $branchId];
                }

                public function branchComparison(string $start, string $end): array
                {
                    return [];
                }

                // Present only because the interface declares them: an interface method
                // with no implementation here is a FATAL, not a failing test.
                public function revenueSources(int $branchId, string $start, string $end): array
                {
                    return [];
                }

                public function monthlyBreakdown(int $branchId, int $months): array
                {
                    return [];
                }

                public function export(array $data): array
                {
                    return [];
                }
            }
        );

        $this->assertSame(['branch' => 1], $cached->summary(1, '2026-08-01', '2026-08-31'));
        $this->assertSame(['branch' => 2], $cached->summary(2, '2026-08-01', '2026-08-31'));
        $this->assertSame(2, $calls);

        // And the second ask for branch 1 is served from cache, not recomputed.
        $this->assertSame(['branch' => 1], $cached->summary(1, '2026-08-01', '2026-08-31'));
        $this->assertSame(2, $calls);
        $this->assertTrue(Cache::has('financial_summary_1_2026-08-01_2026-08-31'));
    }

    public function test_export_names_a_file_for_the_requested_format(): void
    {
        $excel = $this->service()->export(['report_type' => 'treasury', 'file_format' => 'excel']);
        $pdf = $this->service()->export(['report_type' => 'summary', 'file_format' => 'pdf']);

        $this->assertStringEndsWith('.xlsx', $excel['file_name']);
        $this->assertStringStartsWith('treasury_', $excel['file_name']);
        $this->assertSame("/temp/downloads/{$excel['file_name']}", $excel['download_url']);
        $this->assertNotEmpty($excel['expires_at']);
        $this->assertStringEndsWith('.pdf', $pdf['file_name']);
    }
}
