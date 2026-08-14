<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('final_exam_appointments', function (Blueprint $table) {
            $table->id();

            // student_course already identifies the student — storing student_id too
            // would allow the two to contradict each other.
            $table->foreignId('student_course_id')->constrained('student_course')->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('secretary_id')->nullable()->constrained('employees')->nullOnDelete();

            $table->timestamp('scheduled_at');

            $table->timestamps();

            $table->index(['branch_id', 'scheduled_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('final_exam_appointments');
    }
};
