<?php

use App\Enums\PayrollAdvanceStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payroll_advances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            // Exactly one of these is set: an advance goes to a staff member or a teacher.
            $table->foreignId('employee_id')->nullable()->constrained('employees')->cascadeOnDelete();
            $table->foreignId('teacher_id')->nullable()->constrained('teachers')->cascadeOnDelete();
            $table->decimal('amount', 12, 2);
            $table->text('reason');
            $table->enum('status', PayrollAdvanceStatus::values())
                ->default(PayrollAdvanceStatus::PENDING->value);
            $table->foreignId('requested_by')->constrained('employees')->restrictOnDelete();
            $table->foreignId('actioned_by')->nullable()->constrained('employees')->nullOnDelete();
            $table->timestamp('actioned_at')->nullable();
            $table->timestamps();
            $table->index(['branch_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_advances');
    }
};
