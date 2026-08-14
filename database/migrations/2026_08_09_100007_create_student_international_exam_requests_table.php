<?php

use App\Enums\InternationalExamRequestStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('student_international_exam_requests', function (Blueprint $table) {
            $table->id();

            // course_id here is the course itself, not an enrolment, so student_id
            // is NOT derivable and both are kept.
            $table->foreignId('student_id')->constrained('students')->cascadeOnDelete();
            $table->foreignId('course_id')->constrained('courses')->restrictOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();

            $table->decimal('price', 12, 2);

            $table->enum('status', InternationalExamRequestStatus::values())
                ->default(InternationalExamRequestStatus::PENDING->value);

            $table->text('notes')->nullable();

            $table->timestamps();

            $table->index(['branch_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('student_international_exam_requests');
    }
};
