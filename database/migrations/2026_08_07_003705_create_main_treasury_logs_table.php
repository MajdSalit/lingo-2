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
            $table->string('description');

            $table->string('source_type')->nullable();
            $table->unsignedBigInteger('source_id')->nullable();

            $table->timestamps();
        });

        // 🛡️ The Database-Level Lock
        DB::unprepared("
            CREATE TRIGGER prevent_treasury_logs_deletion
            BEFORE DELETE ON main_treasury_logs
            FOR EACH ROW
            SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'SECURITY ALERT: Deletion of treasury logs is strictly prohibited. Use reversing entries to correct mistakes.';
        ");
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS prevent_treasury_logs_deletion');
        Schema::dropIfExists('main_treasury_logs');
    }
};
