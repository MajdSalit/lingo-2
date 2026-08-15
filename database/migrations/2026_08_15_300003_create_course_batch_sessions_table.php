<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The generated timetable of a cohort: one dated, numbered row per session.
 *
 * Generation is the endpoint's actual work — the contract's success message is
 * تم توليد جدول الجلسات بنجاح — not a side effect of creating the batch.
 *
 * `lesson_plan_id` points at the `lesson_plans` row created for the instructor on that
 * date, so `student_session_reservations`, which books against a lesson plan, keeps
 * working unchanged. That link is the whole reason this is not a second, parallel
 * session table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('course_batch_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('course_batch_id')->constrained('course_batches')->cascadeOnDelete();
            // Nullable and nullOnDelete: a lesson plan removed by the teacher-facing API
            // must not take the timetable row with it.
            $table->foreignId('lesson_plan_id')->nullable()->constrained('lesson_plans')->nullOnDelete();
            $table->unsignedSmallInteger('sequence');   // 1..total_sessions, contiguous
            $table->date('session_date');
            $table->timestamps();
            // What stops a retried generation from doubling a cohort's timetable.
            $table->unique(['course_batch_id', 'sequence']);
            $table->index('session_date');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('course_batch_sessions');
    }
};
