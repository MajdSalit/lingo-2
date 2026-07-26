<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('student_session_reservations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lesson_plan_id')->constrained('lesson_plans')->cascadeOnDelete();
            $table->foreignId('student_course_id')->constrained('student_course')->cascadeOnDelete();
            $table->dateTime('session_date');
            $table->boolean('dual_session')->default(0);
            $table->boolean('is_fixed')->default(0);
            $table->enum('session_type', ['virtual', 'on-site']);
            $table->enum('attendend', ['attended', 'absent', 'cancelled']);
            $table->text('session_content')->nullable();
            $table->timestamps();

        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('student_session_reservations');
    }
};
