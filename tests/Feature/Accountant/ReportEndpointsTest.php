<?php

namespace Tests\Feature\Accountant;

use App\Enums\TreasuryLogType;
use App\Models\Branch;
use App\Models\Course;
use App\Models\Employee;
use App\Models\MainTreasury;
use App\Models\MainTreasuryLog;
use App\Models\Student;
use App\Models\StudentCourse;
use App\Models\StudentFine;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ReportEndpointsTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branchA;

    private Branch $branchB;

    private array $ids = [];

    protected function setUp(): void
    {
        parent::setUp();

        // The month the default window will land on, so "no dates given" is testable.
        Carbon::setTestNow('2026-08-15 12:00:00');

        $this->branchA = $this->branch('Damascus');
        $this->branchB = $this->branch('Aleppo');

        $this->log($this->branchA, TreasuryLogType::INCOME, 642750000, '2026-08-10 09:00:00');
        $this->log($this->branchA, TreasuryLogType::EXPENSE, 51000000, '2026-08-15 09:00:00');
        $this->log($this->branchB, TreasuryLogType::INCOME, 120000000, '2026-08-11 09:00:00');

        $enrolment = $this->enrolment($this->branchA, 6750000, 4500000);
        StudentFine::withoutGlobalScopes()->create([
            'branch_id' => $this->branchA->id, 'student_course_id' => $enrolment->id,
            'amount' => 375000, 'paid_amount' => 0, 'reason' => 'fixture',
            'issued_by' => $this->ids[$this->branchA->id]['employee'],
        ]);

        // The caller sits in branch A throughout.
        $user = User::factory()->create();
        Employee::factory()->create(['user_id' => $user->id, 'branch_id' => $this->branchA->id]);
        Sanctum::actingAs($user);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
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

    private function log(Branch $branch, TreasuryLogType $type, float $amount, string $when): void
    {
        MainTreasuryLog::withoutGlobalScopes()->create([
            'branch_id' => $branch->id,
            'treasury_id' => $this->ids[$branch->id]['treasury'],
            'employee_id' => $this->ids[$branch->id]['employee'],
            'transaction_type' => $type->value, 'amount' => $amount, 'description' => 'fixture',
        ])->forceFill(['created_at' => $when])->save();
    }

    private function enrolment(Branch $branch, float $price, float $paid): StudentCourse
    {
        return StudentCourse::withoutGlobalScopes()->create([
            'student_id' => Student::factory()->create()->id,
            'course_id' => Course::factory()->create(['branch_id' => $branch->id])->id,
            'branch_id' => $branch->id, 'start_date' => '2026-08-01',
            'total_price' => $price, 'paid' => $paid,
        ]);
    }

    public function test_the_summary_comes_back_in_the_standard_envelope(): void
    {
        $this->getJson('/api/accountant/reports/financial/summary?start_date=2026-08-01&end_date=2026-08-31')
            ->assertOk()
            ->assertJsonPath('status', true)
            ->assertJsonPath('data.period.start_date', '2026-08-01')
            ->assertJsonPath('data.period.end_date', '2026-08-31')
            ->assertJsonPath('data.total_revenue_syp_new', 642750000)
            ->assertJsonPath('data.total_expenses_syp_new', 51000000)
            ->assertJsonPath('data.net_profit_syp_new', 591750000)
            // Fee 2,250,000 plus a 375,000 fine nobody has paid.
            ->assertJsonPath('data.total_pending_receivables_syp_new', 2625000)
            ->assertJsonMissingPath('data.total_revenue_syp_old');
    }

    public function test_the_summary_defaults_its_window_to_the_current_month(): void
    {
        $this->getJson('/api/accountant/reports/financial/summary')
            ->assertOk()
            ->assertJsonPath('data.period.start_date', '2026-08-01')
            ->assertJsonPath('data.period.end_date', '2026-08-31')
            ->assertJsonPath('data.total_revenue_syp_new', 642750000);
    }

    public function test_the_summary_refuses_a_nonsense_window(): void
    {
        $this->getJson('/api/accountant/reports/financial/summary?start_date=2026-08-31&end_date=2026-08-01')
            ->assertStatus(422)
            ->assertJsonValidationErrors('end_date');
    }

    public function test_the_comparison_returns_every_active_branch_with_its_own_money(): void
    {
        $response = $this->getJson('/api/accountant/reports/branches/comparison?start_date=2026-08-01&end_date=2026-08-31')
            ->assertOk()
            ->assertJsonPath('status', true)
            ->assertJsonCount(2, 'data');

        $rows = collect($response->json('data'))->keyBy('branch_id');

        // The caller is in branch A. Branch B's real figure must still come back — a
        // zero here would mean the branch scope had leaked into the cross-branch report.
        $this->assertSame(642750000, $rows[$this->branchA->id]['total_collected_syp_new']);
        $this->assertSame(120000000, $rows[$this->branchB->id]['total_collected_syp_new']);
        $this->assertSame(2625000, $rows[$this->branchA->id]['pending_receivables_syp_new']);
    }

    public function test_the_comparison_defaults_its_window_to_the_current_month(): void
    {
        $this->getJson('/api/accountant/reports/branches/comparison')
            ->assertOk()
            ->assertJsonCount(2, 'data');
    }

    public function test_export_hands_back_a_download_url(): void
    {
        $this->postJson('/api/accountant/reports/export', [
            'report_type' => 'treasury', 'file_format' => 'excel',
            'start_date' => '2026-08-01', 'end_date' => '2026-08-31',
        ])
            ->assertOk()
            ->assertJsonPath('status', true)
            ->assertJsonStructure(['data' => ['download_url', 'file_name', 'expires_at']])
            ->assertJsonPath('data.file_name', 'treasury_20260815.xlsx')
            ->assertJsonPath('data.download_url', '/temp/downloads/treasury_20260815.xlsx');
    }

    public function test_export_rejects_an_unknown_report_type(): void
    {
        $this->postJson('/api/accountant/reports/export', [
            'report_type' => 'everything', 'file_format' => 'excel',
            'start_date' => '2026-08-01', 'end_date' => '2026-08-31',
        ])->assertStatus(422)->assertJsonValidationErrors('report_type');
    }

    public function test_the_reports_are_closed_to_guests(): void
    {
        app('auth')->forgetGuards();
        $this->app['auth']->shouldUse('sanctum');

        $this->getJson('/api/accountant/reports/financial/summary')->assertStatus(401);
        $this->getJson('/api/accountant/reports/branches/comparison')->assertStatus(401);
    }
}
