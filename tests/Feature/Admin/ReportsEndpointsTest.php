<?php

namespace Tests\Feature\Admin;

use App\Enums\BatchStatus;
use App\Enums\InventoryTxType;
use App\Enums\RecipientCategory;
use App\Enums\TreasuryLogType;
use App\Models\Branch;
use App\Models\Course;
use App\Models\CourseBatch;
use App\Models\Employee;
use App\Models\InventoryItem;
use App\Models\InventoryOperation;
use App\Models\InventoryStock;
use App\Models\MainTreasury;
use App\Models\MainTreasuryLog;
use App\Models\Student;
use App\Models\StudentCourse;
use App\Models\Teacher;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The three computed reads of spec §5.3.
 *
 * Treasury logs are created per-test rather than in setUp: `main_treasury_logs` carries a
 * MySQL trigger that refuses DELETE, so a test proving the zero-prior-month guard cannot
 * clear them — it has to start without them.
 */
class ReportsEndpointsTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private Branch $otherBranch;

    private User $user;

    private User $otherUser;

    private Employee $employee;

    private MainTreasury $treasury;

    private InventoryItem $available;

    private InventoryItem $low;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branch = Branch::factory()->create(['name' => 'Damascus']);
        $this->otherBranch = Branch::factory()->create(['name' => 'Homs']);

        $this->user = User::factory()->create();
        $this->employee = Employee::factory()->create([
            'user_id' => $this->user->id, 'branch_id' => $this->branch->id,
        ]);

        $this->otherUser = User::factory()->create();
        Employee::factory()->create([
            'user_id' => $this->otherUser->id, 'branch_id' => $this->otherBranch->id,
        ]);

        $this->treasury = MainTreasury::create([
            'branch_id' => $this->branch->id, 'employee_id' => $this->employee->id,
            'name' => 'Damascus main', 'balance' => 0,
        ]);

        $this->seedAcademics();
        $this->seedInventory();
    }

    public function test_overview_returns_four_cards_and_two_twelve_month_charts(): void
    {
        $this->seedTreasury();

        Sanctum::actingAs($this->user);

        $response = $this->getJson('/api/getReportsOverview');

        $response->assertOk()
            ->assertJsonPath('message', 'Reports overview retrieved successfully.')
            ->assertJsonPath('data.cards.totalStudents.value', 3)
            ->assertJsonPath('data.cards.totalTeachers.value', 2)
            ->assertJsonPath('data.cards.activeCourses.value', 1)
            ->assertJsonPath('data.cards.totalRevenue.currency', 'SYP')
            ->assertJsonCount(12, 'data.charts.studentGrowth')
            ->assertJsonCount(12, 'data.charts.revenue');

        // Money is compared with a delta, never with assertJsonPath: json_encode(900000.0)
        // emits `900000`, which decodes as an int, and assertJsonPath compares strictly.
        $this->assertEqualsWithDelta(900000, $response->json('data.cards.totalRevenue.value'), 0.01);
    }

    /** Eleven of the twelve months are empty here, and all twelve must still be present. */
    public function test_the_charts_carry_an_entry_for_a_month_with_no_data(): void
    {
        $this->seedTreasury();

        Sanctum::actingAs($this->user);

        $revenue = $this->getJson('/api/getReportsOverview')->json('data.charts.revenue');

        $this->assertCount(12, $revenue);
        $this->assertSame(Carbon::now()->subMonths(11)->format('M Y'), $revenue[0]['month']);
        $this->assertEqualsWithDelta(0, $revenue[0]['revenue'], 0.01);
        $this->assertEqualsWithDelta(900000, $revenue[11]['revenue'], 0.01);
    }

    /** A prior month of zero must not produce infinity or a division error. */
    public function test_percentage_change_is_zero_when_the_prior_month_was_zero(): void
    {
        Sanctum::actingAs($this->user);

        $cards = $this->getJson('/api/getReportsOverview')
            ->assertOk()
            // The guard this test exists for: no division, no INF, no NAN.
            ->assertJsonPath('data.cards.totalRevenue.percentageChange', 0)
            ->json('data.cards');

        $this->assertEqualsWithDelta(0, $cards['totalRevenue']['value'], 0.01);
    }

    public function test_percentage_change_compares_against_the_prior_month(): void
    {
        $this->seedTreasury();
        // 300,000 last month against 900,000 this month: +200%.
        $this->log(TreasuryLogType::INCOME, 300000, Carbon::now()->subMonthNoOverflow()->startOfMonth()->addDay());

        Sanctum::actingAs($this->user);

        $this->getJson('/api/getReportsOverview')
            ->assertJsonPath('data.cards.totalRevenue.percentageChange', 200);
    }

    public function test_financial_reports_compute_profit_as_revenue_minus_expenses(): void
    {
        $this->seedTreasury();

        Sanctum::actingAs($this->user);

        $item = $this->getJson('/api/getFinancialReports')
            ->assertOk()
            ->assertJsonPath('message', 'Financial reports retrieved successfully.')
            ->json('data.items.0');

        $this->assertEqualsWithDelta($item['revenue'] - $item['expenses'], $item['profit'], 0.01);
        $this->assertEqualsWithDelta(900000, $item['revenue'], 0.01);
        $this->assertEqualsWithDelta(250000, $item['expenses'], 0.01);
        $this->assertSame('SYP', $item['currency']);
        $this->assertMatchesRegularExpression('/^fin-\d{6}$/', $item['reportId']);
    }

    public function test_financial_reports_cover_twelve_months_newest_first(): void
    {
        Sanctum::actingAs($this->user);

        $data = $this->getJson('/api/getFinancialReports?limit=12')->json('data');

        $this->assertCount(12, $data['items']);
        $this->assertSame(12, $data['pagination']['totalItems']);
        $this->assertSame('fin-'.Carbon::now()->format('Ym'), $data['items'][0]['reportId']);
        $this->assertSame('fin-'.Carbon::now()->subMonths(11)->format('Ym'), $data['items'][11]['reportId']);
    }

    public function test_inventory_report_renders_the_change_with_an_explicit_sign(): void
    {
        Sanctum::actingAs($this->user);

        $items = $this->getJson('/api/getInventoryReports?filter=Monthly')
            ->assertOk()
            ->assertJsonPath('message', 'Inventory reports retrieved successfully.')
            ->assertJsonPath('data.filter', 'Monthly')
            ->json('data.items');

        $this->assertSame('+20', $items[0]['change']);
        $this->assertSame('-5', $items[1]['change']);
        // Nothing moved for the third item, and a still row still carries a sign.
        $this->assertSame('+0', $items[2]['change']);
    }

    public function test_inventory_status_reflects_the_stock_level(): void
    {
        Sanctum::actingAs($this->user);

        $items = $this->getJson('/api/getInventoryReports?filter=Monthly')->json('data.items');

        $this->assertSame('Available', $items[0]['status']);    // qty 50
        $this->assertSame('Low Stock', $items[1]['status']);    // qty 10
        $this->assertSame('Out of Stock', $items[2]['status']); // qty 0
        $this->assertSame($this->available->code, $items[0]['itemCode']);
    }

    /** A Daily window excludes a movement recorded last week; the quantity is unchanged. */
    public function test_the_filter_narrows_the_movement_window(): void
    {
        Sanctum::actingAs($this->user);

        $items = $this->getJson('/api/getInventoryReports?filter=Daily')->json('data.items');

        $this->assertSame('+0', $items[0]['change']);
        $this->assertSame(50, $items[0]['quantity']);
    }

    public function test_an_unknown_filter_is_refused(): void
    {
        Sanctum::actingAs($this->user);

        $this->getJson('/api/getInventoryReports?filter=Hourly')->assertStatus(422);
    }

    public function test_the_filter_defaults_to_monthly(): void
    {
        Sanctum::actingAs($this->user);

        $this->getJson('/api/getInventoryReports')->assertJsonPath('data.filter', 'Monthly');
    }

    public function test_reports_are_scoped_to_the_callers_branch(): void
    {
        $this->seedTreasury();

        Sanctum::actingAs($this->otherUser);

        $overview = $this->getJson('/api/getReportsOverview')
            ->assertJsonPath('data.cards.totalStudents.value', 0)
            ->assertJsonPath('data.cards.activeCourses.value', 0)
            // One teacher sits at this branch and two at the caller's; the count is the
            // branch's, not the institute's.
            ->assertJsonPath('data.cards.totalTeachers.value', 1);

        // Its own 5,000,000, and none of the caller's 900,000.
        $this->assertEqualsWithDelta(5000000, $overview->json('data.cards.totalRevenue.value'), 0.01);

        $this->getJson('/api/getInventoryReports')
            ->assertOk()
            ->assertJsonCount(0, 'data.items');
    }

    public function test_the_reads_require_authentication(): void
    {
        $this->getJson('/api/getReportsOverview')->assertStatus(401);
        $this->getJson('/api/getFinancialReports')->assertStatus(401);
        $this->getJson('/api/getInventoryReports')->assertStatus(401);
    }

    /** Three students, two teachers and one live batch — all in the caller's branch. */
    private function seedAcademics(): void
    {
        $course = Course::factory()->create(['branch_id' => $this->branch->id]);

        foreach (range(1, 3) as $i) {
            $student = Student::factory()->create();
            StudentCourse::create([
                'student_id' => $student->id, 'course_id' => $course->id,
                'branch_id' => $this->branch->id, 'start_date' => Carbon::now()->toDateString(),
                'paid' => 0, 'total_price' => 100000,
            ]);
        }

        $teacherIds = [];
        foreach (range(1, 2) as $i) {
            // teachers has no branch_id — the branch is the employee profile's.
            $employee = Employee::factory()->create([
                'user_id' => User::factory()->create()->id,
                'branch_id' => $this->branch->id,
            ]);
            $teacherIds[] = Teacher::create(['employee_id' => $employee->id])->id;
        }

        // A teacher at the other branch, to prove the count is not institute-wide.
        $foreignEmployee = Employee::factory()->create([
            'user_id' => User::factory()->create()->id,
            'branch_id' => $this->otherBranch->id,
        ]);
        Teacher::create(['employee_id' => $foreignEmployee->id]);

        CourseBatch::create([
            'code' => 'BATCH-1', 'course_id' => $course->id, 'branch_id' => $this->branch->id,
            'teacher_id' => $teacherIds[0], 'instructor_name' => 'Rana Haddad',
            'start_date' => Carbon::now()->toDateString(), 'schedule_days' => ['SUN', 'TUE'],
            'total_sessions' => 24, 'max_capacity' => 20,
            'status' => BatchStatus::ACTIVE->value, 'created_by' => $this->employee->id,
        ]);
    }

    /**
     * 50 units with a +20 return, 10 units with a -5 sale, and 0 units that never moved.
     * The movements are dated a week back so the Daily filter can exclude them.
     */
    private function seedInventory(): void
    {
        $this->available = InventoryItem::create([
            'code' => 'MN-BK-101', 'title' => 'Main Course Book', 'category' => 'Books',
            'unit_cost_usd' => 5, 'unit_price_usd' => 8,
        ]);
        $this->low = InventoryItem::create([
            'code' => 'MN-BK-102', 'title' => 'Workbook', 'category' => 'Books',
            'unit_cost_usd' => 3, 'unit_price_usd' => 5,
        ]);
        $empty = InventoryItem::create([
            'code' => 'MN-ST-103', 'title' => 'Certificate paper', 'category' => 'Stationery',
            'unit_cost_usd' => 1, 'unit_price_usd' => 2,
        ]);

        foreach ([[$this->available, 50], [$this->low, 10], [$empty, 0]] as [$item, $quantity]) {
            InventoryStock::create([
                'inventory_item_id' => $item->id, 'branch_id' => $this->branch->id,
                'quantity' => $quantity, 'min_quantity' => 5,
            ]);
        }

        $this->operation($this->available, InventoryTxType::RETURN, 20);
        $this->operation($this->low, InventoryTxType::SALE, 5);
    }

    private function operation(InventoryItem $item, InventoryTxType $type, int $quantity): void
    {
        $operation = InventoryOperation::create([
            'code' => 'OP-'.$item->id.'-'.$type->value,
            'branch_id' => $this->branch->id, 'inventory_item_id' => $item->id,
            'quantity' => $quantity, 'tx_type' => $type->value,
            'recipient_category' => RecipientCategory::TEACHER->value,
            'recipient_name' => 'Rana Haddad', 'performed_by' => $this->employee->id,
        ]);

        // Backdated after insert: created_at is filled by the timestamp machinery.
        $operation->forceFill(['created_at' => Carbon::now()->subDays(7)])->saveQuietly();
    }

    /** 900,000 in, 250,000 out, both this month. */
    private function seedTreasury(): void
    {
        $this->log(TreasuryLogType::INCOME, 600000, Carbon::now());
        $this->log(TreasuryLogType::INCOME, 300000, Carbon::now());
        $this->log(TreasuryLogType::EXPENSE, 250000, Carbon::now());
        // Another branch's money, which must never reach this branch's report.
        MainTreasuryLog::create([
            'branch_id' => $this->otherBranch->id, 'treasury_id' => $this->treasury->id,
            'employee_id' => $this->employee->id, 'transaction_type' => TreasuryLogType::INCOME->value,
            'amount' => 5000000, 'paid_syp_new' => 5000000, 'description' => 'Homs fees',
        ]);
    }

    private function log(TreasuryLogType $type, float $amount, Carbon $at): void
    {
        $log = MainTreasuryLog::create([
            'branch_id' => $this->branch->id, 'treasury_id' => $this->treasury->id,
            'employee_id' => $this->employee->id, 'transaction_type' => $type->value,
            'amount' => $amount, 'paid_syp_new' => $amount,
            'description' => $type->value.' voucher',
        ]);

        $log->forceFill(['created_at' => $at])->saveQuietly();
    }
}
