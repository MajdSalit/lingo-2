<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Bonuses are commissions (spec §1 decision 6), so they live in `employee_ledgers`
 * alongside the rows `StudentFinanceService::creditCollectionCommission()` writes.
 * The four columns are what hand-granted bonuses need and auto-earned rows do not:
 * a grant date distinct from created_at, an author, a branch, and recoverable deletes.
 *
 * Every column is NULLABLE. Existing rows have none of these values and the migration
 * must not fail on a row it cannot resolve.
 *
 * DELIBERATELY no `currency` column: ledgers are SYP-new only (spec §1 decision 8).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employee_ledgers', function (Blueprint $table) {
            $table->foreignId('branch_id')->nullable()->after('employee_id')
                ->constrained('branches')->nullOnDelete();
            $table->date('bonus_date')->nullable()->after('amount');
            $table->foreignId('created_by')->nullable()->after('description')
                ->constrained('employees')->nullOnDelete();
            $table->softDeletes();
        });

        // Backfill what is resolvable. Both stay nullable, so a row whose employee has
        // been hard-deleted simply keeps a null branch rather than blocking the migration.
        // Verified by hand on MySQL and SQLite: both accept the correlated subquery and
        // `date()`. The test suite cannot cover this — it migrates an empty table.
        DB::table('employee_ledgers')->whereNull('branch_id')->update([
            'branch_id' => DB::raw('(select branch_id from employees where employees.id = employee_ledgers.employee_id)'),
        ]);
        DB::table('employee_ledgers')->whereNull('bonus_date')->update([
            'bonus_date' => DB::raw('date(created_at)'),
        ]);
    }

    public function down(): void
    {
        Schema::table('employee_ledgers', function (Blueprint $table) {
            $table->dropConstrainedForeignId('branch_id');
            $table->dropConstrainedForeignId('created_by');
            $table->dropColumn(['bonus_date', 'deleted_at']);
        });
    }
};
