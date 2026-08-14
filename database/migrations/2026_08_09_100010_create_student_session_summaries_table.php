<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('student_session_summaries', function (Blueprint $table) {
            $table->id();

            // The reservation already carries student_course_id, which in turn carries
            // student_id — so neither is stored here.
            $table->foreignId('student_session_reservation_id')
                ->constrained('student_session_reservations')
                ->cascadeOnDelete();

            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();

            $table->text('summary');

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('student_session_summaries');
    }
};
