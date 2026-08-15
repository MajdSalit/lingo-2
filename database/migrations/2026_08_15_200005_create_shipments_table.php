<?php

use App\Enums\ShipmentStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Stock in motion between two locations, walking pending → in_transit → delivered.
 * Dispatch decrements the source, delivery increments the target, and both write
 * adjustments — the shipment row itself never moves stock.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shipments', function (Blueprint $table) {
            $table->id();
            $table->string('code')->unique();   // 'SHP-8801', generated from the row id
            // Null for a shipment created directly rather than out of an approval.
            $table->foreignId('inventory_supply_request_id')->nullable()
                ->constrained('inventory_supply_requests')->nullOnDelete();
            $table->foreignId('source_branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('target_branch_id')->constrained('branches')->restrictOnDelete();
            // Derived from the two branches' is_main_warehouse flags, never accepted from
            // the client — otherwise a caller could label a branch_to_branch move
            // main_to_branch and the reports would disagree with the stock.
            $table->string('transfer_type');
            $table->string('status')->default(ShipmentStatus::PENDING->value);
            $table->decimal('shipping_fee_usd', 15, 2)->default(0);
            // Recomputed from shipment_items as SUM(quantity * unit_cost_usd) whenever the
            // lines change. `totalAmountUSD` is the sum of these two and is computed on
            // read, never stored: a stored total is a third number that can disagree with
            // the two it sums.
            $table->decimal('items_value_usd', 15, 2)->default(0);
            $table->text('items_summary')->nullable();
            $table->string('carrier')->nullable();
            $table->string('tracking_no')->nullable();
            // The expense voucher booked at dispatch when shipping_fee_usd > 0 (§2.5).
            // Nullable because a fee-free transfer books nothing.
            $table->foreignId('treasury_log_id')->nullable()
                ->constrained('main_treasury_logs')->nullOnDelete();
            $table->foreignId('created_by')->constrained('employees')->restrictOnDelete();
            $table->timestamp('dispatched_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->index('status');
            $table->index('source_branch_id');
            $table->index('target_branch_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shipments');
    }
};
