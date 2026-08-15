<?php

namespace Tests\Unit\Services\Accountant;

use App\Enums\AuditAction;
use App\Enums\InventoryAdjustmentType;
use App\Enums\ShipmentStatus;
use App\Enums\TreasuryLogType;
use App\Interfaces\Accountant\TreasuryServiceInterface;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Course;
use App\Models\Employee;
use App\Models\EmployeePayroll;
use App\Models\ExchangeRate;
use App\Models\InventoryItem;
use App\Models\InventoryStock;
use App\Models\MainTreasury;
use App\Models\MainTreasuryLog;
use App\Models\Role;
use App\Models\Student;
use App\Models\StudentCourse;
use App\Models\Teacher;
use App\Models\User;
use App\Services\Accountant\AccountantPayrollService;
use App\Services\Accountant\ExchangeRateService;
use App\Services\Accountant\InventoryMovementService;
use App\Services\Accountant\InventoryService;
use App\Services\Accountant\ShipmentService;
use App\Services\Accountant\StudentFinanceService;
use App\Services\Accountant\TreasuryService;
use App\Services\Admin\EmployeeService;
use App\Services\AuditLogger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Tests\TestCase;

/**
 * Task 3: the audit trail as the money path actually writes it.
 *
 * AuditLoggerTest proves the writer works in isolation. This file proves the six services
 * of spec §2.3 really call it — the same operations, through the real code, with a signed-in
 * actor — because a logger nobody calls is an empty table, and the endpoint that reads it
 * would look fine over one.
 *
 * Two properties matter more than the individual lines and are asserted on their own:
 *
 * - **A rolled-back operation leaves no line.** The call sits inside the operation's own
 *   DB::transaction(), at the end, so the line and the money commit or vanish together.
 * - **A null return does not break the caller.** record() returns `?AuditLog` and hands
 *   back null when it swallowed a failure; every call site ignores the return, so a
 *   payment still completes when the trail cannot be written.
 */
class AuditTrailWiringTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private Branch $otherBranch;

    private User $user;

    private Employee $employee;

    private MainTreasury $treasury;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branch = Branch::factory()->create(['name' => 'Damascus']);
        $this->otherBranch = Branch::factory()->create(['name' => 'Homs']);

        $this->user = User::factory()->create(['first_name' => 'Rana', 'last_name' => 'Haddad']);
        $this->employee = Employee::factory()->create([
            'user_id' => $this->user->id,
            'branch_id' => $this->branch->id,
        ]);

        $this->treasury = MainTreasury::withoutGlobalScopes()->create([
            'branch_id' => $this->branch->id, 'employee_id' => $this->employee->id,
            'name' => 'Main drawer', 'balance' => 0,
        ]);
        ExchangeRate::create(['syp_new_rate' => 15000]);

        // The actor is read from the guard by AuditLogger, so every case below runs
        // signed in — which also puts BelongsToBranch in force, as it is in production.
        Sanctum::actingAs($this->user);
    }

    // ---- helpers -----------------------------------------------------------------------

    private function treasuryService(): TreasuryService
    {
        return new TreasuryService(new ExchangeRateService);
    }

    private function studentFinance(): StudentFinanceService
    {
        $rates = new ExchangeRateService;

        return new StudentFinanceService(new TreasuryService($rates), $rates);
    }

    private function payroll(): AccountantPayrollService
    {
        return new AccountantPayrollService(new TreasuryService(new ExchangeRateService));
    }

    private function inventory(): InventoryService
    {
        $rates = new ExchangeRateService;

        return new InventoryService(
            new InventoryMovementService,
            new StudentFinanceService(new TreasuryService($rates), $rates),
        );
    }

    private function shipments(): ShipmentService
    {
        return new ShipmentService(
            new InventoryMovementService,
            new TreasuryService(new ExchangeRateService),
        );
    }

    /** The newest line for an action, with a failure message that names what is missing. */
    private function line(AuditAction $action): AuditLog
    {
        $log = AuditLog::where('action', $action->value)->latest('id')->first();

        $this->assertNotNull($log, "no audit line was written for {$action->value}");

        return $log;
    }

    /** Every line is stamped with the signed-in actor, their employee row and their branch. */
    private function assertActorIsTheSignedInAccountant(AuditLog $log): void
    {
        $this->assertSame($this->user->id, $log->user_id);
        $this->assertSame($this->employee->id, $log->employee_id);
        $this->assertSame($this->branch->id, $log->branch_id);
    }

    private function income(float $sypNew = 900000): MainTreasuryLog
    {
        return $this->treasuryService()->record($this->branch->id, $this->employee->id, [
            'transaction_type' => TreasuryLogType::INCOME->value,
            'category' => 'Course fees', 'title' => 'Instalment',
            'description' => 'First instalment', 'paid_usd' => 0, 'paid_syp_new' => $sypNew,
        ]);
    }

    private function student(float $totalPrice = 1000000, float $paid = 0): Student
    {
        $student = Student::factory()->create();

        StudentCourse::withoutGlobalScopes()->create([
            'student_id' => $student->id,
            'course_id' => Course::factory()->create(['branch_id' => $this->branch->id])->id,
            'branch_id' => $this->branch->id,
            'start_date' => now()->toDateString(),
            'total_price' => $totalPrice,
            'paid' => $paid,
        ]);

        return $student;
    }

    private function item(string $code = 'MN-BK-101', int $quantity = 10): InventoryItem
    {
        $item = InventoryItem::create([
            'code' => $code, 'title' => 'Headway Elementary', 'category' => 'كتب دراسية',
            'unit_cost_usd' => 12, 'unit_price_usd' => 24,
        ]);

        InventoryStock::create([
            'inventory_item_id' => $item->id, 'branch_id' => $this->branch->id,
            'quantity' => $quantity, 'min_quantity' => 0,
        ]);

        return $item;
    }

    // ---- TreasuryService ---------------------------------------------------------------

    /**
     * The contract's own example (spec §2.3): a `reverse_transaction` on
     * `TreasuryTransactions`. The entity is the voucher that was reversed, not the
     * reversing one.
     */
    public function test_a_treasury_reversal_writes_the_contracts_own_audit_line(): void
    {
        $original = $this->income(225000);

        $reversal = $this->treasuryService()->reverse($original->id, $this->employee->id, 'قيد مكرر');

        $log = $this->line(AuditAction::REVERSE_TRANSACTION);

        $this->assertSame(AuditAction::REVERSE_TRANSACTION, $log->action);
        $this->assertSame('TreasuryTransactions', $log->entity_name);
        $this->assertSame((string) $original->id, $log->entity_id);
        $this->assertActorIsTheSignedInAccountant($log);
        $this->assertSame($reversal->id, $log->fresh()->metadata['reversal_id']);
        $this->assertSame('قيد مكرر', $log->fresh()->metadata['reason']);
    }

    public function test_recording_a_voucher_and_closing_the_drawer_are_both_audited(): void
    {
        $log = $this->income(500000);

        $recorded = $this->line(AuditAction::RECORD_TRANSACTION);
        $this->assertSame('TreasuryTransactions', $recorded->entity_name);
        $this->assertSame((string) $log->id, $recorded->entity_id);
        $this->assertActorIsTheSignedInAccountant($recorded);

        $closure = $this->treasuryService()->close($this->branch->id, $this->employee->id, [
            'treasury_id' => $this->treasury->id,
            'closure_date' => now()->toDateString(),
            'actual_syp_new' => 500000,
            'notes' => 'end of day',
        ]);

        $closed = $this->line(AuditAction::CLOSE_TREASURY);
        $this->assertSame('TreasuryClosures', $closed->entity_name);
        $this->assertSame((string) $closure->id, $closed->entity_id);
        $this->assertActorIsTheSignedInAccountant($closed);
    }

    /**
     * The property the placement of every call exists for: the line is written INSIDE the
     * operation's transaction, so an operation that rolls back leaves nothing claiming it
     * happened.
     */
    public function test_a_rolled_back_operation_leaves_no_audit_line(): void
    {
        try {
            DB::transaction(function () {
                $this->income(750000);

                throw new RuntimeException('the caller failed after the voucher was written');
            });
        } catch (RuntimeException) {
            // Expected: the point is what is left behind.
        }

        $this->assertSame(0, AuditLog::count(), 'a rolled-back voucher left an audit line behind');
        $this->assertSame(0, MainTreasuryLog::withoutGlobalScopes()->count());
    }

    /**
     * record() returns `?AuditLog` and hands back null whenever it swallowed a failure.
     * No call site may dereference that, so a trail that cannot be written must still
     * leave the money operation complete — and the container's logger, not the
     * constructor default, must be the one that gets used.
     */
    public function test_the_money_operation_completes_when_the_logger_returns_null(): void
    {
        $spy = new class extends AuditLogger
        {
            /** @var array<int, string> */
            public array $seen = [];

            public function record(string $action, string $entityName, ?string $entityId = null, array $metadata = []): ?AuditLog
            {
                $this->seen[] = $action;

                return null;
            }
        };

        $this->app->instance(AuditLogger::class, $spy);

        // Through the bound Logged(Cached(TreasuryService)) pipeline, so this also proves
        // the container injects its own logger rather than the constructor's default.
        $log = app(TreasuryServiceInterface::class)->record($this->branch->id, $this->employee->id, [
            'transaction_type' => TreasuryLogType::INCOME->value,
            'category' => 'Course fees', 'title' => 'Instalment',
            'description' => 'First instalment', 'paid_usd' => 0, 'paid_syp_new' => 300000,
        ]);

        $this->assertSame([AuditAction::RECORD_TRANSACTION->value], $spy->seen);
        $this->assertSame(300000.0, (float) $log->amount);
        $this->assertSame(300000.0, (float) $this->treasury->fresh()->balance);
        $this->assertSame(0, AuditLog::count());
    }

    // ---- StudentFinanceService ---------------------------------------------------------

    public function test_the_three_student_operations_are_audited_against_the_student(): void
    {
        $student = $this->student(totalPrice: 1000000);

        $this->studentFinance()->recordPayment(
            $student->id, $this->branch->id, $this->employee->id,
            ['paid_syp_new' => 400000, 'paid_usd' => 0]
        );

        $paid = $this->line(AuditAction::RECORD_PAYMENT);
        $this->assertSame('Students', $paid->entity_name);
        $this->assertSame((string) $student->id, $paid->entity_id);
        $this->assertActorIsTheSignedInAccountant($paid);
        $this->assertSame(400000.0, (float) $paid->fresh()->metadata['amount_syp_new']);

        // The voucher underneath the payment is audited too, by TreasuryService — one
        // operation each, not one line for both.
        $this->assertSame(1, AuditLog::where('action', AuditAction::RECORD_TRANSACTION->value)->count());

        $this->studentFinance()->adjust(
            $student->id, $this->branch->id, $this->employee->id,
            ['type' => 'fine', 'amount_syp_new' => 50000, 'reason' => 'Late payment']
        );

        $adjusted = $this->line(AuditAction::ADJUST_STUDENT);
        $this->assertSame('Students', $adjusted->entity_name);
        $this->assertSame((string) $student->id, $adjusted->entity_id);
        $this->assertSame('Late payment', $adjusted->fresh()->metadata['reason']);

        $this->studentFinance()->withdraw($student->id, ['withdrawal_reason' => 'Moved abroad']);

        $withdrawn = $this->line(AuditAction::WITHDRAW_STUDENT);
        $this->assertSame('Students', $withdrawn->entity_name);
        $this->assertSame((string) $student->id, $withdrawn->entity_id);
        $this->assertActorIsTheSignedInAccountant($withdrawn);
        $this->assertSame('Moved abroad', $withdrawn->fresh()->metadata['withdrawal_reason']);
    }

    // ---- AccountantPayrollService ------------------------------------------------------

    public function test_the_three_payroll_operations_are_audited(): void
    {
        $teacher = Teacher::create([
            'employee_id' => Employee::factory()->create(['branch_id' => $this->branch->id])->id,
        ]);

        EmployeePayroll::withoutGlobalScopes()->create([
            'branch_id' => $this->branch->id, 'employee_id' => $this->employee->id,
            'month' => 8, 'year' => 2026, 'base_salary' => 12000000,
            'total_commissions' => 0, 'total_deductions' => 0,
            'net_pay' => 12000000, 'status' => 'draft',
        ]);

        $this->payroll()->submitForApproval(8, 2026);

        $submitted = $this->line(AuditAction::SUBMIT_PAYROLL);
        $this->assertSame('Payrolls', $submitted->entity_name);
        $this->assertSame('2026-08', $submitted->entity_id);
        $this->assertActorIsTheSignedInAccountant($submitted);

        $this->payroll()->payout($teacher->id, $this->branch->id, $this->employee->id, [
            'period_start_date' => '2026-08-01', 'period_end_date' => '2026-08-31',
            'paid_usd' => 0, 'paid_syp_new' => 250000,
        ]);

        $paidOut = $this->line(AuditAction::PAYOUT_INSTRUCTOR);
        $this->assertSame('Teachers', $paidOut->entity_name);
        $this->assertSame((string) $teacher->id, $paidOut->entity_id);
        $this->assertSame(250000.0, (float) $paidOut->fresh()->metadata['amount_syp_new']);

        $advance = $this->payroll()->requestAdvance($this->branch->id, $this->employee->id, [
            'employee_id' => $this->employee->id, 'amount' => 100000, 'reason' => 'Family emergency',
        ]);

        $this->payroll()->actionAdvance($advance->id, $this->employee->id, 'approve');

        $actioned = $this->line(AuditAction::ACTION_ADVANCE);
        $this->assertSame('PayrollAdvances', $actioned->entity_name);
        $this->assertSame((string) $advance->id, $actioned->entity_id);
        $this->assertSame('approve', $actioned->fresh()->metadata['action']);
    }

    // ---- InventoryService --------------------------------------------------------------

    public function test_the_three_inventory_operations_are_audited(): void
    {
        $item = $this->item(quantity: 10);

        $adjustment = $this->inventory()->adjust([
            'branchId' => $this->branch->id, 'itemId' => $item->id,
            'type' => InventoryAdjustmentType::DAMAGE->value,
            'quantityChange' => -2, 'reason' => 'Water damage',
        ], $this->branch->id, $this->employee->id);

        $adjusted = $this->line(AuditAction::ADJUST_INVENTORY);
        $this->assertSame('InventoryAdjustments', $adjusted->entity_name);
        $this->assertSame((string) $adjustment->id, $adjusted->entity_id);
        $this->assertActorIsTheSignedInAccountant($adjusted);
        $this->assertSame(-2, $adjusted->fresh()->metadata['quantity_change']);

        $this->inventory()->applyReconciliation([
            'branchId' => $this->branch->id,
            'items' => [['itemId' => $item->id, 'countedQty' => 6]],
        ], $this->branch->id, $this->employee->id);

        $reconciled = $this->line(AuditAction::APPLY_RECONCILIATION);
        $this->assertSame('InventoryPhysicalCounts', $reconciled->entity_name);
        $this->assertSame((string) $this->branch->id, $reconciled->entity_id);
        $this->assertSame(1, $reconciled->fresh()->metadata['adjusted_items']);

        // Settled in full, so the arrears gate lets the claim through.
        $student = $this->student(totalPrice: 500000, paid: 500000);

        $deliverable = $this->inventory()->claimDeliverable($student->id, [
            'branchId' => $this->branch->id, 'itemId' => $item->id, 'quantity' => 1,
        ], $this->branch->id, $this->employee->id);

        $claimed = $this->line(AuditAction::CLAIM_DELIVERABLE);
        $this->assertSame('StudentDeliverables', $claimed->entity_name);
        $this->assertSame((string) $deliverable->id, $claimed->entity_id);
        $this->assertSame($student->id, $claimed->fresh()->metadata['student_id']);
    }

    // ---- ShipmentService ---------------------------------------------------------------

    public function test_a_shipment_transition_is_audited_with_the_status_it_moved_from(): void
    {
        $item = $this->item(quantity: 20);

        $shipment = $this->shipments()->create([
            'targetBranchId' => $this->otherBranch->id,
            'items' => [['itemId' => $item->id, 'quantity' => 5]],
        ], $this->branch->id, $this->employee->id);

        $this->shipments()->updateStatus(
            $shipment->id, ShipmentStatus::IN_TRANSIT->value, $this->branch->id, $this->employee->id
        );

        $log = $this->line(AuditAction::UPDATE_SHIPMENT_STATUS);
        $this->assertSame('Shipments', $log->entity_name);
        $this->assertSame((string) $shipment->id, $log->entity_id);
        $this->assertActorIsTheSignedInAccountant($log);
        $this->assertSame(ShipmentStatus::PENDING->value, $log->fresh()->metadata['from']);
        $this->assertSame(ShipmentStatus::IN_TRANSIT->value, $log->fresh()->metadata['to']);
    }

    // ---- create_user ---------------------------------------------------------------

    /**
     * Spec §2.3 names a "UserService" that does not exist: POST /accountant/users reuses
     * the Admin EmployeeService, so the line is written there — which also means the
     * Admin route creating the same user is audited, rather than only the Accountant one.
     */
    public function test_creating_a_staff_user_is_audited_against_the_new_user(): void
    {
        $role = Role::create(['name' => 'Secretary']);

        (new EmployeeService)->createEmployee([
            'first_name' => 'Nour', 'middle_name' => 'A', 'last_name' => 'Safa',
            'email' => 'nour@lingo.test', 'phone_number' => '0999',
            'password' => 'secret123', 'role_id' => $role->id,
        ]);

        $created = User::where('email', 'nour@lingo.test')->firstOrFail();

        $log = $this->line(AuditAction::CREATE_USER);
        $this->assertSame('Users', $log->entity_name);
        $this->assertSame((string) $created->id, $log->entity_id);
        $this->assertActorIsTheSignedInAccountant($log);
        $this->assertSame($role->id, $log->fresh()->metadata['role_id']);
        // Nothing that could be replayed as a credential ever reaches the trail.
        $this->assertStringNotContainsString('secret123', (string) json_encode($log->fresh()->metadata));
    }
}
