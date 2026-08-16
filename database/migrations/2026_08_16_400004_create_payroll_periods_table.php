<?php

use App\Enums\PayrollApprovalStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per branch-month: the state of the payroll *period*, not of anybody's payslip.
 *
 * teacher_payrolls.status and employee_payrolls.status are per-person strings and stay
 * exactly as they are. The v4 states — "the manager approved August", "the money arrived"
 * — are facts about the month (spec §2.6). Duplicating them across every payslip row
 * would let two people's rows disagree about whether August was approved, and there would
 * be no row to consult when a branch has no payslips yet.
 *
 * POST /payroll/records/{id}/pay refuses with 409 unless this row reads funds_received.
 * That rule is the reason the table exists.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payroll_periods', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            // Split rather than the contract's 'Aug-2026' string: the period is queried by
            // range and ordered chronologically, and 'Aug-2026' sorts alphabetically.
            // Same shape the two payroll tables already use.
            $table->unsignedTinyInteger('month');    // 1..12
            $table->unsignedSmallInteger('year');
            $table->string('approval_status')->default(PayrollApprovalStatus::DRAFT->value);
            // Set with `rejected`, cleared when the period is resubmitted, so a row can
            // never read approved while carrying the reason it was refused.
            $table->text('rejection_reason')->nullable();
            // What the branch asked head office for, and what actually arrived. Kept
            // apart because the difference is the thing the accountant chases; a single
            // column would lose it the moment a partial transfer landed.
            $table->decimal('requested_amount_syp_new', 15, 2)->default(0);
            $table->decimal('transferred_amount_syp_new', 15, 2)->default(0);
            // Three different people in the contract's flow: the accountant who submits,
            // the manager who approves, and whoever confirms the cash landed. All
            // nullable — the row exists from `draft`, before any of them has acted — and
            // nullOnDelete, because the period's state must outlive a departing employee.
            $table->foreignId('submitted_by')->nullable()->constrained('employees')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('employees')->nullOnDelete();
            $table->foreignId('funds_confirmed_by')->nullable()->constrained('employees')->nullOnDelete();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('funds_requested_at')->nullable();
            $table->timestamp('funds_sent_at')->nullable();
            $table->timestamp('funds_received_at')->nullable();
            $table->timestamps();
            // The point of the table: exactly one answer to "was August approved here?".
            // A second row for the same branch-month is a second answer.
            $table->unique(['branch_id', 'month', 'year']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_periods');
    }
};
