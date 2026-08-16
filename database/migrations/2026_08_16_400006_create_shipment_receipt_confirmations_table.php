<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The receiving branch's assertion that a waybill arrived, keyed on the tracking number
 * off the paper rather than on a shipment id.
 *
 * Not a status update (spec §2.10): PUT /shipments/{id}/status is the *sender's* action
 * and is branch-guarded to the source. This is raised by the other end, by a clerk typing
 * a number that may arrive before the shipment row does — so shipment_id is nullable and
 * resolved when it matches, with the typed number kept either way.
 *
 * Confirming does **not** flip the shipment to delivered. That stays the explicit ladder
 * transition, so the two records can be reconciled against each other instead of one
 * quietly overwriting the other.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shipment_receipt_confirmations', function (Blueprint $table) {
            $table->id();
            $table->string('code')->unique();   // 'SHPCNF-91', generated from the row id
            // Not unique: the same waybill can legitimately be confirmed by two branches
            // on a multi-leg transfer, and a clerk re-typing a number must not 500.
            $table->string('tracking_no');
            $table->foreignId('shipment_id')->nullable()->constrained('shipments')->nullOnDelete();
            // The branch doing the confirming — the receiving end, not the source.
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            // As typed. Free text because the confirmation may name a destination that
            // has no branch row here, and the point of the record is what the clerk read
            // off the paper.
            $table->string('destination_branch')->nullable();
            $table->string('carrier')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('confirmed_by')->constrained('employees')->restrictOnDelete();
            $table->timestamps();
            // Reconciliation looks a confirmation up by its number, never by its id.
            $table->index('tracking_no');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shipment_receipt_confirmations');
    }
};
