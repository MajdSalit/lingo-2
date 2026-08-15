<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The append-only movement ledger. Every change to inventory_stocks.quantity writes one
 * row here in the same transaction, carrying before/change/after — which is what makes
 * the running total replayable and every discrepancy attributable.
 *
 * No softDeletes, and no deletion trigger either. main_treasury_logs guards itself with
 * a MySQL trigger that had to be driver-guarded because SIGNAL SQLSTATE is not SQLite
 * syntax and CI runs SQLite; a second trigger would be a second thing to guard for no
 * extra safety. Append-only here is held by convention and by a test.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inventory_adjustments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('inventory_item_id')->constrained('inventory_items')->restrictOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            // damage|loss|correction|reconciliation|shipment_out|shipment_in
            // |student_claim|student_return. Only the first three are client-settable; the
            // rest are written by the machinery that owns them.
            $table->string('type');
            $table->integer('quantity_change');   // signed — the only signed quantity in the schema
            $table->integer('quantity_before');
            $table->integer('quantity_after');
            $table->text('reason')->nullable();
            // Set when the movement came from a shipment or a student claim respectively.
            $table->foreignId('shipment_id')->nullable()->constrained('shipments')->nullOnDelete();
            $table->foreignId('student_id')->nullable()->constrained('students')->nullOnDelete();
            $table->foreignId('performed_by')->constrained('employees')->restrictOnDelete();
            $table->timestamps();
            $table->index(['branch_id', 'inventory_item_id']);
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inventory_adjustments');
    }
};
