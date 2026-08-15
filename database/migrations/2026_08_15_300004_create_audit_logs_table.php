<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Who did what, from where. Written explicitly by AuditLogger at the operations the spec
 * fixes in §2.3 — not by a model observer, because the contract's `action` values are
 * intents (`reverse_transaction`) and an observer only ever sees that a row appeared.
 *
 * Append-only: no update path, no delete path, no deleted_at, and `created_at` without
 * `updated_at` because a log line is never edited. Held by convention and by a test, the
 * same way inventory_adjustments is — main_treasury_logs guards itself with a MySQL
 * trigger that had to be driver-guarded for SQLite CI, and a second one would be a second
 * thing to guard for no extra safety.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();
            // All three actor columns are nullable on purpose. `users` soft-deletes
            // today, but an audit row must survive a hard delete of the person it
            // describes: a log that vanishes with its subject is not an audit log. A
            // console caller has no actor at all.
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('employee_id')->nullable()->constrained('employees')->nullOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->string('action');        // one of App\Enums\AuditAction
            $table->string('entity_name');   // 'TreasuryTransactions', as the contract spells it
            // String, not an id: some entities are addressed by code rather than by
            // primary key, and the log records what the operation was told.
            $table->string('entity_id')->nullable();
            // 45 = an IPv6 literal with an embedded IPv4 tail. Null when there is no
            // request behind the call.
            $table->string('ip_address', 45)->nullable();
            $table->json('metadata')->nullable();
            // created_at only. useCurrent() so a row written straight through the query
            // builder is still stamped.
            $table->timestamp('created_at')->useCurrent();
            $table->index('user_id');
            $table->index('action');
            $table->index('created_at');
            $table->index('branch_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_logs');
    }
};
