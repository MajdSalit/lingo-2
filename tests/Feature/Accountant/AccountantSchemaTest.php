<?php

namespace Tests\Feature\Accountant;

use App\Enums\PayrollAdvanceStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
}
