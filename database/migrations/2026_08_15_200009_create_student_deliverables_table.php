<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What a student walked out with: a certificate, a workbook, or a textbook on loan.
 *
 * Loans are real rather than stubbed — a returnable item sets due_back_at, and
 * activeLoansCount counts rows at the branch whose item is returnable and that have no
 * returned_at. Non-returnable claims simply leave both columns null.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('student_deliverables', function (Blueprint $table) {
            $table->id();
            $table->foreignId('student_id')->constrained('students')->cascadeOnDelete();
            $table->foreignId('inventory_item_id')->constrained('inventory_items')->restrictOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->unsignedInteger('quantity')->default(1);
            // Frozen from the catalogue at claim time. No treasury income is booked
            // against it — the contract's claim endpoint takes no payment — but the price
            // that applied has to survive a later catalogue edit.
            $table->decimal('unit_price_usd', 15, 2)->default(0);
            $table->timestamp('claimed_at');
            $table->timestamp('due_back_at')->nullable();
            $table->timestamp('returned_at')->nullable();
            $table->foreignId('delivered_by')->constrained('employees')->restrictOnDelete();
            // The stock movement this claim caused. Nullable so the deliverable survives if
            // the ledger row is ever detached, matching student_fines.treasury_log_id.
            $table->foreignId('inventory_adjustment_id')->nullable()
                ->constrained('inventory_adjustments')->nullOnDelete();
            $table->timestamps();
            $table->index('student_id');
            $table->index(['branch_id', 'returned_at']);   // the open-loans lookup
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('student_deliverables');
    }
};
