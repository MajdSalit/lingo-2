<?php

namespace Tests\Feature\Admin;

use App\Models\Area;
use App\Models\Branch;
use App\Models\Employee;
use App\Models\EmployeeLedger;
use App\Models\Governorate;
use App\Models\Language;
use App\Models\LanguageSessionDuration;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Pins the two schema changes of spec §2. These assertions are what stop a later
 * migration from quietly dropping a column the payroll or bonus code depends on.
 */
class AdminSchemaTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private Employee $employee;

    /**
     * The ledger rows below carry a real employee_id: `employee_ledgers.employee_id` is
     * an FK, so MySQL rejects a dangling id even where SQLite would shrug. The chain is
     * the one CourseEndpointsTest builds — governorate → area → branch → user → employee.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $governorate = Governorate::factory()->create();
        $area = Area::factory()->create(['governorate_id' => $governorate->id]);
        $this->branch = Branch::factory()->create(['area_id' => $area->id]);

        $user = User::factory()->create();
        $this->employee = Employee::factory()->create([
            'user_id' => $user->id,
            'branch_id' => $this->branch->id,
        ]);
    }

    public function test_language_session_durations_table_has_its_columns(): void
    {
        $this->assertTrue(Schema::hasTable('language_session_durations'));
        $this->assertTrue(Schema::hasColumns('language_session_durations', [
            'id', 'language_id', 'duration_minutes', 'created_at', 'updated_at',
        ]));
    }

    public function test_a_language_has_at_most_one_duration(): void
    {
        $language = Language::create(['name' => 'Klingon']);
        LanguageSessionDuration::create(['language_id' => $language->id, 'duration_minutes' => 90]);

        $this->expectException(QueryException::class);
        LanguageSessionDuration::create(['language_id' => $language->id, 'duration_minutes' => 45]);
    }

    public function test_language_exposes_its_duration(): void
    {
        $language = Language::create(['name' => 'Sindarin']);
        LanguageSessionDuration::create(['language_id' => $language->id, 'duration_minutes' => 45]);

        $this->assertSame(45, $language->fresh()->sessionDuration->duration_minutes);
    }

    public function test_employee_ledgers_gained_the_bonus_columns(): void
    {
        $this->assertTrue(Schema::hasColumns('employee_ledgers', [
            'branch_id', 'bonus_date', 'created_by', 'deleted_at',
        ]));
    }

    /**
     * The columns must be NULLABLE. Existing ledger rows have no branch and no grant
     * date, and a NOT NULL column would make the migration unrunnable against real data.
     */
    public function test_a_ledger_row_can_be_written_without_the_new_columns(): void
    {
        $ledger = EmployeeLedger::create([
            'employee_id' => $this->employee->id,
            'amount' => 5000,
            'description' => 'auto-earned, no branch',
        ]);

        $this->assertNull($ledger->branch_id);
        $this->assertNull($ledger->bonus_date);
        $this->assertNull($ledger->created_by);
    }

    public function test_employee_ledgers_soft_delete(): void
    {
        $ledger = EmployeeLedger::create([
            'employee_id' => $this->employee->id, 'amount' => 100, 'description' => 'x',
        ]);
        $ledger->delete();

        $this->assertSoftDeleted('employee_ledgers', ['id' => $ledger->id]);
    }
}
