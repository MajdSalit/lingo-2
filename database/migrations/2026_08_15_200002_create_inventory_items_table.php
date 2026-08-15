<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The physical-stock catalogue. Nothing like it existed before: `library_files` is the
 * *digital* library (path, size_bytes, file_type) and is unrelated.
 *
 * No branch_id — the catalogue is one institute-wide list and only *stock* is per
 * location. Splitting it per branch would make the same book a different item in Homs
 * than in Damascus and no shipment could line them up.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inventory_items', function (Blueprint $table) {
            $table->id();
            // The human SKU the contract speaks in ('MN-BK-101'). Author-supplied
            // catalogue data, unlike request/shipment codes which are generated from the
            // row id. Endpoints accept either this or the integer id.
            $table->string('code')->unique();
            $table->string('title');
            // A plain string, not a lookup table: the contract only ever reads it back as
            // a label and never lists categories, so a join table would buy nothing.
            $table->string('category');
            $table->decimal('unit_cost_usd', 15, 2)->default(0);   // what the institute pays
            $table->decimal('unit_price_usd', 15, 2)->nullable();  // what a student pays
            // Marks stock that comes back — a lent textbook rather than a certificate.
            // This is what makes activeLoansCount real instead of stubbed.
            $table->boolean('is_returnable')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
            $table->index('category');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inventory_items');
    }
};
