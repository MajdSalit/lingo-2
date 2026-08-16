<?php

use App\Enums\RegistrationReceiptStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The collection queue: what a newly registered student was asked to pay, and whether the
 * counter has taken it yet.
 *
 * It overlaps student_course (total, paid, due date) and is still its own table (spec
 * §2.5) for one column: required_now_usd, the instalment due at this moment, which an
 * enrolment has no concept of. Collection is strict-match against it, and a receipt has
 * its own pending → collected lifecycle that the enrolment does not share.
 *
 * Collecting one still writes the payment through StudentFinanceService, so student_course
 * and the treasury stay the single source of truth for what was actually received. This
 * table records what was *asked for*.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('registration_receipts', function (Blueprint $table) {
            $table->id();
            $table->string('code')->unique();   // 'REC-2026-101', generated from the row id
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            // cascadeOnDelete: a receipt for an enrolment that no longer exists is asking
            // for money against nothing.
            $table->foreignId('student_course_id')->constrained('student_course')->cascadeOnDelete();
            $table->decimal('total_amount_usd', 15, 2);
            // The instalment due now — the whole reason this table exists. Paying
            // anything other than this exactly is a 400 (spec §2.5).
            $table->decimal('required_now_usd', 15, 2);
            $table->decimal('paid_amount_usd', 15, 2)->default(0);
            $table->date('next_due_date')->nullable();
            $table->string('status')->default(RegistrationReceiptStatus::PENDING->value);
            $table->text('notes')->nullable();
            // The receipt voucher written at collection, through TreasuryService::record().
            $table->foreignId('treasury_log_id')->nullable()
                ->constrained('main_treasury_logs')->nullOnDelete();
            $table->foreignId('collected_by')->nullable()->constrained('employees')->nullOnDelete();
            $table->timestamp('collected_at')->nullable();
            $table->timestamps();
            // The only table this phase adds that soft-deletes: a receipt is a revisable
            // document — cancelling one must leave the trail of what was asked for.
            $table->softDeletes();
            // The queue is always "this branch, these statuses".
            $table->index(['branch_id', 'status']);
        });

        // `remainingUSD` is computed as total - paid on read and never stored: a third
        // number is a number that can disagree with the two it derives from (Phase 2 §3.5).
    }

    public function down(): void
    {
        Schema::dropIfExists('registration_receipts');
    }
};
