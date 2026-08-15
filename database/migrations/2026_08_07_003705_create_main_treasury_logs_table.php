<?php

use App\Enums\TreasuryLogType;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('main_treasury_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained('branches');
            $table->foreignId('treasury_id')->constrained('main_treasuries');
            $table->foreignId('employee_id')->constrained('employees');

            $table->enum('transaction_type', TreasuryLogType::values());
            $table->decimal('amount', 15, 2);
            // A single payment can be part USD and part SYP-new, which one `amount`
            // column cannot represent. `amount` stays the SYP-new-equivalent total.
            $table->decimal('paid_usd', 15, 2)->default(0);
            $table->decimal('paid_syp_new', 15, 2)->default(0);
            // Stamped at write time: a receipt reprinted next year must show the rate
            // that was actually applied, not today's.
            $table->decimal('rate_used', 12, 2)->nullable();
            $table->string('description');
            $table->string('category')->nullable();
            $table->string('title')->nullable();

            $table->string('source_type')->nullable();
            $table->unsignedBigInteger('source_id')->nullable();

            // Unique, so a voucher can be reversed at most once. Enforced by the
            // database rather than by a service check a concurrent request could race.
            $table->unsignedBigInteger('reversal_of_id')->nullable()->unique();
            $table->foreign('reversal_of_id')->references('id')->on('main_treasury_logs')->nullOnDelete();

            // The other half of a split tender. When one payment settles both a fine and
            // the course fee it writes two vouchers; this points the second at the first
            // so a receipt can show the whole amount that actually crossed the counter.
            //
            // Nothing else can tell one tender's legs from the next one's: both legs
            // share branch_id, treasury_id, employee_id, source_type, source_id and very
            // nearly created_at, and so does every other payment that enrolment ever
            // makes. Not unique — a parent may acquire a second leg if a later task
            // splits a tender three ways.
            $table->unsignedBigInteger('tender_parent_id')->nullable();
            $table->foreign('tender_parent_id')->references('id')->on('main_treasury_logs')->nullOnDelete();
            $table->timestamps();
        });

        // 🛡️ The Database-Level Lock — the ledger is append-only, so mistakes are
        // corrected with a reversing entry rather than a delete.
        //
        // MySQL only. CREATE TRIGGER ... SIGNAL SQLSTATE is not SQLite syntax, and CI runs
        // SQLite: without this guard the migration chain dies here with
        // `near "SIGNAL": syntax error`, taking every RefreshDatabase test in the repo with it.
        // Production runs MySQL, so the guarantee is intact where it matters.
        if (DB::getDriverName() === 'mysql') {
            DB::unprepared("
                CREATE TRIGGER prevent_treasury_logs_deletion
                BEFORE DELETE ON main_treasury_logs
                FOR EACH ROW
                SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'SECURITY ALERT: Deletion of treasury logs is strictly prohibited. Use reversing entries to correct mistakes.';
            ");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::unprepared('DROP TRIGGER IF EXISTS prevent_treasury_logs_deletion');
        }
        Schema::dropIfExists('main_treasury_logs');
    }
};
