<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The four columns the v4 contracts need on tables Phase 3 already built (spec §3.1).
 * One migration rather than three, because none of them stands alone: they are the parts
 * of the feed and the fines list that v4 turned from read-only into something a client
 * writes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('staff_notifications', function (Blueprint $table) {
            // POST /notifications addresses a role ('accountant'), not a person: the
            // sender is announcing to whoever holds the job, and the branch may not have
            // an employees row for it today. Nullable, because every notification Phase 3
            // generates is branch-wide and targets nobody in particular.
            $table->string('target_role')->nullable();
        });

        Schema::table('staff_tasks', function (Blueprint $table) {
            // The contract sends a typed name and a role, not an employee id, and the
            // named person may have no employees row at all. Kept alongside
            // assignee_employee_id rather than replacing it: the service resolves the
            // name when it can, and the free text stays as what the sender actually
            // wrote — the same treatment inventory_supply_requests.item_title gets.
            $table->string('recipient_name')->nullable();
            $table->string('recipient_role')->nullable();
        });

        Schema::table('student_fines', function (Blueprint $table) {
            // When the fine was settled. `paid_amount` already says how much was
            // allocated, but not when, and GET /financials/fines reports a payment date.
            // Null while anything is still outstanding.
            $table->timestamp('paid_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('staff_notifications', function (Blueprint $table) {
            $table->dropColumn('target_role');
        });

        Schema::table('staff_tasks', function (Blueprint $table) {
            $table->dropColumn(['recipient_name', 'recipient_role']);
        });

        Schema::table('student_fines', function (Blueprint $table) {
            $table->dropColumn('paid_at');
        });
    }
};
