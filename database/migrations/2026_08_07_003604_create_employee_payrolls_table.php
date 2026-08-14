<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employee_payrolls', function (Blueprint $table) {
            $table->id();

            // 1. Multi-Tenancy Scope
            $table->foreignId('branch_id')->constrained('branches');
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();

            // 2. The Period
            $table->unsignedTinyInteger('month');
            $table->unsignedSmallInteger('year');

            // 3. Financials
            $table->decimal('base_salary', 12, 2);
            $table->decimal('total_commissions', 12, 2)->default(0);
            $table->decimal('total_deductions', 12, 2)->default(0);
            $table->decimal('net_pay', 12, 2);

            // 4. The Unified Workflow State & Audit Trail
            $table->enum('status', ['draft', 'pending_approval', 'approved', 'paid'])->default('draft');
            $table->string('pdf_file_path')->nullable();

            $table->timestamps();

            // Database-Level Lock
            $table->unique(['employee_id', 'month', 'year']);
        });
    }

    public function down(): void
    {
        // BUG FIXED: Now drops the correct table name
        Schema::dropIfExists('employee_payrolls');
    }
};
