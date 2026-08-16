<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Handing stock over the counter to a named person, with the money that changed hands.
 *
 * Deliberately not student_deliverables (spec §2.4): that table's student_id is a real FK
 * and a dispense goes to a student, a teacher or an administrator by typed name. Making
 * it fit would mean a nullable FK plus free text plus a discriminator — this table
 * wearing the other one's name.
 *
 * It records the operation; it does not perform it. The stock still moves through
 * InventoryMovementService (an inventory_adjustments row) and the money still moves
 * through TreasuryService::record() (a main_treasury_logs row). Both ids are kept here so
 * the log line can be walked back to what it actually caused.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inventory_operations', function (Blueprint $table) {
            $table->id();
            // 'OP-1002'. Generated from the row id after insert, so it cannot collide.
            $table->string('code')->unique();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('inventory_item_id')->constrained('inventory_items')->restrictOnDelete();
            // The movement this operation caused. Nullable and nullOnDelete so the record
            // of who took what survives even if the ledger row is ever detached — the
            // same reasoning student_fines.treasury_log_id carries.
            $table->foreignId('inventory_adjustment_id')->nullable()
                ->constrained('inventory_adjustments')->nullOnDelete();
            // Null when nothing was collected: an `issue` or a `return` moves stock only.
            $table->foreignId('treasury_log_id')->nullable()
                ->constrained('main_treasury_logs')->nullOnDelete();
            $table->unsignedInteger('quantity');
            $table->string('tx_type');             // one of App\Enums\InventoryTxType
            $table->string('recipient_category');  // one of App\Enums\RecipientCategory
            // What the clerk typed. Frozen here rather than read back through student_id,
            // because a teacher or an administrator has no row to read it from.
            $table->string('recipient_name');
            $table->string('academic_id')->nullable();   // 'STU-2026-101' when a student
            // Resolved from academic_id when it matches a student; null otherwise. The
            // free text above is stored either way, so an unresolvable id is still on the
            // record rather than silently dropped.
            $table->foreignId('student_id')->nullable()->constrained('students')->nullOnDelete();
            // decimal(15,2) like every other money column: float() emits double(8,2) in
            // MySQL, which caps at 999,999.99 — below one SYP-new course fee — and SQLite
            // ignores the width, so CI would never see it.
            $table->decimal('amount_usd', 15, 2)->default(0);
            $table->decimal('amount_syp_new', 15, 2)->default(0);
            $table->foreignId('performed_by')->constrained('employees')->restrictOnDelete();
            $table->timestamps();
            // The operations log is always "this branch, newest first"; the type filter
            // is the contract's only other predicate.
            $table->index(['branch_id', 'created_at']);
            $table->index('tx_type');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inventory_operations');
    }
};
