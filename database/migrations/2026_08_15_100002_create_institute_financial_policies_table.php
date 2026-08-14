<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Makes the "a student with an outstanding balance may not keep booking sessions" rule
 * configurable rather than a constant compiled into StudentSessionService.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('institute_financial_policies', function (Blueprint $table) {
            $table->id();
            // One policy per branch. Branch-scoped rather than institute-wide to match
            // branches.require_100_dollar_serial, which set that precedent.
            $table->foreignId('branch_id')->unique()->constrained('branches')->cascadeOnDelete();
            // The master switch. False disables the reservation block entirely, whatever
            // the allowance.
            $table->boolean('block_unpaid_reservations')->default(true);
            // How many sessions a student carrying an unpaid balance may still hold. Once
            // they hold this many upcoming reservations they cannot book another until
            // they pay.
            $table->unsignedSmallInteger('unpaid_session_allowance')->default(4);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('institute_financial_policies');
    }
};
