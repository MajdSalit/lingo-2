<?php

use App\Enums\TaskPriority;
use App\Enums\TaskStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Work assigned to the accountant by someone else. There is no POST /tasks in the
 * contract and the example's senderRole is `teacher`, so within this API a task is read
 * and acknowledged, never created — which is why this is the one workflow table the
 * seeder fills.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('staff_tasks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->string('title');
            $table->text('description')->nullable();
            // restrictOnDelete: the feed reports who sent the task, and a task whose
            // sender evaporated cannot answer that.
            $table->foreignId('sender_employee_id')->constrained('employees')->restrictOnDelete();
            // Null = addressed to the whole branch, not "awaiting triage".
            $table->foreignId('assignee_employee_id')->nullable()->constrained('employees')->nullOnDelete();
            $table->date('due_date')->nullable();
            $table->string('priority')->default(TaskPriority::MEDIUM->value);
            $table->string('status')->default(TaskStatus::PENDING->value);
            // The timestamp of the CURRENT status, not a history of it: stamped when the
            // status becomes completed and cleared when it moves back out, so a row can
            // never read `in_progress` while carrying a completion date.
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->index(['branch_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_tasks');
    }
};
