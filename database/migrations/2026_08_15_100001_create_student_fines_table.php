<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fines become first-class records instead of being folded into
 * student_course.total_price.
 *
 * Folding them in made fee and fine indistinguishable the moment a fine was levied:
 * the levy voucher carries amount = 0 (no cash crossed the counter), and the student's
 * later payment booked entirely under COURSE_FEES. So `fine_income_syp_new` was
 * structurally always 0, "how much did we collect in fines this month?" was
 * unanswerable, and no commission could be computed on fine collection.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('student_fines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('student_course_id')->constrained('student_course')->cascadeOnDelete();
            // The zero-cash voucher that recorded the levy. Nullable so a fine survives if the
            // ledger row is ever detached; the fine itself is the receivable, the log is the
            // audit trail.
            $table->foreignId('treasury_log_id')->nullable()->constrained('main_treasury_logs')->nullOnDelete();
            $table->decimal('amount', 15, 2);
            // Runs from 0 to `amount` as cash is allocated. A fine is settled when they are equal.
            $table->decimal('paid_amount', 15, 2)->default(0);
            $table->text('reason');
            $table->foreignId('issued_by')->constrained('employees')->restrictOnDelete();
            $table->timestamps();
            $table->softDeletes();
            $table->index(['branch_id', 'student_course_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('student_fines');
    }
};
