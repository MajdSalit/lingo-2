<?php

use App\Enums\BatchStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A شعبة: one cohort of students taking one course from one instructor on a fixed weekly
 * rhythm.
 *
 * The existing session model is per-student, not per-class — `lesson_plans` is
 * (teacher_id, plan_date) and `student_session_reservations` hangs one student's booking
 * off it — so a cohort had nowhere to live. This table is the cohort; its generated
 * timetable is `course_batch_sessions`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('course_batches', function (Blueprint $table) {
            $table->id();
            // 'BATCH-12'. Stamped from the row id after insert, so it cannot collide.
            $table->string('code')->unique();
            $table->foreignId('course_id')->constrained('courses')->restrictOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('teacher_id')->constrained('teachers')->restrictOnDelete();
            // The contract's POST body accepts `instructorName` as free text. The typed
            // string is frozen beside the resolved teacher_id: the instructor's user row
            // can be renamed or removed later, and the batch should still record who was
            // booked to teach it.
            $table->string('instructor_name');
            $table->date('start_date');
            // ['SUN','TUE','THU'] — a fixed seven-value set, read only as a whole and
            // never joined against, so JSON rather than a pivot. Laravel casts it
            // natively on both drivers.
            $table->json('schedule_days');
            $table->unsignedSmallInteger('total_sessions');
            $table->unsignedSmallInteger('max_capacity');
            $table->string('status')->default(BatchStatus::ACTIVE->value);
            $table->foreignId('created_by')->constrained('employees')->restrictOnDelete();
            $table->timestamps();
            $table->softDeletes();
            $table->index(['course_id', 'status']);
            // Explicit because SQLite does not index a foreign key on its own, and every
            // read of this table is branch-scoped by hand.
            $table->index('branch_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('course_batches');
    }
};
