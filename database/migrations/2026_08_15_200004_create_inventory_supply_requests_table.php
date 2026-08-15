<?php

use App\Enums\SupplyRequestStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A branch asking another location (in practice the main warehouse) to send it stock.
 * Approving one generates a pending shipment; nothing here moves stock by itself.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inventory_supply_requests', function (Blueprint $table) {
            $table->id();
            // 'REQ-601'. Generated from the row id after insert, so it cannot collide.
            $table->string('code')->unique();
            $table->foreignId('inventory_item_id')->constrained('inventory_items')->restrictOnDelete();
            // The contract's POST body sends free text (`itemTitle`), not an id. Free text
            // alone would leave the request unlinkable to stock and the approval unable to
            // move anything, so the service resolves it to a catalogue row and keeps the
            // typed string here for the audit trail.
            $table->string('item_title');
            $table->foreignId('source_branch_id')->constrained('branches')->restrictOnDelete();   // who fulfils
            $table->foreignId('target_branch_id')->constrained('branches')->restrictOnDelete();   // who receives
            $table->unsignedInteger('requested_qty');
            // Set on approval, defaulting to requested_qty — the fulfiller may send fewer.
            $table->unsignedInteger('approved_qty')->nullable();
            $table->string('status')->default(SupplyRequestStatus::PENDING->value);
            $table->text('reason')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->foreignId('requested_by')->constrained('employees')->restrictOnDelete();
            $table->foreignId('actioned_by')->nullable()->constrained('employees')->nullOnDelete();
            $table->timestamp('actioned_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
            // The two branch predicates are asked separately and never together: the
            // fulfiller lists what it owes, the raiser lists what it is waiting on.
            $table->index(['source_branch_id', 'status']);
            $table->index(['target_branch_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inventory_supply_requests');
    }
};
