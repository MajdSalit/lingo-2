<?php

namespace Tests\Feature\Accountant;

use App\Enums\AuditAction;
use App\Enums\BackupStatus;
use App\Enums\BatchStatus;
use App\Enums\InventoryAdjustmentType;
use App\Enums\InventoryStatus;
use App\Enums\InventoryTxType;
use App\Enums\PayrollAdvanceStatus;
use App\Enums\PayrollApprovalStatus;
use App\Enums\RecipientCategory;
use App\Enums\RegistrationReceiptStatus;
use App\Enums\ShipmentStatus;
use App\Enums\ShipmentTransferType;
use App\Enums\StaffNotificationType;
use App\Enums\SupplyRequestStatus;
use App\Enums\TaskPriority;
use App\Enums\TaskStatus;
use App\Enums\TreasuryCategory;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Course;
use App\Models\DashboardActivityDismissal;
use App\Models\Employee;
use App\Models\Teacher;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AccountantSchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_four_new_tables_exist(): void
    {
        foreach (['exchange_rates', 'usd_banknote_serials', 'treasury_closures', 'payroll_advances'] as $table) {
            $this->assertTrue(Schema::hasTable($table), "missing table: {$table}");
        }
    }

    public function test_treasury_logs_carry_the_currency_breakdown(): void
    {
        $this->assertTrue(Schema::hasColumns('main_treasury_logs', [
            'paid_usd', 'paid_syp_new', 'rate_used', 'category', 'title', 'reversal_of_id',
        ]));
    }

    public function test_no_syp_old_column_survives_anywhere(): void
    {
        foreach (['main_treasury_logs', 'treasury_closures', 'exchange_rates'] as $table) {
            foreach (Schema::getColumnListing($table) as $column) {
                $this->assertStringNotContainsString('syp_old', $column,
                    "SYP-old was cancelled; {$table}.{$column} must not exist");
            }
        }
    }

    public function test_student_course_tracks_dues_and_withdrawal(): void
    {
        $this->assertTrue(Schema::hasColumns('student_course', [
            'due_date', 'withdrawn_at', 'withdrawal_reason',
        ]));
    }

    public function test_branches_carry_the_serial_requirement_setting(): void
    {
        $this->assertTrue(Schema::hasColumn('branches', 'require_100_dollar_serial'));
    }

    public function test_the_task_6b_tables_exist_with_their_columns(): void
    {
        $this->assertTrue(Schema::hasColumns('student_fines', [
            'branch_id', 'student_course_id', 'treasury_log_id',
            'amount', 'paid_amount', 'reason', 'issued_by', 'deleted_at',
        ]));

        $this->assertTrue(Schema::hasColumns('institute_financial_policies', [
            'branch_id', 'block_unpaid_reservations', 'unpaid_session_allowance',
        ]));
    }

    public function test_the_advance_status_enum_exposes_its_values(): void
    {
        $this->assertSame(['pending', 'approved', 'rejected'], PayrollAdvanceStatus::values());
    }

    // ---------------------------------------------------------------------
    // Phase 2 — inventory and shipping
    // ---------------------------------------------------------------------

    /**
     * Every money column the inventory phase added, and the width each one needs.
     *
     * Phase 1 shipped Blueprint's float(), which is double(8,2) in MySQL: a ceiling of
     * 999,999.99, below one SYP-new course fee. SQLite ignores the width, so CI ran green
     * on a schema that could not hold the numbers the API writes.
     *
     * @var array<string, array<int, string>>
     */
    private const MONEY_COLUMNS = [
        'inventory_items' => ['unit_cost_usd', 'unit_price_usd'],
        'shipments' => ['shipping_fee_usd', 'items_value_usd'],
        'shipment_items' => ['unit_cost_usd'],
        'student_deliverables' => ['unit_price_usd'],
    ];

    public function test_the_eight_inventory_tables_exist(): void
    {
        foreach ([
            'inventory_items',
            'inventory_stocks',
            'inventory_supply_requests',
            'shipments',
            'shipment_items',
            'inventory_adjustments',
            'inventory_physical_counts',
            'student_deliverables',
        ] as $table) {
            $this->assertTrue(Schema::hasTable($table), "missing table: {$table}");
        }
    }

    public function test_the_inventory_tables_carry_their_columns(): void
    {
        $expected = [
            'inventory_items' => [
                'code', 'title', 'category', 'unit_cost_usd', 'unit_price_usd',
                'is_returnable', 'is_active', 'deleted_at',
            ],
            'inventory_stocks' => ['inventory_item_id', 'branch_id', 'quantity', 'min_quantity'],
            'inventory_supply_requests' => [
                'code', 'inventory_item_id', 'item_title', 'source_branch_id', 'target_branch_id',
                'requested_qty', 'approved_qty', 'status', 'reason', 'rejection_reason',
                'requested_by', 'actioned_by', 'actioned_at', 'deleted_at',
            ],
            'shipments' => [
                'code', 'inventory_supply_request_id', 'source_branch_id', 'target_branch_id',
                'transfer_type', 'status', 'shipping_fee_usd', 'items_value_usd', 'items_summary',
                'carrier', 'tracking_no', 'treasury_log_id', 'created_by',
                'dispatched_at', 'delivered_at', 'deleted_at',
            ],
            'shipment_items' => ['shipment_id', 'inventory_item_id', 'quantity', 'unit_cost_usd'],
            'inventory_adjustments' => [
                'inventory_item_id', 'branch_id', 'type', 'quantity_change', 'quantity_before',
                'quantity_after', 'reason', 'shipment_id', 'student_id', 'performed_by',
            ],
            'inventory_physical_counts' => [
                'inventory_item_id', 'branch_id', 'system_qty', 'counted_qty',
                'counted_by', 'applied_at', 'applied_by',
            ],
            'student_deliverables' => [
                'student_id', 'inventory_item_id', 'branch_id', 'quantity', 'unit_price_usd',
                'claimed_at', 'due_back_at', 'returned_at', 'delivered_by', 'inventory_adjustment_id',
            ],
        ];

        foreach ($expected as $table => $columns) {
            foreach ($columns as $column) {
                // One assertion per column, not hasColumns() over the list, so a failure
                // names the column instead of saying "false is not true".
                $this->assertTrue(Schema::hasColumn($table, $column),
                    "missing column: {$table}.{$column}");
            }
        }
    }

    public function test_branches_carry_the_main_warehouse_flag_defaulting_to_false(): void
    {
        $this->assertTrue(Schema::hasColumn('branches', 'is_main_warehouse'));

        // The default matters as much as the column: the flag decides which location
        // `mainStock()` reads and which way `transfer_type` is derived, and a branch
        // created by any other part of the app must not silently become a second
        // warehouse. The cast is asserted at the same time — the whole codebase reads
        // this as a boolean rather than through a Branch helper.
        $this->assertFalse(Branch::factory()->create()->fresh()->is_main_warehouse,
            'a newly created branch must not default to being the main warehouse');
    }

    /**
     * Spec §2.1 exists to protect exactly this constraint: one stock row per item per
     * location. Two rows for the same pair means every read picks one arbitrarily and
     * half the movements land on the other, which no amount of application code recovers
     * from. Asserted by inserting the duplicate, not by reading the index — a UNIQUE that
     * the driver does not actually enforce would satisfy an index listing perfectly.
     */
    public function test_a_second_stock_row_for_the_same_item_and_branch_is_refused(): void
    {
        $branch = Branch::factory()->create();

        $itemId = DB::table('inventory_items')->insertGetId([
            'code' => 'TST-UNIQ-1',
            'title' => 'Schema fixture',
            'category' => 'books',
            'unit_cost_usd' => 1.00,
            'unit_price_usd' => 2.00,
            'is_returnable' => false,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $row = [
            'inventory_item_id' => $itemId,
            'branch_id' => $branch->id,
            'quantity' => 5,
            'min_quantity' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ];

        DB::table('inventory_stocks')->insert($row);

        try {
            DB::table('inventory_stocks')->insert(array_merge($row, ['quantity' => 99]));
            $this->fail('a second inventory_stocks row for the same item and branch was accepted; '
                .'unique(inventory_item_id, branch_id) is missing or not enforced');
        } catch (QueryException $e) {
            $this->assertStringContainsStringIgnoringCase('unique', $e->getMessage());
        }

        $this->assertSame(1, DB::table('inventory_stocks')
            ->where('inventory_item_id', $itemId)->where('branch_id', $branch->id)->count());
        $this->assertSame(5, (int) DB::table('inventory_stocks')
            ->where('inventory_item_id', $itemId)->value('quantity'),
            'the refused insert must not have overwritten the surviving row');
    }

    public function test_the_two_composite_unique_indexes_are_declared(): void
    {
        // The behavioural test above proves inventory_stocks; this proves the index is
        // there under both drivers and covers shipment_items too, whose fixture would
        // cost two branches and an employee for the same guarantee. A second line for the
        // same item would be dispatched twice and double-counted by the items_value_usd
        // recompute.
        $this->assertContains(['inventory_item_id', 'branch_id'], $this->uniqueIndexes('inventory_stocks'),
            'inventory_stocks is missing unique(inventory_item_id, branch_id)');

        $this->assertContains(['shipment_id', 'inventory_item_id'], $this->uniqueIndexes('shipment_items'),
            'shipment_items is missing unique(shipment_id, inventory_item_id)');
    }

    public function test_inventory_money_columns_are_decimal_and_never_float(): void
    {
        $this->assertMoneyColumns(self::MONEY_COLUMNS);
    }

    /**
     * Extracted in Phase 4 so its three money tables are held to the identical standard
     * rather than to a second, drifting copy of it.
     *
     * @param  array<string, array<int, string>>  $map
     */
    private function assertMoneyColumns(array $map): void
    {
        foreach ($map as $table => $columns) {
            foreach ($columns as $column) {
                $type = $this->columnType($table, $column);

                // MySQL says `decimal(15,2)`, SQLite says `numeric` — both drivers name
                // the family, which is what separates it from float/double.
                $this->assertMatchesRegularExpression('/^(decimal|numeric)/', $type,
                    "{$table}.{$column} is `{$type}`; money is decimal(15,2), never float or double");

                if (DB::connection()->getDriverName() !== 'mysql') {
                    // SQLite parses the width and throws it away, which is precisely why
                    // CI could not catch the double(8,2) ceiling. The family check above
                    // still runs on both.
                    continue;
                }

                preg_match('/^decimal\((\d+),(\d+)\)$/', $type, $m);

                $this->assertNotEmpty($m, "{$table}.{$column} is `{$type}`, not a decimal with a declared width");
                $this->assertGreaterThanOrEqual(15, (int) $m[1],
                    "{$table}.{$column} is {$type}: a course fee in SYP-new needs 15 digits");
                $this->assertSame(2, (int) $m[2], "{$table}.{$column} must keep 2 decimal places");
            }
        }
    }

    /**
     * The generalisation of the same bug: any column anywhere whose name says it holds
     * money must not be a float. Names are swept rather than listed so the next money
     * column added to this schema is covered the day it is written.
     */
    public function test_no_money_column_in_the_schema_is_a_float(): void
    {
        $moneyish = '/(_usd|_syp_new|amount|price|balance|salary|fee|rate)$/';
        $offenders = [];

        foreach ($this->tables() as $table) {
            foreach ($this->columnTypes($table) as $column => $type) {
                if (preg_match($moneyish, $column) && preg_match('/^(float|double|real)/', $type)) {
                    $offenders[] = "{$table}.{$column} ({$type})";
                }
            }
        }

        $this->assertSame([], $offenders,
            'money stored as a float: '.implode(', ', $offenders));
    }

    /**
     * `quantity_change` is the only signed quantity in the schema and the ledger is
     * useless without it: an unsigned column turns every write-off into a driver error.
     * `inventory_stocks.quantity` is signed for the opposite reason — if a bug ever gets
     * past the service's 422 the row must be able to hold the wrong number so
     * reconciliation can surface it.
     */
    public function test_the_movement_ledger_holds_negative_quantities(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('SQLite has no unsigned integers, so there is nothing to assert');
        }

        foreach ([
            'inventory_adjustments' => ['quantity_change', 'quantity_before', 'quantity_after'],
            'inventory_stocks' => ['quantity', 'min_quantity'],
            'inventory_physical_counts' => ['system_qty', 'counted_qty'],
        ] as $table => $columns) {
            foreach ($columns as $column) {
                $this->assertStringNotContainsString('unsigned', $this->columnType($table, $column),
                    "{$table}.{$column} is unsigned; a negative movement would be a driver error");
            }
        }
    }

    /**
     * The movement ledger is append-only and a deliverable points at one of its rows.
     * Soft-deleting either is the stock/ledger divergence spec §2.3 forbids — the trait
     * on StudentDeliverable was a real Task 1 defect, and it died on the missing column
     * rather than quietly hiding rows only because the column was never added.
     */
    public function test_the_append_only_tables_do_not_soft_delete(): void
    {
        foreach ([
            'inventory_adjustments',
            'inventory_stocks',
            'inventory_physical_counts',
            'shipment_items',
            'student_deliverables',
        ] as $table) {
            $this->assertFalse(Schema::hasColumn($table, 'deleted_at'),
                "{$table} must not soft-delete");
        }
    }

    public function test_the_inventory_enums_expose_their_values(): void
    {
        $this->assertSame(['in_stock', 'low_stock', 'out_of_stock'], InventoryStatus::values());
        $this->assertSame(['pending', 'approved', 'rejected', 'cancelled'], SupplyRequestStatus::values());
        $this->assertSame(['pending', 'in_transit', 'delivered', 'cancelled'], ShipmentStatus::values());
        $this->assertSame(['main_to_branch', 'branch_to_main', 'branch_to_branch'], ShipmentTransferType::values());
        $this->assertSame([
            'damage', 'loss', 'correction', 'reconciliation',
            'shipment_out', 'shipment_in', 'student_claim', 'student_return',
            // Phase 4: a counter dispense is its own movement type. Its recipient may be a
            // teacher or an administrator, so recording it as a student claim would put a
            // student's name on a row that never involved one.
            'dispense', 'dispense_return',
        ], InventoryAdjustmentType::values());

        // The dispatch fee is booked through the same treasury as everything else, so the
        // category has to exist there or the expense cannot be written at all.
        $this->assertContains('shipping', TreasuryCategory::values());
    }

    // ---------------------------------------------------------------------
    // Phase 3 — courses, audit, staff feed, backups
    // ---------------------------------------------------------------------

    public function test_the_six_phase_three_tables_exist(): void
    {
        foreach ([
            'course_batches',
            'course_batch_sessions',
            'audit_logs',
            'staff_notifications',
            'staff_tasks',
            'database_backups',
        ] as $table) {
            $this->assertTrue(Schema::hasTable($table), "missing table: {$table}");
        }
    }

    public function test_the_phase_three_tables_carry_their_columns(): void
    {
        $expected = [
            'course_batches' => [
                'code', 'course_id', 'branch_id', 'teacher_id', 'instructor_name',
                'start_date', 'schedule_days', 'total_sessions', 'max_capacity',
                'status', 'created_by', 'deleted_at',
            ],
            'course_batch_sessions' => [
                'course_batch_id', 'lesson_plan_id', 'sequence', 'session_date',
            ],
            'audit_logs' => [
                'user_id', 'employee_id', 'branch_id', 'action',
                'entity_name', 'entity_id', 'ip_address', 'metadata', 'created_at',
            ],
            'staff_notifications' => [
                'branch_id', 'type', 'title', 'message', 'entity_name', 'entity_id', 'read_at',
            ],
            'staff_tasks' => [
                'branch_id', 'title', 'description', 'sender_employee_id', 'assignee_employee_id',
                'due_date', 'priority', 'status', 'completed_at', 'deleted_at',
            ],
            'database_backups' => [
                'code', 'file_name', 'file_path', 'disk', 'file_size_bytes',
                'status', 'error', 'table_count', 'row_count', 'created_by',
            ],
        ];

        foreach ($expected as $table => $columns) {
            foreach ($columns as $column) {
                // One assertion per column, as above, so a failure names the column.
                $this->assertTrue(Schema::hasColumn($table, $column),
                    "missing column: {$table}.{$column}");
            }
        }
    }

    /**
     * `capacity` is the denominator of every occupancy figure GET /accountant/courses
     * reports, and its nullability is the feature: a course nobody has sized is a real
     * state that §2.2 excludes from the average. Defaulting it to 0 would make an unsized
     * course indistinguishable from a course with no seats and drag the institute's
     * average down with a number nobody typed — so the default is asserted, not just the
     * column.
     */
    public function test_a_course_is_unsized_until_somebody_sizes_it(): void
    {
        $this->assertTrue(Schema::hasColumn('courses', 'capacity'));

        $this->assertNull(Course::factory()->create()->fresh()->capacity,
            'a course created without a capacity must stay NULL, never 0');

        $this->assertSame(20, (int) Course::factory()->create(['capacity' => 20])->fresh()->capacity);
    }

    /**
     * unique(course_batch_id, sequence) is what stops a retried generation from doubling
     * a cohort's timetable — two rows numbered 3 means every "session 3 of 12" answer
     * picks one arbitrarily and the count no longer matches `total_sessions`. Asserted by
     * inserting the duplicate rather than by reading the index, as inventory_stocks is: an
     * index the driver does not actually enforce satisfies a listing perfectly.
     */
    public function test_a_second_session_with_the_same_sequence_in_a_batch_is_refused(): void
    {
        $batchId = $this->batchRow();

        $row = [
            'course_batch_id' => $batchId,
            'sequence' => 3,
            'session_date' => '2026-09-06',
            'created_at' => now(),
            'updated_at' => now(),
        ];

        DB::table('course_batch_sessions')->insert($row);

        try {
            DB::table('course_batch_sessions')->insert(array_merge($row, ['session_date' => '2026-09-13']));
            $this->fail('a second course_batch_sessions row with the same sequence was accepted; '
                .'unique(course_batch_id, sequence) is missing or not enforced');
        } catch (QueryException $e) {
            $this->assertStringContainsStringIgnoringCase('unique', $e->getMessage());
        }

        $this->assertSame(1, DB::table('course_batch_sessions')
            ->where('course_batch_id', $batchId)->where('sequence', 3)->count());
        $this->assertSame('2026-09-06', substr((string) DB::table('course_batch_sessions')
            ->where('course_batch_id', $batchId)->value('session_date'), 0, 10),
            'the refused insert must not have moved the surviving session');
    }

    /**
     * The audit trail is append-only, and the schema is where that is enforced rather
     * than merely intended: with no `updated_at` there is nothing for an edit to stamp,
     * and with no `deleted_at` there is nothing to hide a line behind. `created_at` is
     * `useCurrent()` so a row written straight through the query builder — bypassing
     * Eloquent, as any later console tool would — is still dated.
     */
    public function test_an_audit_line_is_stamped_on_insert_and_can_never_be_updated(): void
    {
        $this->assertTrue(Schema::hasColumn('audit_logs', 'created_at'));

        $this->assertFalse(Schema::hasColumn('audit_logs', 'updated_at'),
            'audit_logs must not carry updated_at: a log line is never edited');
        $this->assertFalse(Schema::hasColumn('audit_logs', 'deleted_at'),
            'audit_logs must not soft-delete');

        $this->assertNull(AuditLog::UPDATED_AT,
            'AuditLog must never try to write updated_at');

        // 45 characters — an IPv6 literal with an embedded IPv4 tail, the widest address
        // request()->ip() can hand over. A narrower column loses the end of it.
        $ipv6 = '1234:5678:9abc:def0:1234:5678:255.255.255.255';
        $this->assertSame(45, strlen($ipv6));

        $id = DB::table('audit_logs')->insertGetId([
            'action' => AuditAction::RECORD_TRANSACTION->value,
            'entity_name' => 'TreasuryTransactions',
            'ip_address' => $ipv6,
        ]);

        $row = DB::table('audit_logs')->find($id);

        $this->assertNotNull($row->created_at,
            'created_at is not useCurrent(): a line written through the query builder is undated');
        $this->assertSame($ipv6, $row->ip_address,
            'ip_address is too narrow to hold an IPv6 literal');
    }

    /**
     * Which Phase 3 rows may be revised and which are evidence. A batch is a plan and a
     * task is work, so both keep an undo; a timetable row belongs to its batch and
     * cascades with it; and the audit trail, the feed and the backup log are records of
     * things that happened — hiding one is the divergence spec §2.3 forbids for stock,
     * for the same reason.
     */
    public function test_only_the_two_revisable_phase_three_tables_soft_delete(): void
    {
        foreach (['course_batches', 'staff_tasks'] as $table) {
            $this->assertTrue(Schema::hasColumn($table, 'deleted_at'),
                "{$table} must soft-delete");
        }

        foreach (['course_batch_sessions', 'audit_logs', 'staff_notifications', 'database_backups'] as $table) {
            $this->assertFalse(Schema::hasColumn($table, 'deleted_at'),
                "{$table} must not soft-delete");
        }
    }

    public function test_the_phase_three_enums_expose_their_values(): void
    {
        $this->assertSame(['active', 'completed', 'cancelled'], BatchStatus::values());
        $this->assertSame(['pending', 'in_progress', 'completed'], TaskStatus::values());
        $this->assertSame(['low', 'medium', 'high'], TaskPriority::values());
        $this->assertSame(['low_stock', 'unpaid_student', 'announcement'], StaffNotificationType::values());
        $this->assertSame(['pending', 'completed', 'failed'], BackupStatus::values());

        // The audit trail's covered set is fixed by spec §2.3 and cast on the model, so a
        // case removed here silently stops being writable at all.
        $this->assertContains('record_transaction', AuditAction::values());
        $this->assertContains('create_batch', AuditAction::values());
        $this->assertContains('create_backup', AuditAction::values());
    }

    // ---------------------------------------------------------------------
    // Phase 4 — the v4 gap-analysis contracts
    // ---------------------------------------------------------------------

    /**
     * Phase 4's money, on the same terms as MONEY_COLUMNS above: Blueprint's float() is
     * double(8,2) in MySQL, a ceiling of 999,999.99 — below one SYP-new course fee and
     * far below a branch's monthly payroll transfer. SQLite ignores the width, so CI
     * cannot see the ceiling; the width assertion below is MySQL-only for that reason.
     *
     * @var array<string, array<int, string>>
     */
    private const PHASE_4_MONEY_COLUMNS = [
        'inventory_operations' => ['amount_usd', 'amount_syp_new'],
        'registration_receipts' => ['total_amount_usd', 'required_now_usd', 'paid_amount_usd'],
        'payroll_periods' => ['requested_amount_syp_new', 'transferred_amount_syp_new'],
    ];

    public function test_the_five_phase_four_tables_exist(): void
    {
        foreach ([
            'inventory_operations',
            'registration_receipts',
            'payroll_periods',
            'dashboard_activity_dismissals',
            'shipment_receipt_confirmations',
        ] as $table) {
            $this->assertTrue(Schema::hasTable($table), "missing table: {$table}");
        }
    }

    public function test_the_phase_four_tables_carry_their_columns(): void
    {
        $expected = [
            'inventory_operations' => [
                'code', 'branch_id', 'inventory_item_id', 'inventory_adjustment_id',
                'treasury_log_id', 'quantity', 'tx_type', 'recipient_category',
                'recipient_name', 'academic_id', 'student_id',
                'amount_usd', 'amount_syp_new', 'performed_by',
            ],
            'registration_receipts' => [
                'code', 'branch_id', 'student_course_id', 'total_amount_usd',
                'required_now_usd', 'paid_amount_usd', 'next_due_date', 'status', 'notes',
                'treasury_log_id', 'collected_by', 'collected_at', 'deleted_at',
            ],
            'payroll_periods' => [
                'branch_id', 'month', 'year', 'approval_status', 'rejection_reason',
                'requested_amount_syp_new', 'transferred_amount_syp_new',
                'submitted_by', 'approved_by', 'funds_confirmed_by',
                'submitted_at', 'approved_at',
                'funds_requested_at', 'funds_sent_at', 'funds_received_at',
            ],
            'dashboard_activity_dismissals' => ['employee_id', 'audit_log_id', 'created_at'],
            'shipment_receipt_confirmations' => [
                'code', 'tracking_no', 'shipment_id', 'branch_id',
                'destination_branch', 'carrier', 'notes', 'confirmed_by',
            ],
        ];

        foreach ($expected as $table => $columns) {
            foreach ($columns as $column) {
                // One assertion per column, as in every block above, so a failure names
                // the column instead of saying "false is not true".
                $this->assertTrue(Schema::hasColumn($table, $column),
                    "missing column: {$table}.{$column}");
            }
        }
    }

    /**
     * The four columns Phase 4 added to tables Phase 3 already built (spec §3.1). Each one
     * is the difference between a read-only record and something a client writes:
     * `target_role` is what POST /notifications addresses, `recipient_name` /
     * `recipient_role` are what POST /tasks sends instead of an employee id, and `paid_at`
     * is the settlement date GET /financials/fines reports.
     *
     * All four are nullable, which is not decoration: every row these three tables already
     * hold predates them, and a NOT NULL addition would have failed the migration on any
     * database with data in it.
     */
    public function test_the_four_phase_four_columns_landed_and_are_nullable(): void
    {
        $expected = [
            'staff_notifications' => ['target_role'],
            'staff_tasks' => ['recipient_name', 'recipient_role'],
            'student_fines' => ['paid_at'],
        ];

        foreach ($expected as $table => $columns) {
            foreach ($columns as $column) {
                $this->assertTrue(Schema::hasColumn($table, $column),
                    "missing column: {$table}.{$column}");
                $this->assertTrue($this->columnIsNullable($table, $column),
                    "{$table}.{$column} must be nullable: every row that predates it has no value");
            }
        }
    }

    /**
     * The whole reason `payroll_periods` exists is that there is exactly one answer to
     * "was August approved at this branch?". A second row is a second answer, and the
     * ladder would then approve one of them and pay against the other — with
     * POST /payroll/records/{id}/pay checking whichever the query happened to return.
     *
     * Asserted by inserting the duplicate rather than by reading the index, as
     * inventory_stocks and course_batch_sessions are: a UNIQUE the driver does not
     * actually enforce satisfies an index listing perfectly.
     */
    public function test_a_second_payroll_period_for_the_same_branch_and_month_is_refused(): void
    {
        $branch = Branch::factory()->create();

        $row = [
            'branch_id' => $branch->id,
            'month' => 8,
            'year' => 2026,
            'approval_status' => PayrollApprovalStatus::PENDING_APPROVAL->value,
            'created_at' => now(),
            'updated_at' => now(),
        ];

        DB::table('payroll_periods')->insert($row);

        try {
            DB::table('payroll_periods')->insert(array_merge($row, [
                'approval_status' => PayrollApprovalStatus::PAYROLL_APPROVED->value,
            ]));
            $this->fail('a second payroll_periods row for the same branch and month was accepted; '
                .'unique(branch_id, month, year) is missing or not enforced');
        } catch (QueryException $e) {
            $this->assertStringContainsStringIgnoringCase('unique', $e->getMessage());
        }

        $this->assertSame(1, DB::table('payroll_periods')
            ->where('branch_id', $branch->id)->where('month', 8)->where('year', 2026)->count());
        $this->assertSame(PayrollApprovalStatus::PENDING_APPROVAL->value, DB::table('payroll_periods')
            ->where('branch_id', $branch->id)->value('approval_status'),
            'the refused insert must not have advanced the surviving period');

        // The same month at another branch is a different question and must be allowed —
        // a unique on (month, year) alone would let one branch's approval block every
        // other branch's payroll for that month.
        DB::table('payroll_periods')->insert(array_merge($row, [
            'branch_id' => Branch::factory()->create()->id,
        ]));

        $this->assertSame(2, DB::table('payroll_periods')->where('month', 8)->where('year', 2026)->count());
    }

    /**
     * A dismissal is an assertion — "I have seen this one" — not an event, so dismissing
     * twice is the same assertion and not a second one. The unique index is what closes
     * the race in dismissActivity()'s firstOrCreate: two clicks arriving together both
     * find nothing and both insert, and without the index the feed's NOT EXISTS would
     * then be filtering against a table growing a row per click.
     */
    public function test_a_second_dismissal_of_the_same_line_by_the_same_employee_is_refused(): void
    {
        $branch = Branch::factory()->create();
        $employee = Employee::factory()->create(['branch_id' => $branch->id]);

        $auditLogId = DB::table('audit_logs')->insertGetId([
            'action' => AuditAction::RECORD_TRANSACTION->value,
            'entity_name' => 'TreasuryTransactions',
            'branch_id' => $branch->id,
        ]);

        $row = ['employee_id' => $employee->id, 'audit_log_id' => $auditLogId];

        DB::table('dashboard_activity_dismissals')->insert($row);

        try {
            DB::table('dashboard_activity_dismissals')->insert($row);
            $this->fail('a second dashboard_activity_dismissals row for the same employee and line '
                .'was accepted; unique(employee_id, audit_log_id) is missing or not enforced');
        } catch (QueryException $e) {
            $this->assertStringContainsStringIgnoringCase('unique', $e->getMessage());
        }

        $this->assertSame(1, DB::table('dashboard_activity_dismissals')
            ->where('employee_id', $employee->id)->where('audit_log_id', $auditLogId)->count());

        // A colleague dismissing the same line is a different assertion: the feed is
        // per-person, and one employee hiding a card must not hide it for the branch.
        DB::table('dashboard_activity_dismissals')->insert([
            'employee_id' => Employee::factory()->create(['branch_id' => $branch->id])->id,
            'audit_log_id' => $auditLogId,
        ]);

        $this->assertSame(2, DB::table('dashboard_activity_dismissals')
            ->where('audit_log_id', $auditLogId)->count());
    }

    /**
     * The opposite assertion, and it is the one worth writing down: tracking_no is
     * INDEXED and deliberately NOT unique. A multi-leg transfer is legitimately confirmed
     * by two branches under one waybill, and a clerk re-typing a number they already
     * entered must get an answer rather than a 500 out of the database.
     */
    public function test_the_same_waybill_may_be_confirmed_more_than_once(): void
    {
        $branch = Branch::factory()->create();
        $employee = Employee::factory()->create(['branch_id' => $branch->id]);

        foreach (['SHPCNF-SCHEMA-1', 'SHPCNF-SCHEMA-2'] as $code) {
            DB::table('shipment_receipt_confirmations')->insert([
                'code' => $code,
                'tracking_no' => 'ALF-2026-0042',
                'branch_id' => $branch->id,
                'confirmed_by' => $employee->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $this->assertSame(2, DB::table('shipment_receipt_confirmations')
            ->where('tracking_no', 'ALF-2026-0042')->count(),
            'tracking_no must not be unique: a multi-leg transfer is confirmed at both ends');
    }

    public function test_phase_four_money_columns_are_decimal_and_never_float(): void
    {
        $this->assertMoneyColumns(self::PHASE_4_MONEY_COLUMNS);
    }

    /**
     * Which of the five may be revised and which are evidence. A receipt is a document —
     * cancelling one has to leave what was asked for on the record — and it is the only
     * one. The operations log, the period ladder, a dismissal and a receipt confirmation
     * are all records of something that happened, and hiding one is the divergence spec
     * §2.3 forbids for stock, for the same reason.
     */
    public function test_only_the_registration_receipt_soft_deletes(): void
    {
        $this->assertTrue(Schema::hasColumn('registration_receipts', 'deleted_at'),
            'registration_receipts must soft-delete');

        foreach ([
            'inventory_operations',
            'payroll_periods',
            'dashboard_activity_dismissals',
            'shipment_receipt_confirmations',
        ] as $table) {
            $this->assertFalse(Schema::hasColumn($table, 'deleted_at'),
                "{$table} must not soft-delete");
        }
    }

    /**
     * A dismissal is stamped once and never edited, exactly like an audit line — so there
     * is no updated_at for an edit to touch, and the model must not try to write one.
     */
    public function test_a_dismissal_is_stamped_once_and_never_updated(): void
    {
        $this->assertTrue(Schema::hasColumn('dashboard_activity_dismissals', 'created_at'));

        $this->assertFalse(Schema::hasColumn('dashboard_activity_dismissals', 'updated_at'),
            'dashboard_activity_dismissals must not carry updated_at: a dismissal is never edited');

        $this->assertNull(DashboardActivityDismissal::UPDATED_AT,
            'DashboardActivityDismissal must never try to write updated_at');

        // useCurrent(), so a row written straight through the query builder is dated.
        $branch = Branch::factory()->create();

        $id = DB::table('dashboard_activity_dismissals')->insertGetId([
            'employee_id' => Employee::factory()->create(['branch_id' => $branch->id])->id,
            'audit_log_id' => DB::table('audit_logs')->insertGetId([
                'action' => AuditAction::RECORD_TRANSACTION->value,
                'entity_name' => 'TreasuryTransactions',
            ]),
        ]);

        $this->assertNotNull(DB::table('dashboard_activity_dismissals')->find($id)->created_at,
            'created_at is not useCurrent(): a dismissal written through the query builder is undated');
    }

    public function test_the_phase_four_enums_expose_their_values(): void
    {
        // Eight states, not the plan's seven: `rejected` is a state the period can be in,
        // and the ladder has to be able to name it.
        $this->assertSame([
            'draft', 'pending_approval', 'payroll_approved', 'funds_requested',
            'funds_sent_notification', 'funds_received', 'paid', 'rejected',
        ], PayrollApprovalStatus::values());

        $this->assertSame(['sale', 'issue', 'return'], InventoryTxType::values());
        $this->assertSame(['student', 'teacher', 'admin'], RecipientCategory::values());
        $this->assertSame(['pending', 'collected', 'cancelled'], RegistrationReceiptStatus::values());

        // A dispense with a payment books an income voucher, so the category has to exist
        // there or the money cannot be recorded at all. Same for an individual salary
        // payment, which is an expense distinct from the date-windowed instructor payout.
        $this->assertContains('inventory_sale', TreasuryCategory::values());
        $this->assertContains('salary', TreasuryCategory::values());

        // The nine actions spec §4.3 added. All nine are emitted — AuditActionCoverageTest
        // proves that separately — but the cast on AuditLog means a case removed here
        // silently stops being writable at all.
        foreach ([
            'dispense_inventory', 'pay_fine', 'collect_receipt',
            'approve_payroll', 'reject_payroll', 'pay_payroll_record',
            'create_task', 'send_notification', 'confirm_shipment_receipt',
        ] as $action) {
            $this->assertContains($action, AuditAction::values());
        }
    }

    /**
     * A cohort row and the four rows it needs to exist. Built through the query builder
     * because the point is the constraint, not the model.
     */
    private function batchRow(): int
    {
        $branch = Branch::factory()->create();
        $employee = Employee::factory()->create(['branch_id' => $branch->id]);
        $teacher = Teacher::factory()->create(['employee_id' => $employee->id]);
        $course = Course::factory()->create(['branch_id' => $branch->id]);

        $id = DB::table('course_batches')->insertGetId([
            'code' => 'BATCH-SCHEMA-1',
            'course_id' => $course->id,
            'branch_id' => $branch->id,
            'teacher_id' => $teacher->id,
            'instructor_name' => 'Schema fixture',
            'start_date' => '2026-09-06',
            'schedule_days' => json_encode(['SUN']),
            'total_sessions' => 12,
            'max_capacity' => 20,
            'status' => BatchStatus::ACTIVE->value,
            'created_by' => $employee->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $id;
    }

    // ---------------------------------------------------------------------
    // Driver-aware schema introspection. doctrine/dbal is not installed, so
    // Schema::getColumnType() is unavailable and each driver is asked directly.
    // ---------------------------------------------------------------------

    /** @return array<int, string> */
    private function tables(): array
    {
        $connection = Schema::getConnection();

        if ($connection->getDriverName() === 'sqlite') {
            return array_map(fn ($r) => $r->name, $connection->select(
                "SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'"
            ));
        }

        return array_map(fn ($r) => $r->t, $connection->select(
            'SELECT table_name AS t FROM information_schema.tables WHERE table_schema = DATABASE()'
        ));
    }

    /** @return array<string, string> column name => declared type, lowercased */
    private function columnTypes(string $table): array
    {
        $connection = Schema::getConnection();
        $types = [];

        if ($connection->getDriverName() === 'sqlite') {
            foreach ($connection->select('PRAGMA table_info("'.$table.'")') as $column) {
                $types[$column->name] = strtolower($column->type);
            }

            return $types;
        }

        foreach ($connection->select('SHOW COLUMNS FROM `'.$table.'`') as $column) {
            $types[$column->Field] = strtolower($column->Type);
        }

        return $types;
    }

    /**
     * Whether a column accepts NULL. PRAGMA reports `notnull` as 0/1; MySQL's SHOW
     * COLUMNS reports `Null` as YES/NO. doctrine/dbal is not installed, so each driver is
     * asked directly, exactly as columnTypes() does.
     */
    private function columnIsNullable(string $table, string $column): bool
    {
        $connection = Schema::getConnection();

        if ($connection->getDriverName() === 'sqlite') {
            foreach ($connection->select('PRAGMA table_info("'.$table.'")') as $row) {
                if ($row->name === $column) {
                    return ! $row->notnull;
                }
            }

            $this->fail("missing column: {$table}.{$column}");
        }

        foreach ($connection->select('SHOW COLUMNS FROM `'.$table.'`') as $row) {
            if ($row->Field === $column) {
                return strtoupper($row->Null) === 'YES';
            }
        }

        $this->fail("missing column: {$table}.{$column}");
    }

    private function columnType(string $table, string $column): string
    {
        $types = $this->columnTypes($table);

        $this->assertArrayHasKey($column, $types, "missing column: {$table}.{$column}");

        return $types[$column];
    }

    /** @return array<int, array<int, string>> the columns of each unique index, in index order */
    private function uniqueIndexes(string $table): array
    {
        $connection = Schema::getConnection();
        $indexes = [];

        if ($connection->getDriverName() === 'sqlite') {
            foreach ($connection->select('PRAGMA index_list("'.$table.'")') as $index) {
                if (! $index->unique) {
                    continue;
                }

                $indexes[] = array_map(
                    fn ($c) => $c->name,
                    $connection->select('PRAGMA index_info("'.$index->name.'")')
                );
            }

            return $indexes;
        }

        $rows = $connection->select('SHOW INDEXES FROM `'.$table.'` WHERE Non_unique = 0');

        usort($rows, fn ($a, $b) => $a->Seq_in_index <=> $b->Seq_in_index);

        foreach ($rows as $row) {
            $indexes[$row->Key_name][] = $row->Column_name;
        }

        return array_values($indexes);
    }
}
