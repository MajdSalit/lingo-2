<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shipment_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shipment_id')->constrained('shipments')->cascadeOnDelete();
            $table->foreignId('inventory_item_id')->constrained('inventory_items')->restrictOnDelete();
            $table->unsignedInteger('quantity');
            // Frozen from the catalogue at line creation, for the same reason
            // main_treasury_logs.rate_used is frozen: a shipment valued a year later must
            // show the cost that applied when it moved, not today's.
            $table->decimal('unit_cost_usd', 15, 2)->default(0);
            $table->timestamps();
            // One line per item — a second line for the same item would be double-counted
            // by the items_value_usd recompute and dispatched twice.
            $table->unique(['shipment_id', 'inventory_item_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shipment_items');
    }
};
