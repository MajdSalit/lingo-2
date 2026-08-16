<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "I have seen this one" — one row per employee per audit line they hid from their own
 * dashboard.
 *
 * DELETE /dashboard/activities/{id} cannot delete an audit line: audit_logs is
 * append-only by design (Phase 3 §2.3) and letting a dashboard erase the audit trail
 * would be the worst change in this project. So the verb is honoured at the URL and what
 * it removes is the line's place on *this* accountant's feed (spec §2.8) — per-user and
 * non-destructive.
 *
 * created_at without updated_at, like audit_logs: a dismissal is asserted once and never
 * edited. Un-dismissing, if it is ever wanted, is deleting this row.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dashboard_activity_dismissals', function (Blueprint $table) {
            $table->id();
            // Both cascade: a dismissal is meaningless without the person who made it or
            // the line it hides, and neither orphan is worth keeping.
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->foreignId('audit_log_id')->constrained('audit_logs')->cascadeOnDelete();
            // useCurrent() so a row written straight through the query builder is stamped.
            $table->timestamp('created_at')->useCurrent();
            // Dismissing twice is the same assertion, not a second one — and the feed
            // reads this table with a NOT EXISTS, which duplicates would only slow down.
            $table->unique(['employee_id', 'audit_log_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dashboard_activity_dismissals');
    }
};
