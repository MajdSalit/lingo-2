<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How much of an item a location holds. `quantity` is a cached running total: no service
 * may write it without writing the matching `inventory_adjustments` row in the same
 * transaction, which is what keeps the ledger replayable.
 *
 * `status` (in_stock / low_stock / out_of_stock) is derived from quantity and
 * min_quantity on read and is deliberately never stored — a stored status is a second
 * number that can disagree with the one it describes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inventory_stocks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('inventory_item_id')->constrained('inventory_items')->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            // Signed on purpose. A movement that would drive stock negative is rejected in
            // the service with a 422, but if a bug ever gets past that guard the row must
            // be able to *hold* the wrong number so reconciliation surfaces it, rather
            // than wrapping or throwing at the driver.
            $table->integer('quantity')->default(0);
            $table->integer('min_quantity')->default(0);
            $table->timestamps();
            // One row per item per location. This is the constraint §2.1 exists to protect.
            $table->unique(['inventory_item_id', 'branch_id']);
            $table->index('branch_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inventory_stocks');
    }
};
