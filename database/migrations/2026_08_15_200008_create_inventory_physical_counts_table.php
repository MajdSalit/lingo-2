<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A field count of what is actually on the shelf, against which the system total is
 * reconciled.
 *
 * A count can be recorded without being applied (`applied_at IS NULL`), which is what
 * gives GET /inventory/reconciliation something to return — the contract's only other
 * reconciliation endpoint both records and applies, so the list would otherwise be
 * permanently empty.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inventory_physical_counts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('inventory_item_id')->constrained('inventory_items')->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            // Snapshotted rather than read live, so a discrepancy recorded on Monday still
            // reads correctly after Tuesday's shipment. The *applied* adjustment recomputes
            // against live stock inside the lock rather than trusting this.
            $table->integer('system_qty');
            $table->integer('counted_qty');
            $table->foreignId('counted_by')->constrained('employees')->restrictOnDelete();
            $table->timestamp('applied_at')->nullable();
            $table->foreignId('applied_by')->nullable()->constrained('employees')->nullOnDelete();
            $table->timestamps();
            // The open-counts lookup: one branch, applied_at IS NULL.
            $table->index(['branch_id', 'applied_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inventory_physical_counts');
    }
};
