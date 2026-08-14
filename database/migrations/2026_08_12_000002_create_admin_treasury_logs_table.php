<?php

use App\Enums\TreasuryLogType;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Every movement in and out of an admin treasury. The Admin dashboard's revenue figure
 * is SUM(amount) of the income rows, which is why (branch_id, created_at) is indexed:
 * the dashboard always reads one branch over one month.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('admin_treasury_logs', function (Blueprint $table) {
            $table->id();

            $table->foreignId('branch_id')->constrained('branches');
            $table->foreignId('admin_treasury_id')->constrained('admin_treasuries')->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained('employees');

            $table->enum('transaction_type', TreasuryLogType::values());
            $table->decimal('amount', 15, 2);
            $table->string('description');

            // Polymorphic, same shape as main_treasury_logs: points at whatever produced
            // the movement (an enrolment, a certificate request, ...).
            $table->string('source_type')->nullable();
            $table->unsignedBigInteger('source_id')->nullable();

            $table->timestamps();

            $table->index(['branch_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admin_treasury_logs');
    }
};
