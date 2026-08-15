<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The main warehouse (المستودع الرئيسي) is a branch row, not a second kind of location.
 *
 * The obvious alternative — a nullable `branch_id` where NULL means "main" — was rejected:
 * MySQL treats every NULL in a UNIQUE index as distinct, so UNIQUE(inventory_item_id,
 * branch_id) would silently allow unlimited duplicate stock rows for the one location
 * where a duplicate does the most damage.
 *
 * Exactly one row is expected to carry the flag. The seeder sets it; nothing in the API
 * can. `shipments.transfer_type` is derived from the two branches' flags rather than
 * trusted from the client.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('branches', function (Blueprint $table) {
            $table->boolean('is_main_warehouse')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('branches', function (Blueprint $table) {
            $table->dropColumn('is_main_warehouse');
        });
    }
};
